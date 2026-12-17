<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs;

use Hyperf\ApiDocs\Annotation\ApiModel;
use Hyperf\ApiDocs\Annotation\ApiModelProperty;
use Hyperf\ApiDocs\Swagger\GenerateProxyClass;
use Hyperf\ApiDocs\Swagger\GenerateResponses;
use Hyperf\ApiDocs\Swagger\SwaggerCommon;
use Hyperf\ApiDocs\Swagger\SwaggerComponents;
use Hyperf\ApiDocs\Swagger\SwaggerConfig;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Di\Annotation\AnnotationCollector;
use Hyperf\Di\MethodDefinitionCollector;
use Hyperf\Di\MethodDefinitionCollectorInterface;
use Hyperf\DTO\Annotation\Dto;
use Hyperf\DTO\DtoConfig;
use Hyperf\DTO\Scan\PropertyEnum;
use Hyperf\DTO\Scan\PropertyManager;
use Hyperf\DTO\Type\Convert;
use HyperfTest\ApiDocs\Request\Address;
use HyperfTest\ApiDocs\Request\DemoBodyRequest;
use HyperfTest\ApiDocs\Response\CamelUserVo;
use HyperfTest\ApiDocs\Response\CamelWithAliasVo;
use HyperfTest\ApiDocs\Response\CycleWrapperNode;
use HyperfTest\ApiDocs\Response\GlobalDtoVo;
use HyperfTest\ApiDocs\Response\JsonFieldOnlyVo;
use HyperfTest\ApiDocs\Response\NestedCamelWrapper;
use HyperfTest\ApiDocs\Response\NoneOverrideVo;
use HyperfTest\ApiDocs\Response\PlainSnakeVo;
use HyperfTest\ApiDocs\Response\SnakeOverrideVo;
use Mockery as m;
use OpenApi\Annotations\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
class ResponseConvertTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
        AnnotationCollector::clear();
    }

    /**
     * Issue #49：响应 DTO 指定 #[Dto(responseConvert: Convert::CAMEL)] 时，
     * 响应文档字段名与 required 列表应与实际驼峰响应保持一致，且保持原始 Schema 名称。
     */
    public function testResponseDtoWithCamelConvertMatchesActualResponse(): void
    {
        (new ApiModel('用户列表项'))->collectClass(CamelUserVo::class);
        (new Dto(Convert::CAMEL))->collectClass(CamelUserVo::class);
        (new ApiModelProperty(value: '用户 ID', example: 1, required: true))->collectProperty(CamelUserVo::class, 'id');
        (new ApiModelProperty(value: '用户名', example: '张小明', required: true))->collectProperty(CamelUserVo::class, 'nick_name');
        (new ApiModelProperty(value: '手机号', example: '13800000001', required: true))->collectProperty(CamelUserVo::class, 'phone');
        (new ApiModelProperty(value: '最后登录时间，Unix 秒级时间戳', example: 1796860800, required: true))->collectProperty(CamelUserVo::class, 'last_login_at');
        (new ApiModelProperty(value: '性别编码', example: '男', required: true))->collectProperty(CamelUserVo::class, 'gender');

        $components = $this->createComponents();
        $generateResponses = $this->makeGenerateResponses($components);

        $content = $this->invokeGetContent($generateResponses, CamelUserVo::class);

        $this->assertSame('#/components/schemas/CamelUserVo', $content['application/json']->schema->ref);
        $schemas = $components->getSchemas();
        $this->assertArrayHasKey('CamelUserVo', $schemas);
        $this->assertSame('用户列表项', $schemas['CamelUserVo']->description);
        $this->assertSame(
            ['id', 'nickName', 'phone', 'lastLoginAt', 'gender'],
            $this->propertyNames($schemas['CamelUserVo'])
        );
        $this->assertSame(
            ['id', 'nickName', 'phone', 'lastLoginAt', 'gender'],
            $schemas['CamelUserVo']->required
        );
    }

    /**
     * #[JSONField] 显式别名优先级应高于 #[Dto(responseConvert)]。
     */
    public function testJsonFieldAliasTakesPrecedenceOverResponseConvert(): void
    {
        $components = $this->createComponents();
        $schema = $components->generateSchemas(CamelWithAliasVo::class, isResponse: true);

        $this->assertSame(['custom_user_code', 'nickName'], $this->propertyNames($schema));
    }

    /**
     * 全局 responses_global_convert 的生效边界应与 DtoProxyClass 保持一致：
     * - 标有 #[Dto] 或 #[JSONField] 的类生效；
     * - 无 #[Dto] 且无 #[JSONField] 的普通类不生效；
     * - 类级 #[Dto(responseConvert: Convert::NONE / SNAKE)] 覆盖全局配置。
     */
    public function testGlobalResponsesConvertRespectsDtoProxyScopeAndClassOverride(): void
    {
        $dtoConfig = $this->createDtoConfig(Convert::CAMEL);
        $components = $this->createComponents(dtoConfig: $dtoConfig);

        $globalDtoSchema = $components->generateSchemas(GlobalDtoVo::class, isResponse: true);
        $this->assertSame(['nickName'], $this->propertyNames($globalDtoSchema));

        $jsonFieldOnlySchema = $components->generateSchemas(JsonFieldOnlyVo::class, isResponse: true);
        $this->assertSame(['custom_code', 'nickName'], $this->propertyNames($jsonFieldOnlySchema));

        $plainSchema = $components->generateSchemas(PlainSnakeVo::class, isResponse: true);
        $this->assertSame(['nick_name'], $this->propertyNames($plainSchema));

        $noneOverrideSchema = $components->generateSchemas(NoneOverrideVo::class, isResponse: true);
        $this->assertSame(['nick_name'], $this->propertyNames($noneOverrideSchema));

        $snakeOverrideSchema = $components->generateSchemas(SnakeOverrideVo::class, isResponse: true);
        $this->assertSame(['nick_name'], $this->propertyNames($snakeOverrideSchema));
    }

    /**
     * 同一 DTO 同时用作请求体与响应体（先请求后响应）：
     * 请求侧保留原始属性名，响应侧拆分为独立 Schema 并应用驼峰转换。
     */
    public function testSameDtoUsedForRequestThenResponseSplitsSchemas(): void
    {
        $components = $this->createComponents();

        $requestSchemaRef = $components->createSchema(type: CamelUserVo::class);
        $responseSchemaRef = $components->createSchema(type: CamelUserVo::class, isResponse: true);

        $this->assertSame('#/components/schemas/CamelUserVo', $requestSchemaRef->ref);
        $this->assertSame('#/components/schemas/CamelUserVoResponse', $responseSchemaRef->ref);

        $schemas = $components->getSchemas();
        $this->assertArrayHasKey('CamelUserVo', $schemas);
        $this->assertArrayHasKey('CamelUserVoResponse', $schemas);
        $this->assertSame(
            ['id', 'nick_name', 'phone', 'last_login_at', 'gender'],
            $this->propertyNames($schemas['CamelUserVo'])
        );
        $this->assertSame(
            ['id', 'nickName', 'phone', 'lastLoginAt', 'gender'],
            $this->propertyNames($schemas['CamelUserVoResponse'])
        );
    }

    /**
     * 同一 DTO 同时用作响应体与请求体（先响应后请求）：
     * 响应侧保留原始 Schema 名并应用驼峰转换，请求侧拆分为独立 Schema 且不被污染。
     */
    public function testSameDtoUsedForResponseThenRequestSplitsSchemas(): void
    {
        $components = $this->createComponents();

        $responseSchemaRef = $components->createSchema(type: CamelUserVo::class, isResponse: true);
        $requestSchemaRef = $components->createSchema(type: CamelUserVo::class);

        $this->assertSame('#/components/schemas/CamelUserVo', $responseSchemaRef->ref);
        $this->assertSame('#/components/schemas/CamelUserVoRequest', $requestSchemaRef->ref);

        $schemas = $components->getSchemas();
        $this->assertSame(
            ['id', 'nickName', 'phone', 'lastLoginAt', 'gender'],
            $this->propertyNames($schemas['CamelUserVo'])
        );
        $this->assertSame(
            ['id', 'nick_name', 'phone', 'last_login_at', 'gender'],
            $this->propertyNames($schemas['CamelUserVoRequest'])
        );
    }

    /**
     * 无响应转换差异的普通 DTO 在请求与响应中复用同一 Schema，不产生冗余拆分。
     */
    public function testUnconvertedDtoReusesSameSchemaAcrossRequestAndResponse(): void
    {
        $components = $this->createComponents();

        $requestSchemaRef = $components->createSchema(type: Address::class);
        $responseSchemaRef = $components->createSchema(type: Address::class, isResponse: true);

        $this->assertSame('#/components/schemas/Address', $requestSchemaRef->ref);
        $this->assertSame('#/components/schemas/Address', $responseSchemaRef->ref);
        $this->assertSame(['Address', 'User'], array_keys($components->getSchemas()));
    }

    /**
     * 外层普通包装类包含带 responseConvert 的嵌套子对象与对象数组：
     * 响应上下文应递归传递，且同包装类复用为请求/响应时能正确拆分引用。
     */
    public function testNestedAndArrayResponsePropagatesResponseContext(): void
    {
        $components = $this->createComponents();
        $generateResponses = $this->makeGenerateResponses($components);

        $requestRef = $components->createSchema(type: NestedCamelWrapper::class);
        $responseContent = $this->invokeGetContent($generateResponses, NestedCamelWrapper::class);
        $arrayResponseContent = $this->invokeGetContent($generateResponses, [CamelUserVo::class]);

        $this->assertSame('#/components/schemas/NestedCamelWrapper', $requestRef->ref);
        $this->assertSame('#/components/schemas/NestedCamelWrapperResponse', $responseContent['application/json']->schema->ref);
        $this->assertSame('array', $arrayResponseContent['application/json']->schema->type);
        $this->assertSame('#/components/schemas/CamelUserVoResponse', $arrayResponseContent['application/json']->schema->items->ref);

        $schemas = $components->getSchemas();
        $reqProps = $this->propertiesByName($schemas['NestedCamelWrapper']);
        $respProps = $this->propertiesByName($schemas['NestedCamelWrapperResponse']);

        $this->assertSame('#/components/schemas/CamelUserVo', $reqProps['user_info']->ref);
        $this->assertSame('#/components/schemas/CamelUserVo', $reqProps['user_list']->items->ref);
        $this->assertSame('#/components/schemas/CamelUserVoResponse', $respProps['user_info']->ref);
        $this->assertSame('#/components/schemas/CamelUserVoResponse', $respProps['user_list']->items->ref);
    }

    /**
     * 互相引用的 DTO 中有一侧启用 responseConvert 时，不应无限递归且请求/响应各自闭合指向正确 Schema。
     */
    public function testCircularReferenceWithResponseConvertSplitsCleanly(): void
    {
        $components = $this->createComponents();

        $requestRef = $components->createSchema(type: CycleWrapperNode::class);
        $responseRef = $components->createSchema(type: CycleWrapperNode::class, isResponse: true);

        $this->assertSame('#/components/schemas/CycleWrapperNode', $requestRef->ref);
        $this->assertSame('#/components/schemas/CycleWrapperNodeResponse', $responseRef->ref);

        $schemas = $components->getSchemas();
        $reqWrapperProps = $this->propertiesByName($schemas['CycleWrapperNode']);
        $respWrapperProps = $this->propertiesByName($schemas['CycleWrapperNodeResponse']);
        $reqCamelProps = $this->propertiesByName($schemas['CycleCamelNode']);
        $respCamelProps = $this->propertiesByName($schemas['CycleCamelNodeResponse']);

        $this->assertSame('#/components/schemas/CycleCamelNode', $reqWrapperProps['camel_node']->ref);
        $this->assertSame('#/components/schemas/CycleWrapperNode', $reqCamelProps['wrapper_node']->ref);
        $this->assertArrayHasKey('nick_name', $reqCamelProps);

        $this->assertSame('#/components/schemas/CycleCamelNodeResponse', $respWrapperProps['camel_node']->ref);
        $this->assertSame('#/components/schemas/CycleWrapperNodeResponse', $respCamelProps['wrapperNode']->ref);
        $this->assertArrayHasKey('nickName', $respCamelProps);
    }

    /**
     * ApiVariable 代理类应从源类读取 #[Dto(responseConvert)] 注解。
     */
    public function testProxyClassResolvesResponseConvertFromSourceClass(): void
    {
        $proxy = m::mock(GenerateProxyClass::class);
        $proxy->shouldReceive('getSourceClassname')
            ->with(PlainSnakeVo::class)
            ->andReturn(CamelUserVo::class);

        $components = $this->createComponents(proxy: $proxy);
        $schema = $components->generateSchemas(PlainSnakeVo::class, isResponse: true);

        $this->assertSame(['nickName'], $this->propertyNames($schema));
    }

    /**
     * 多 Server 场景下调用 setSchemas([]) 清空后重新生成，拆分后的响应 Schema 名称不应发生后缀漂移。
     */
    public function testMultiServerResetKeepsStableSplitSchemaNames(): void
    {
        $components = $this->createComponents();

        $components->createSchema(type: CamelUserVo::class);
        $firstResp = $components->createSchema(type: CamelUserVo::class, isResponse: true);
        $this->assertSame('#/components/schemas/CamelUserVoResponse', $firstResp->ref);

        $components->setSchemas([]);

        $components->createSchema(type: CamelUserVo::class);
        $secondResp = $components->createSchema(type: CamelUserVo::class, isResponse: true);
        $this->assertSame('#/components/schemas/CamelUserVoResponse', $secondResp->ref);
        $this->assertArrayHasKey('CamelUserVo', $components->getSchemas());
        $this->assertArrayHasKey('CamelUserVoResponse', $components->getSchemas());
    }

    /**
     * 确保 SwaggerComponents 构造函数中 DtoConfig 参数不是可选参数，
     * 否则 Hyperf DI DefinitionSource 会跳过自动注入导致全局配置失效。
     */
    public function testSwaggerComponentsDtoConfigConstructorParamIsInjectableByHyperfDi(): void
    {
        $constructor = (new ReflectionClass(SwaggerComponents::class))->getConstructor();
        $this->assertNotNull($constructor);

        $params = $constructor->getParameters();
        $this->assertCount(4, $params);
        $this->assertSame('dtoConfig', $params[3]->getName());
        $this->assertFalse($params[3]->isOptional());
    }

    private function createDtoConfig(?Convert $globalConvert = null): DtoConfig
    {
        $config = m::mock(ConfigInterface::class);
        $config->shouldReceive('get')->with('scan_cacheable', false)->andReturn(false);
        $config->shouldReceive('get')->with('dto', [])->andReturn(
            $globalConvert !== null ? ['responses_global_convert' => $globalConvert] : []
        );
        $config->shouldReceive('get')->with('api_docs', [])->andReturn([]);
        return new DtoConfig($config);
    }

    private function createComponents(?GenerateProxyClass $proxy = null, ?DtoConfig $dtoConfig = null): SwaggerComponents
    {
        $swaggerCommon = new SwaggerCommon();
        return new SwaggerComponents(
            $swaggerCommon,
            new PropertyManager($swaggerCommon, new PropertyEnum()),
            $proxy,
            $dtoConfig
        );
    }

    private function makeGenerateResponses(SwaggerComponents $components): GenerateResponses
    {
        $swaggerConfig = m::mock(SwaggerConfig::class);
        $swaggerConfig->shouldReceive('getResponsesCode')->andReturn('200');
        $swaggerConfig->shouldReceive('getGlobalReturnResponsesClass')->andReturn('');
        $swaggerConfig->shouldReceive('getResponses')->andReturn([]);

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->andReturn(false);
        $container->shouldReceive('get')->with(MethodDefinitionCollectorInterface::class)->andReturn(new MethodDefinitionCollector());

        $swaggerCommon = new SwaggerCommon();
        return new GenerateResponses(
            DemoBodyRequest::class,
            'getBo',
            [],
            $swaggerConfig,
            new MethodDefinitionCollector(),
            $container,
            $components,
            $swaggerCommon,
            m::mock(GenerateProxyClass::class),
        );
    }

    private function invokeGetContent(GenerateResponses $generateResponses, array|object|string $type): array
    {
        $method = new ReflectionMethod($generateResponses, 'getContent');
        $method->setAccessible(true);
        return $method->invoke($generateResponses, $type);
    }

    /**
     * @return string[]
     */
    private function propertyNames(Schema $schema): array
    {
        return array_map(static fn ($property) => $property->property, $schema->properties);
    }

    private function propertiesByName(Schema $schema): array
    {
        $result = [];
        foreach ($schema->properties as $property) {
            $result[$property->property] = $property;
        }
        return $result;
    }
}
