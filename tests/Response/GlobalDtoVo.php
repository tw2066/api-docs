<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs\Response;

use Hyperf\DTO\Annotation\Dto;

#[Dto]
class GlobalDtoVo
{
    public string $nick_name;
}
