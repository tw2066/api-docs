<?php

declare(strict_types=1);

namespace Hyperf\ApiDocs\Swagger;

use Hyperf\Di\ReflectionManager;
use Hyperf\DTO\DtoCommon;
use Hyperf\DTO\JsonMapper;
use Hyperf\DTO\Mapper;
use Hyperf\DTO\Type\PhpType;
use OpenApi\Generator;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

class SwaggerCommon extends DtoCommon
{
    protected array $classNameCache = [];

    protected array $simpleClassNameCache = [];

    /**
     * 用于读取构造函数体内动态赋值的默认值兜底，按类名缓存最多实例化一次.
     *
     * @var array<string, ?object>
     */
    protected array $defaultInstanceCache = [];

    private ?JsonMapper $dtoMapper = null;

    public function setDtoMapper(JsonMapper $dtoMapper): void
    {
        $this->dtoMapper = $dtoMapper;
    }

    public function getDtoMapper(): JsonMapper
    {
        return $this->dtoMapper ?? Mapper::getJsonMapper();
    }

    public function syncDtoMapper(): void
    {
        $this->bIgnoreVisibility = $this->getDtoMapper()->bIgnoreVisibility;
    }

    public function inspectDtoProperty(ReflectionClass $rc, string $name): array
    {
        $this->syncDtoMapper();
        return $this->inspectPropertyMetadata($rc, $name);
    }

    public function resolveDtoClass(?string $type): ?string
    {
        // 文档期没有运行时入参：不执行 callable classMap，标量目标降级为通用 object。
        return $this->getDtoMapper()->resolveMappedClass($type, null, false);
    }

    public function getComponentsName(string $className): string
    {
        return '#/components/schemas/' . $this->getSimpleClassName($className);
    }

    public function simpleClassNameClear(): void
    {
        $this->classNameCache = [];
        $this->simpleClassNameCache = [];
        $this->defaultInstanceCache = [];
    }

    /**
     * 获取简单php类名
     */
    public function getSimpleClassName(?string $className): string
    {
        if (empty($className)) {
            $className = 'Null';
        }
        $className = ltrim($className, '\\');
        if (isset($this->classNameCache[$className])) {
            return $this->classNameCache[$className];
        }
        $pos = strrpos($className, '\\');
        $simpleClassName = $className;
        if ($pos !== false) {
            $simpleClassName = substr($className, $pos + 1);
        }

        $simpleClassName = $this->getSimpleClassNameNum(ucfirst($simpleClassName));
        $this->classNameCache[$className] = $simpleClassName;
        return $simpleClassName;
    }

    /**
     * 分配不与现有简单类名冲突的唯一 Schema 名称，并与类短名缓存共享去重表.
     * 传入 cacheKey 时，多 Server 重复生成会复用同一名称，避免后缀漂移。
     */
    public function allocateSimpleClassName(string $baseName, ?string $cacheKey = null): string
    {
        if ($cacheKey !== null && isset($this->classNameCache[$cacheKey])) {
            return $this->classNameCache[$cacheKey];
        }
        $simpleClassName = $this->getSimpleClassNameNum(ucfirst($baseName));
        if ($cacheKey !== null) {
            $this->classNameCache[$cacheKey] = $simpleClassName;
        }
        return $simpleClassName;
    }

    /**
     * 获取swagger类型
     */
    public function getSwaggerType(mixed $phpType): ?string
    {
        return match ($phpType) {
            'int', 'integer' => 'integer',
            'boolean', 'bool' => 'boolean',
            'double', 'float', 'number' => 'number',
            'array' => 'array',
            'object' => 'object',
            'string' => 'string',
            default => null,
        };
    }

    /**
     * 通过PHP类型 获取SwaggerType类型
     */
    public function getSimpleType2SwaggerType(?string $phpType): ?string
    {
        return match ($phpType) {
            'int', 'integer' => 'integer',
            'boolean', 'bool' => 'boolean',
            'double', 'float' => 'number',
            'string', 'mixed' => 'string',
            default => null,
        };
    }

    public function getPhpType(mixed $type): string
    {
        if (is_string($type) && $this->isSimpleType($type)) {
            return $type;
        }
        if ($type instanceof PhpType) {
            return $type->getValue();
        }

        if (is_object($type) && $type::class !== 'stdClass') {
            return '\\' . $type::class;
        }
        if (is_string($type) && (class_exists($type) || interface_exists($type))) {
            return '\\' . trim($type, '\\');
        }
        return 'mixed';
    }

    public function getPropertyDefaultValue(string $className, ReflectionProperty $reflectionProperty): mixed
    {
        if ($reflectionProperty->hasDefaultValue()) {
            return $reflectionProperty->getDefaultValue();
        }

        if ($reflectionProperty->isPromoted()) {
            $declaringConstructor = $reflectionProperty->getDeclaringClass()->getConstructor();
            if ($declaringConstructor !== null) {
                $fieldName = $reflectionProperty->getName();
                foreach ($declaringConstructor->getParameters() as $parameter) {
                    if ($parameter->getName() === $fieldName) {
                        return $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : Generator::UNDEFINED;
                    }
                }
            }
            return Generator::UNDEFINED;
        }

        // 无构造函数时，未声明默认值的有类型属性不会被初始化，直接跳过实例化。
        $targetConstructor = ReflectionManager::reflectClass($className)->getConstructor();
        if ($targetConstructor === null) {
            return Generator::UNDEFINED;
        }

        $obj = $this->getCachedDefaultInstance($className);
        if ($obj !== null) {
            return $reflectionProperty->isInitialized($obj) ? $reflectionProperty->getValue($obj) : Generator::UNDEFINED;
        }

        $fieldName = $reflectionProperty->getName();
        $classVars = get_class_vars($className);
        if (isset($classVars[$fieldName])) {
            return $classVars[$fieldName];
        }
        return Generator::UNDEFINED;
    }

    protected function getCachedDefaultInstance(string $className): ?object
    {
        if (array_key_exists($className, $this->defaultInstanceCache)) {
            return $this->defaultInstanceCache[$className];
        }
        try {
            $this->defaultInstanceCache[$className] = \Hyperf\Support\make($className);
        } catch (Throwable) {
            $this->defaultInstanceCache[$className] = null;
        }
        return $this->defaultInstanceCache[$className];
    }

    private function getSimpleClassNameNum(string $className, int $num = 0): string
    {
        $simpleClassName = $className . ($num > 0 ? '_' . $num : '');
        if (isset($this->simpleClassNameCache[$simpleClassName])) {
            return $this->getSimpleClassNameNum($className, $num + 1);
        }
        $this->simpleClassNameCache[$simpleClassName] = $num;
        return $simpleClassName;
    }
}
