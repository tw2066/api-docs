<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs\Response;

use Hyperf\DTO\Annotation\JSONField;

class JsonFieldOnlyVo
{
    #[JSONField('custom_code')]
    public string $user_code;

    public string $nick_name;
}
