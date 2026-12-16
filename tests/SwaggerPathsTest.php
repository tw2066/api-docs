<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs;

use Hyperf\ApiDocs\Swagger\SwaggerCommon;
use Hyperf\ApiDocs\Swagger\SwaggerOpenApi;
use Hyperf\ApiDocs\Swagger\SwaggerPaths;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Annotation\AnnotationCollector;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
class SwaggerPathsTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
        AnnotationCollector::clear();
    }

    public function testOperationIdGeneration(): void
    {
        $container = m::mock(ContainerInterface::class);
        $config = m::mock(ConfigInterface::class);
        $logger = m::mock(StdoutLoggerInterface::class);
        $swaggerOpenApi = m::mock(SwaggerOpenApi::class);
        $swaggerCommon = new SwaggerCommon();

        $swaggerPaths = new SwaggerPaths(
            'http',
            $config,
            $logger,
            $swaggerOpenApi,
            $swaggerCommon
        );

        $reflection = new ReflectionClass($swaggerPaths);
        $property = $reflection->getProperty('operationIds');

        $this->assertIsArray($property->getValue($swaggerPaths));
    }

    public function testGetClassMethodPath(): void
    {
        $container = m::mock(ContainerInterface::class);
        $config = m::mock(ConfigInterface::class);
        $logger = m::mock(StdoutLoggerInterface::class);
        $swaggerOpenApi = m::mock(SwaggerOpenApi::class);
        $swaggerCommon = new SwaggerCommon();

        $swaggerPaths = new SwaggerPaths(
            'http',
            $config,
            $logger,
            $swaggerOpenApi,
            $swaggerCommon
        );

        $method = new ReflectionMethod($swaggerPaths, 'getClassMethodPath');

        $result = $method->invoke($swaggerPaths, 'Hyperf\ApiDocs\Controller\UserController', 'getUser');

        $this->assertStringContainsString('Hyperf\ApiDocs\Controller\UserController::getUser', $result);
    }

    public function testGetClassMethodPathWithShortNamespace(): void
    {
        $container = m::mock(ContainerInterface::class);
        $config = m::mock(ConfigInterface::class);
        $logger = m::mock(StdoutLoggerInterface::class);
        $swaggerOpenApi = m::mock(SwaggerOpenApi::class);
        $swaggerCommon = new SwaggerCommon();

        $swaggerPaths = new SwaggerPaths(
            'http',
            $config,
            $logger,
            $swaggerOpenApi,
            $swaggerCommon
        );

        $method = new ReflectionMethod($swaggerPaths, 'getClassMethodPath');

        $result = $method->invoke($swaggerPaths, 'Controller\UserController', 'index');

        $this->assertStringContainsString('Controller', $result);
        $this->assertStringContainsString('index', $result);
    }

    public function testOperationIdConflictAvoidsDuplicateMethodSuffixAndPreservesRoute(): void
    {
        $swaggerPaths = $this->createSwaggerPaths('http');
        $method = new ReflectionMethod($swaggerPaths, 'getOperationId');

        $id1 = $method->invoke($swaggerPaths, '/user/{id}', 'GET');
        $id2 = $method->invoke($swaggerPaths, '/user/id', 'GET');
        $id3 = $method->invoke($swaggerPaths, '/user-id', 'GET');

        $this->assertSame('userIdGet', $id1);
        $this->assertSame('userIdGet2', $id2);
        $this->assertSame('userIdGet3', $id3);
        $this->assertSame(['/user/{id}', 'get'], $swaggerPaths->getRouteByOperationId($id1));
        $this->assertSame(['/user/id', 'get'], $swaggerPaths->getRouteByOperationId($id2));
        $this->assertSame(['/user-id', 'get'], $swaggerPaths->getRouteByOperationId($id3));
    }

    public function testOperationIdIsolatedAcrossServers(): void
    {
        $httpPaths = $this->createSwaggerPaths('http');
        $adminPaths = $this->createSwaggerPaths('admin');
        $method = new ReflectionMethod(SwaggerPaths::class, 'getOperationId');

        $httpId = $method->invoke($httpPaths, '/health', 'GET');
        $adminId = $method->invoke($adminPaths, '/health', 'GET');

        $this->assertSame('healthGet', $httpId);
        $this->assertSame('healthGet', $adminId);
        $this->assertSame(['/health', 'get'], $httpPaths->getRouteByOperationId($httpId));
        $this->assertSame(['/health', 'get'], $adminPaths->getRouteByOperationId($adminId));
    }

    public function testOperationIdSkipsExistingNumberedId(): void
    {
        $swaggerPaths = $this->createSwaggerPaths('http');
        $method = new ReflectionMethod($swaggerPaths, 'getOperationId');

        $id1 = $method->invoke($swaggerPaths, '/user/{id}', 'GET');
        $id2 = $method->invoke($swaggerPaths, '/user/{id}', 'GET', 2);
        $id3 = $method->invoke($swaggerPaths, '/user/id', 'GET');

        $this->assertSame('userIdGet', $id1);
        $this->assertSame('userIdGet2', $id2);
        $this->assertSame('userIdGet3', $id3);
    }

    private function createSwaggerPaths(string $serverName): SwaggerPaths
    {
        return new SwaggerPaths(
            $serverName,
            m::mock(ConfigInterface::class),
            m::mock(StdoutLoggerInterface::class),
            m::mock(SwaggerOpenApi::class),
            new SwaggerCommon()
        );
    }
}
