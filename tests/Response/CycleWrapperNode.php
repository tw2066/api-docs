<?php

declare(strict_types=1);

namespace HyperfTest\ApiDocs\Response;

class CycleWrapperNode
{
    public string $node_title;

    public ?CycleCamelNode $camel_node = null;
}
