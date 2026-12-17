<?php

namespace YousefAman\FeedbackBoard\Tests\Mcp;

use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Tests\TestCase;
use YousefAman\FeedbackBoard\Tests\TestUser;

class McpTestCase extends TestCase
{
    protected function setUp(): void
    {
        if (! class_exists(\Laravel\Mcp\Server::class)) {
            $this->markTestSkipped('laravel/mcp is not installed.');
        }

        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), \Laravel\Mcp\Server\McpServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('feedback-board.mcp.enabled', true);
    }

    protected function developer(string $email = 'dev@x.com'): TestUser
    {
        FeedbackBoard::resolveDevelopersUsing(fn () => true);

        return TestUser::create(['name' => 'Dev', 'email' => $email]);
    }
}
