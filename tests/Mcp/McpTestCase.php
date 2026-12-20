<?php

namespace YousefAman\FeedbackBoard\Tests\Mcp;

use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Http\Middleware\AuthenticateAgentKey;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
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

    protected function keyFor(TestUser $dev, string $level = 'drafts', string $ceiling = 'drafts'): FeedbackAgentKey
    {
        config()->set('feedback-board.mcp.outcomes', $ceiling);
        ['key' => $key] = FeedbackAgentKey::issue($dev, 'test', AgentLevel::from($level));
        $this->app['request']->attributes->set(AuthenticateAgentKey::ATTRIBUTE, $key);

        return $key;
    }
}
