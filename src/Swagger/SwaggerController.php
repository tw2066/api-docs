<?php

declare(strict_types=1);

namespace Hyperf\ApiDocs\Swagger;

use Hyperf\ApiDocs\Annotation\Api;
use Hyperf\ApiDocs\Exception\ApiDocsException;
use Hyperf\Engine\Constant;
use Hyperf\HttpMessage\Stream\SwooleFileStream;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\HttpServer\Contract\ResponseInterface;
use Phar;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use Psr\Http\Message\StreamInterface;
use Swow\Psr7\Message\BufferStream;

#[Api(hidden: true)]
class SwaggerController
{
    protected string $swaggerUiPath = BASE_PATH . '/vendor/tangwei/swagger-ui/dist';

    protected string $docsWebPath = __DIR__ . '/../web';

    protected string $outputDir = '';

    protected array $uiFileList = [];

    protected array $swaggerFileList = [];

    public function __construct(
        protected SwaggerConfig $swaggerConfig,
        protected ResponseInterface $response,
        protected SwaggerOpenApi $swaggerOpenApi,
        protected SwaggerLlms $swaggerLlms,
    ) {
        $this->outputDir = $this->swaggerConfig->getOutputDir();
    }

    public function getFile(string $file): PsrResponseInterface
    {
        $filePath = $this->resolveSafeFile($this->swaggerUiPath, $file);
        if ($filePath === null) {
            throw ApiDocsException::fileNotFound($file);
        }
        return $this->fileResponse($filePath);
    }

    public function getJsonFile(string $httpName): PsrResponseInterface
    {
        $file = $httpName . '.json';
        $filePath = $this->resolveSafeFile($this->outputDir, $file);
        if ($filePath === null) {
            throw ApiDocsException::fileNotFound($file);
        }
        return $this->fileResponse($filePath)->withHeader('content-type', 'application/json;charset=utf-8');
    }

    public function getYamlFile(string $httpName): PsrResponseInterface
    {
        $file = $httpName . '.yaml';
        $filePath = $this->resolveSafeFile($this->outputDir, $file);
        if ($filePath === null) {
            throw ApiDocsException::fileNotFound($file);
        }
        return $this->fileResponse($filePath)->withHeader('content-type', 'text/yaml;charset=utf-8');
    }

    public function llmsMd(string $httpName = 'http'): PsrResponseInterface
    {
        $prefix = $this->swaggerConfig->getPrefixUrl();
        $url = $this->swaggerConfig->getSwagger()['servers'][0]['url'] ?? '';
        if ($url) {
            $prefix = $url . $prefix;
        }
        $filePath = $this->resolveOpenApiFile($httpName);
        $content = $this->swaggerLlms->list($httpName, $filePath, $prefix);
        return $this->response->raw($content)->withHeader('content-type', 'text/markdown; charset=utf-8');
    }

    public function llmsDetailMd(string $httpName, string $operationId): PsrResponseInterface
    {
        $filePath = $this->resolveOpenApiFile($httpName);
        try {
            $content = $this->swaggerLlms->detail($operationId, $filePath);
        } catch (ApiDocsException) {
            return $this->response->raw("Operation not found: {$operationId}")->withStatus(404);
        }
        return $this->response->raw($content)->withHeader('content-type', 'text/markdown; charset=utf-8');
    }

    protected function resolveOpenApiFile(string $httpName): string
    {
        $format = $this->swaggerConfig->getFormat();
        $candidates = array_values(array_unique([$format, 'json', 'yaml']));
        foreach ($candidates as $ext) {
            $filePath = $this->resolveSafeFile($this->outputDir, $httpName . '.' . $ext);
            if ($filePath !== null) {
                return $filePath;
            }
        }
        throw ApiDocsException::fileNotFound($httpName . '.' . $format);
    }

    protected function resolveSafeFile(string $baseDir, string $fileName): ?string
    {
        if ($fileName === '' || $fileName === '.' || $fileName === '..' || str_contains($fileName, "\0") || basename($fileName) !== $fileName) {
            return null;
        }
        $realBaseDir = realpath($baseDir);
        if ($realBaseDir === false) {
            return null;
        }
        $realFilePath = realpath($realBaseDir . DIRECTORY_SEPARATOR . $fileName);
        if ($realFilePath === false || ! is_file($realFilePath) || ! str_starts_with($realFilePath, $realBaseDir . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $realFilePath;
    }

    protected function htmlResponse(string $contents): PsrResponseInterface
    {
        /** @var PsrResponseInterface $response */
        $response = $this->response;
        return $response
            ->withAddedHeader('content-type', 'text/html')
            ->withBody($this->createStream($contents));
    }

    protected function createStream(string $contents): StreamInterface
    {
        if ($this->getEngine() === 'Swow') {
            /* @phpstan-ignore-next-line */
            return new BufferStream($contents);
        }
        return new SwooleStream($contents);
    }

    protected function fileResponse(string $filePath): PsrResponseInterface
    {
        if (! $this->pharRunning() && $this->getEngine() === 'Swoole') {  // phar报错
            $stream = new SwooleFileStream($filePath);
        } else {
            $stream = $this->createStream((string) file_get_contents($filePath));
        }
        /** @var PsrResponseInterface $baseResponse */
        $baseResponse = $this->response;
        $response = $baseResponse->withBody($stream);

        $pathinfo = pathinfo($filePath);
        switch ($pathinfo['extension'] ?? '') {
            case 'js':
            case 'map':
                $response = $response->withAddedHeader('content-type', 'application/javascript')->withAddedHeader('cache-control', 'max-age=43200');
                break;
            case 'css':
                $response = $response->withAddedHeader('content-type', 'text/css')->withAddedHeader('cache-control', 'max-age=43200');
                break;
        }
        return $response;
    }

    protected function getSwaggerFileUrl($serverName): string
    {
        return $this->swaggerConfig->getPrefixUrl() . '/' . $serverName . '.' . $this->swaggerConfig->getFormat();
    }

    protected function getEngine(): string
    {
        return Constant::ENGINE;
    }

    private function pharRunning(): bool
    {
        return class_exists('Phar') && Phar::running();
    }
}
