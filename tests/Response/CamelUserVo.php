<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs\Response;

use Hyperf\ApiDocs\Annotation\ApiModel;
use Hyperf\ApiDocs\Annotation\ApiModelProperty;
use Hyperf\DTO\Annotation\Dto;
use Hyperf\DTO\Type\Convert;

#[ApiModel('用户列表项')]
#[Dto(responseConvert: Convert::CAMEL)]
class CamelUserVo
{
    #[ApiModelProperty(value: '用户 ID', example: 1, required: true)]
    public int $id;

    #[ApiModelProperty(value: '用户名', example: '张小明', required: true)]
    public string $nick_name;

    #[ApiModelProperty(value: '手机号', example: '13800000001', required: true)]
    public string $phone;

    #[ApiModelProperty(value: '最后登录时间，Unix 秒级时间戳', example: 1796860800, required: true)]
    public int $last_login_at;

    #[ApiModelProperty(value: '性别编码', example: '男', required: true)]
    public string $gender;

    public function setGender(int $gender): void
    {
        $this->gender = match ($gender) {
            1 => '男',
            2 => '女',
            default => '未知',
        };
    }
}
