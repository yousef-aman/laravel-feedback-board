<?php

namespace YousefAman\FeedbackBoard\Tests\Mcp\Fixtures;

use Laravel\Mcp\Server;

class ProbeServer extends Server
{
    protected array $tools = [ProbeTool::class];
}
