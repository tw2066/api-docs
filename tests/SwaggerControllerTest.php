<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs;

use Hyperf\ApiDocs\Exception\ApiDocsException;
use Hyperf\ApiDocs\Listener\BootAppRouteListener;
use Hyperf\ApiDocs\Swagger\SwaggerConfig;
use Hyperf\ApiDocs\Swagger\SwaggerController;
use Hyperf\ApiDocs\Swagger\SwaggerLlms;
use Hyperf\ApiDocs\Swagger\SwaggerOpenApi;
use Hyperf\ApiDocs\Swagger\SwaggerUiController;
use Hyperf\Context\Context;
use Hyperf\HttpMessage\Server\Response as PsrResponse;
use Hyperf\HttpMessage\Stream\SwooleFileStream;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\HttpServer\Contract\ResponseInterface;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal
 * @coversNothing
 */
class SwaggerControllerTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/apidocs_controller_' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        Context::destroy(ServerRequestInterface::class);
        m::close();
        if (is_dir($this->tempDir)) {
            foreach (scandir($this->tempDir) ?: [] as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                @unlink($this->tempDir . '/' . $item);
            }
            @rmdir($this->tempDir);
        }
    }

    public function testDocsWebPathPointsToPackageWebDirectory(): void
    {
        $controller = $this->createController('json');
        $property = new ReflectionProperty(SwaggerController::class, 'docsWebPath');
        $webPath = $property->getValue($controller);

        $this->assertDirectoryExists($webPath);
        $this->assertFileExists($webPath . '/swagger.html');
    }

    public function testLlmsMdAndDetailSupportYamlFormatAndReturnMarkdownHeader(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'YAML API', 'version' => '1.0.0'],
            'paths' => [
                '/ping' => [
                    'get' => [
                        'tags' => ['System'],
                        'summary' => 'Ping',
                        'operationId' => 'pingGet',
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ];
        file_put_contents($this->tempDir . '/http.yaml', Yaml::dump($openApi, 10, 2));

        $controller = $this->createController('yaml');

        $listResponse = $controller->llmsMd('http');
        $this->assertSame('text/markdown; charset=utf-8', $listResponse->getHeaderLine('content-type'));
        $this->assertStringContainsString('# YAML API', (string) $listResponse->getBody());
        $this->assertStringContainsString('GET /ping', (string) $listResponse->getBody());

        $detailResponse = $controller->llmsDetailMd('http', 'pingGet');
        $this->assertSame('text/markdown; charset=utf-8', $detailResponse->getHeaderLine('content-type'));
        $this->assertStringContainsString('`GET /ping`', (string) $detailResponse->getBody());
    }

    public function testLlmsMdThrowsWhenOpenApiFileMissing(): void
    {
        $controller = $this->createController('yaml');

        $this->expectException(ApiDocsException::class);
        $this->expectExceptionMessage('File not found: missing.yaml');

        $controller->llmsMd('missing');
    }

    public function testFileResponseHandlesFileWithoutExtension(): void
    {
        $filePath = $this->tempDir . '/LICENSE';
        file_put_contents($filePath, 'MIT');

        $controller = $this->createController('json');
        $method = new ReflectionMethod($controller, 'fileResponse');
        $response = $method->invoke($controller, $filePath);

        $body = $response->getBody();
        if ($body instanceof SwooleFileStream) {
            $this->assertSame($filePath, $body->getFilename());
        } else {
            $this->assertSame('MIT', (string) $body);
        }
        $this->assertSame('', $response->getHeaderLine('content-type'));
    }

    public function testSwaggerUiRendersHtmlUsingPackageTemplateAndUnifiedStream(): void
    {
        $config = m::mock(SwaggerConfig::class);
        $config->shouldReceive('getOutputDir')->andReturn($this->tempDir);
        $config->shouldReceive('getPrefixUrl')->andReturn('/swagger');
        $config->shouldReceive('getPrefixSwaggerResources')->andReturn('https://cdn.example.com/swagger-ui');
        $config->shouldReceive('getFormat')->andReturn('json');

        $openApi = m::mock(SwaggerOpenApi::class);
        $openApi->serverNameAll = ['http'];

        $controller = new SwaggerUiController(
            $config,
            $this->createMockResponse(),
            $openApi,
            new SwaggerLlms()
        );

        $response = $controller->swagger();

        $this->assertSame('text/html', $response->getHeaderLine('content-type'));
        $this->assertStringContainsString('/swagger/http.json', (string) $response->getBody());
        $this->assertStringContainsString('https://cdn.example.com/swagger-ui', (string) $response->getBody());
    }

    public function testControllerReadsFilesCreatedAfterInstantiation(): void
    {
        $lazyDir = $this->tempDir . '/lazy';
        $config = m::mock(SwaggerConfig::class);
        $config->shouldReceive('getOutputDir')->andReturn($lazyDir);
        $config->shouldReceive('getPrefixUrl')->andReturn('/swagger');
        $config->shouldReceive('getSwagger')->andReturn([]);
        $config->shouldReceive('getFormat')->andReturn('json');

        // 构造时目录尚未创建，不应抛异常
        $controller = new SwaggerController(
            $config,
            $this->createMockResponse(),
            m::mock(SwaggerOpenApi::class),
            new SwaggerLlms()
        );

        mkdir($lazyDir, 0755, true);
        file_put_contents($lazyDir . '/http.json', json_encode([
            'openapi' => '3.0.0',
            'info' => ['title' => 'Lazy API', 'version' => '1.0.0'],
            'paths' => [],
        ]));

        try {
            $jsonResponse = $controller->getJsonFile('http');
            $this->assertSame('application/json;charset=utf-8', $jsonResponse->getHeaderLine('content-type'));

            $mdResponse = $controller->llmsMd('http');
            $this->assertStringContainsString('# Lazy API', (string) $mdResponse->getBody());
        } finally {
            @unlink($lazyDir . '/http.json');
            @rmdir($lazyDir);
        }
    }

    public function testControllerBlocksPathTraversalInOpenApiFile(): void
    {
        $controller = $this->createController('json');

        $this->expectException(ApiDocsException::class);
        $this->expectExceptionMessage('File not found: ../secret.json');

        $controller->getJsonFile('../secret');
    }

    public function testRedocAndRapidocSupportServerQueryWithWhitelist(): void
    {
        $config = m::mock(SwaggerConfig::class);
        $config->shouldReceive('getOutputDir')->andReturn($this->tempDir);
        $config->shouldReceive('getPrefixUrl')->andReturn('/swagger');
        $config->shouldReceive('getFormat')->andReturn('json');

        $openApi = m::mock(SwaggerOpenApi::class);
        $openApi->serverNameAll = ['http', 'admin'];
        BootAppRouteListener::$httpServerName = 'http';

        $controller = new SwaggerUiController(
            $config,
            $this->createMockResponse(),
            $openApi,
            new SwaggerLlms()
        );

        $validRequest = m::mock(ServerRequestInterface::class);
        $validRequest->shouldReceive('getQueryParams')->andReturn(['server' => 'admin']);
        Context::set(ServerRequestInterface::class, $validRequest);

        $this->assertStringContainsString('/swagger/admin.json', (string) $controller->redoc()->getBody());
        $this->assertStringContainsString('admin.json', (string) $controller->rapidoc()->getBody());

        // 非白名单 server 自动回退主 HTTP Server
        $invalidRequest = m::mock(ServerRequestInterface::class);
        $invalidRequest->shouldReceive('getQueryParams')->andReturn(['server' => '../evil']);
        Context::set(ServerRequestInterface::class, $invalidRequest);

        $this->assertStringContainsString('/swagger/http.json', (string) $controller->redoc()->getBody());
        $this->assertStringContainsString('http.json', (string) $controller->rapidoc()->getBody());
    }

    public function testSwaggerOpenApiDeduplicatesServerNames(): void
    {
        $config = m::mock(SwaggerConfig::class);
        $config->shouldReceive('getSwagger')->andReturn([]);

        $openApi = new SwaggerOpenApi($config);
        $openApi->init('http');
        $openApi->init('admin');
        $openApi->init('http');

        $this->assertSame(['http', 'admin'], $openApi->serverNameAll);
    }

    private function createController(string $format): SwaggerController
    {
        $config = m::mock(SwaggerConfig::class);
        $config->shouldReceive('getOutputDir')->andReturn($this->tempDir);
        $config->shouldReceive('getPrefixUrl')->andReturn('/swagger');
        $config->shouldReceive('getSwagger')->andReturn(['servers' => [['url' => 'http://127.0.0.1:9501']]]);
        $config->shouldReceive('getFormat')->andReturn($format);

        return new SwaggerController(
            $config,
            $this->createMockResponse(),
            m::mock(SwaggerOpenApi::class),
            new SwaggerLlms()
        );
    }

    private function createMockResponse(): ResponseInterface
    {
        $response = m::mock(ResponseInterface::class);
        $response->shouldReceive('raw')->andReturnUsing(function (string $content) {
            return (new PsrResponse())->withBody(new SwooleStream($content));
        });
        $response->shouldReceive('withBody')->andReturnUsing(function (StreamInterface $stream) {
            return (new PsrResponse())->withBody($stream);
        });
        $response->shouldReceive('withAddedHeader')->andReturnUsing(function (string $name, mixed $value) {
            return (new PsrResponse())->withAddedHeader($name, $value);
        });

        return $response;
    }
}
