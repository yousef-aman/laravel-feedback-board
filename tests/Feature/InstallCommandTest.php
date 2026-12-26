<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use YousefAman\FeedbackBoard\FeedbackBoardServiceProvider;

function publishedFeedbackMigrations(): array
{
    $files = [
        ...(glob(database_path('migrations/*_create_feedback_*_table.php')) ?: []),
        ...(glob(database_path('migrations/*_update_feedback_items_add_reporter_columns.php')) ?: []),
        ...(glob(database_path('migrations/*_update_feedback_agent_keys_add_level.php')) ?: []),
        ...(glob(database_path('migrations/*_update_feedback_items_add_reporter_answer.php')) ?: []),
        ...(glob(database_path('migrations/*_update_feedback_tables_add_indexes.php')) ?: []),
        ...(glob(database_path('migrations/*_update_feedback_items_add_board_position.php')) ?: []),
    ];
    sort($files);

    return $files;
}

// Published into a folder of this process, not into Testbench's skeleton, which every test app
// (and every parallel process) loads its config from.
beforeEach(function () {
    $this->installRoot = sys_get_temp_dir().'/feedback-board-install-'.getmypid();
    File::deleteDirectory($this->installRoot);
    File::ensureDirectoryExists($this->installRoot.'/config');
    File::ensureDirectoryExists($this->installRoot.'/database/migrations');

    $this->app->useConfigPath($this->installRoot.'/config');
    $this->app->useDatabasePath($this->installRoot.'/database');
    $this->app->register(FeedbackBoardServiceProvider::class, force: true);
});

afterEach(fn () => File::deleteDirectory($this->installRoot));

it('publishes the config and the twelve migrations, then prints the next steps', function () {
    $this->artisan('feedback-board:install')
        ->expectsConfirmation('Would you like to run the migrations now?', 'no')
        ->expectsOutputToContain('<x-feedback-board::launcher />')
        ->expectsOutputToContain('use YousefAman\\FeedbackBoard\\Facades\\FeedbackBoard;')
        ->expectsOutputToContain('FeedbackBoard::resolveDevelopersUsing')
        ->expectsOutputToContain('make:notifications-table')
        ->expectsOutputToContain('\\YousefAman\\FeedbackBoard\\Filament\\FeedbackBoardPlugin::make()')
        ->assertSuccessful();

    expect(File::exists(config_path('feedback-board.php')))->toBeTrue()
        ->and(publishedFeedbackMigrations())->toHaveCount(12)
        ->and(basename(last(publishedFeedbackMigrations())))->toEndWith('_update_feedback_items_add_board_position.php')
        ->and(Artisan::all()['feedback-board:install']->isHidden())->toBeTrue();
});

it('is safe to re-run: keeps an edited config and does not duplicate migrations', function () {
    $this->artisan('feedback-board:install')
        ->expectsConfirmation('Would you like to run the migrations now?', 'no')
        ->assertSuccessful();
    File::append(config_path('feedback-board.php'), "\n// edited by the host app\n");

    // A later run recomputes the publish map with new timestamps; without filename
    // reuse it would publish a second set of migrations.
    $this->travel(2)->minutes();
    $this->app->register(FeedbackBoardServiceProvider::class, force: true);

    $this->artisan('feedback-board:install')
        ->expectsConfirmation('Would you like to run the migrations now?', 'no')
        ->assertSuccessful();

    expect(publishedFeedbackMigrations())->toHaveCount(12)
        ->and(File::get(config_path('feedback-board.php')))->toContain('// edited by the host app');
});

it('points pages without Livewire at the shared screens', function () {
    $this->artisan('feedback-board:install')
        ->expectsConfirmation('Would you like to run the migrations now?', 'no')
        ->expectsOutputToContain('FEEDBACK_BOARD_SCREENS=shared')
        ->assertSuccessful();
});

it('points apps whose reporters use another guard at auth.guards', function () {
    $this->artisan('feedback-board:install')
        ->expectsConfirmation('Would you like to run the migrations now?', 'no')
        ->expectsOutputToContain('feedback-board.auth.guards')
        ->assertSuccessful();
});
