<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs\Response;

use Hyperf\DTO\Annotation\Dto;
use Hyperf\DTO\Annotation\JSONField;
use Hyperf\DTO\Type\Convert;

#[Dto(responseConvert: Convert::CAMEL)]
class CamelWithAliasVo
{
    #[JSONField('custom_user_code')]
    public string $user_code;

    public string $nick_name;
}
