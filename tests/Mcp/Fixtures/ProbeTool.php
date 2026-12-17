<?php

namespace YousefAman\FeedbackBoard\Tests\Mcp\Fixtures;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Throwable;
use YousefAman\FeedbackBoard\Mcp\Tools\AgentTool;

#[Name('probe')]
#[Description('Answers the id of the report it finds.')]
class ProbeTool extends AgentTool
{
    public static ?Throwable $throw = null;

    protected function run(Request $request): Response|ResponseFactory
    {
        if (self::$throw !== null) {
            throw self::$throw;
        }

        return Response::text((string) $this->findReport($request)->id);
    }
}
