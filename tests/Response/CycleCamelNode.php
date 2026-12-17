<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs\Response;

use Hyperf\DTO\Annotation\Dto;
use Hyperf\DTO\Type\Convert;

#[Dto(responseConvert: Convert::CAMEL)]
class CycleCamelNode
{
    public ?CycleWrapperNode $wrapper_node = null;

    public string $nick_name;
}
