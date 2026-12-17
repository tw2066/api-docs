<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs\Response;

class NestedCamelWrapper
{
    public CamelUserVo $user_info;

    /**
     * @var CamelUserVo[]
     */
    public array $user_list = [];
}
