<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs\Request;

class ValidationConstraintSchema
{
    public string $username;

    public ?string $email = null;

    public ?string $website = null;

    public ?string $birthday = null;

    public ?string $uuid = null;

    public ?string $ipv4 = null;

    public ?string $ipv6 = null;

    public int $age;

    public float $score;

    public string $code;

    public string $mobile;

    /**
     * @var string[]
     */
    public array $tags = [];

    public string $composite;

    public mixed $extra;
}
