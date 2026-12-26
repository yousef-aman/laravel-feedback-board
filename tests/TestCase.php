<?php

namespace YousefAman\FeedbackBoard\Tests;

use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use YousefAman\FeedbackBoard\FeedbackBoardServiceProvider;

class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        // Livewire keeps @assets bookkeeping in statics that only flushState() resets.
        app('livewire')->flushState();

        \YousefAman\FeedbackBoard\Support\Ui::useStylesheetPath(null);
        \YousefAman\FeedbackBoard\Support\DeveloperReads::resetMigrationWarning();
    }

    protected function getPackageProviders($app): array
    {
        return [FeedbackBoardServiceProvider::class, \Livewire\LivewireServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('feedback-board.ai.lock_store', 'array');

        // Parallel processes share Testbench's skeleton, so each compiles views into its own folder.
        if (isset($_SERVER['TEST_TOKEN'])) {
            $app['config']->set('view.compiled', sys_get_temp_dir().'/feedback-board-tests/views-'.$_SERVER['TEST_TOKEN']);
        }
    }

    protected function defineDatabaseMigrations(): void
    {
        \Illuminate\Support\Facades\Schema::create('users', function ($t) {
            $t->id(); $t->string('name')->nullable(); $t->string('email')->nullable();
        });
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /** @return array<string, string> the snapshots of the components in a page, by name */
    protected function snapshotsIn(string $html): array
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $found);
        $snapshots = array_map(fn (string $json) => htmlspecialchars_decode($json, ENT_QUOTES), $found[1]);

        return array_combine(array_map(fn (string $json) => json_decode($json, true)['memo']['name'], $snapshots), $snapshots);
    }

    /**
     * An update as the browser sends it, which Livewire::test() does not: the persistent middleware
     * of the component's page runs. Each entry of $calls is [snapshot, method, ...parameters].
     */
    protected function updateComponents(array ...$calls): TestResponse
    {
        app('livewire')->flushState();

        return $this->call('POST', app('livewire')->getUpdateUri(), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LIVEWIRE' => '1'], content: json_encode([
            'components' => array_map(fn (array $call) => [
                'snapshot' => $call[0],
                'updates' => (object) [],
                'calls' => [['path' => '', 'method' => $call[1], 'params' => array_slice($call, 2)]],
            ], $calls),
        ]));
    }
}
