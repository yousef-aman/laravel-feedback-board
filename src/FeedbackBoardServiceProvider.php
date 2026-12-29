<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard;

use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use YousefAman\FeedbackBoard\Console\Commands\AgentKeyCommand;
use YousefAman\FeedbackBoard\Console\Commands\ForgetReporterCommand;
use YousefAman\FeedbackBoard\Console\Commands\ReleaseRepliesCommand;

class FeedbackBoardServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('feedback-board')
            ->hasConfigFile()
            ->hasCommands([AgentKeyCommand::class, ForgetReporterCommand::class, ReleaseRepliesCommand::class])
            ->hasMigrations([
                'create_feedback_items_table',
                'create_feedback_comments_table',
                'create_feedback_attachments_table',
                'create_feedback_activities_table',
                'update_feedback_items_add_reporter_columns',
                'create_feedback_reads_table',
                'create_feedback_agent_keys_table',
                'update_feedback_agent_keys_add_level',
                'create_feedback_prepared_replies_table',
                'update_feedback_items_add_reporter_answer',
                'update_feedback_tables_add_indexes',
                'update_feedback_items_add_board_position',
                'update_feedback_tables_add_text_columns',
                'create_feedback_plan_tables',
            ])
            ->hasTranslations()
            ->hasViews()
            ->hasRoute('web')
            ->hasInstallCommand(function (InstallCommand $command) {
                $command
                    ->publishConfigFile()
                    ->publishMigrations()
                    ->askToRunMigrations()
                    ->endWith(fn (InstallCommand $command) => $this->printNextSteps($command));
            });
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FeedbackBoard::class);

        $this->app->singleton(
            \YousefAman\FeedbackBoard\Destinations\DestinationManager::class,
            fn ($app) => new \YousefAman\FeedbackBoard\Destinations\DestinationManager($app),
        );

        $this->app->singleton(
            \YousefAman\FeedbackBoard\Triage\TriageManager::class,
            fn ($app) => new \YousefAman\FeedbackBoard\Triage\TriageManager($app),
        );

        $this->app->bind(
            \YousefAman\FeedbackBoard\Context\PageResolver::class,
            fn () => new \YousefAman\FeedbackBoard\Context\PageResolver(base_path()),
        );

        $this->app->bind(
            \YousefAman\FeedbackBoard\Context\InertiaPage::class,
            fn () => new \YousefAman\FeedbackBoard\Context\InertiaPage(base_path()),
        );

        $this->app->bind(
            \YousefAman\FeedbackBoard\Context\AppInfo::class,
            fn () => new \YousefAman\FeedbackBoard\Context\AppInfo(base_path()),
        );

        $this->app->bind(
            \YousefAman\FeedbackBoard\Context\CaptureErrors::class,
            fn ($app) => new \YousefAman\FeedbackBoard\Context\CaptureErrors(
                $app->make(\YousefAman\FeedbackBoard\Context\ErrorBuffer::class),
                base_path(),
            ),
        );
    }

    public function packageBooted(): void
    {
        // Untyped, non-nullable parameter: Gate denies guests before this runs. The type check comes
        // first, so a developer rule written for staff never sees another guard's model.
        \Illuminate\Support\Facades\Gate::define('feedback-board.manage', function ($user): bool {
            $board = app(FeedbackBoard::class);

            return $board->onDeveloperGuard($user) && $board->resolveDeveloper($user);
        });

        \Illuminate\Support\Facades\Gate::define(
            'feedback-board.report',
            fn ($user): bool => app(FeedbackBoard::class)->resolveReporter($user),
        );

        \Illuminate\Support\Facades\Gate::policy(
            \YousefAman\FeedbackBoard\Models\FeedbackItem::class,
            \YousefAman\FeedbackBoard\Policies\FeedbackItemPolicy::class,
        );

        \Illuminate\Support\Facades\Event::subscribe(\YousefAman\FeedbackBoard\Listeners\SendFeedbackNotifications::class);
        \Illuminate\Support\Facades\Event::subscribe(\YousefAman\FeedbackBoard\Listeners\DispatchToDestinations::class);
        \Illuminate\Support\Facades\Event::subscribe(\YousefAman\FeedbackBoard\Listeners\TriageNewFeedback::class);
        \Illuminate\Support\Facades\Event::subscribe(\YousefAman\FeedbackBoard\Listeners\DiscardOutcomeReplyOnClose::class);

        // Registered always: CaptureErrors reads the config when an exception is reported.
        $this->callAfterResolving(\Illuminate\Contracts\Debug\ExceptionHandler::class, function ($handler): void {
            if (method_exists($handler, 'reportable')) {
                // Returns nothing: a callback that returns false would stop the host's own reporting.
                $handler->reportable(function (\Throwable $e): void {
                    if ($e instanceof \Symfony\Component\ErrorHandler\Error\FatalError
                        || ! config('feedback-board.context.enabled', true)
                        || ! config('feedback-board.context.errors.enabled', false)) {
                        return;
                    }

                    try {
                        app(\YousefAman\FeedbackBoard\Context\CaptureErrors::class)($e);
                    } catch (\Throwable) {
                    }
                });
            }
        });

        // The package routes' `auth`, across feedback-board.auth.guards. Livewire matches persistent
        // middleware by class, not alias, so component updates from package pages re-run it too.
        $this->app['router']->aliasMiddleware(
            \YousefAman\FeedbackBoard\Http\Middleware\AuthenticateFeedbackUser::ALIAS,
            \YousefAman\FeedbackBoard\Http\Middleware\AuthenticateFeedbackUser::class,
        );
        \Livewire\Livewire::addPersistentMiddleware([\YousefAman\FeedbackBoard\Http\Middleware\AuthenticateFeedbackUser::class]);
        \YousefAman\FeedbackBoard\Support\ComponentPin::register();

        $this->limitPerUser('feedback-board-reports', fn () => (int) config('feedback-board.api.rate_limit', 10));
        $this->limitPerUser('feedback-board-attachments', fn () => \YousefAman\FeedbackBoard\Http\Controllers\Api\ReportAttachmentController::PER_MINUTE);
        $this->limitPerUser('feedback-board-replies', fn () => \YousefAman\FeedbackBoard\Http\Controllers\Api\ReplyController::PER_MINUTE);

        if (\YousefAman\FeedbackBoard\Mcp\AgentAccess::available()) {
            \Illuminate\Support\Facades\RateLimiter::for('feedback-board-mcp', fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute((int) config('feedback-board.mcp.rate_limit', 60))
                ->by('feedback-board-mcp:'.$request->attributes->get(\YousefAman\FeedbackBoard\Http\Middleware\AuthenticateAgentKey::ATTRIBUTE)?->getKey()));

            \Illuminate\Support\Facades\RateLimiter::for('feedback-board-fix-image', fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('feedback-board-fix-image:'.$request->ip()));

            $this->loadRoutesFrom(__DIR__.'/../routes/mcp.php');
        }

        // Livewire 4 resolves "namespace::name" through registered class namespaces only;
        // Livewire 3 has no addNamespace() and resolves the explicit registrations below.
        if (method_exists(app('livewire'), 'addNamespace')) {
            \Livewire\Livewire::addNamespace('feedback-board', classNamespace: 'YousefAman\\FeedbackBoard\\Livewire');
        }

        \Livewire\Livewire::component('feedback-board::feedback-form', \YousefAman\FeedbackBoard\Livewire\FeedbackForm::class);
        \Livewire\Livewire::component('feedback-board::my-reports-board', \YousefAman\FeedbackBoard\Livewire\MyReportsBoard::class);
        \Livewire\Livewire::component('feedback-board::feedback-item-modal', \YousefAman\FeedbackBoard\Livewire\FeedbackItemModal::class);
        \Livewire\Livewire::component('feedback-board::text-edit', \YousefAman\FeedbackBoard\Livewire\TextEdit::class);
        \Livewire\Livewire::component('feedback-board::feedback-kanban', \YousefAman\FeedbackBoard\Livewire\FeedbackKanban::class);
        \Livewire\Livewire::component('feedback-board::feedback-detail', \YousefAman\FeedbackBoard\Livewire\FeedbackDetail::class);
        \Livewire\Livewire::component('feedback-board::agent-keys', \YousefAman\FeedbackBoard\Livewire\AgentKeys::class);
        // anonymous components in resources/views/components are auto-registered via ->hasViews('feedback-board')

        $this->publishes(
            [__DIR__.'/../resources/views/mail' => resource_path('views/vendor/feedback-board/mail')],
            'feedback-board-mail',
        );

        // Filament-only views (they use <x-filament-panels::*>) live outside resources/views so
        // `php artisan view:cache` does not compile them in apps without Filament.
        if (\YousefAman\FeedbackBoard\Support\Ui::livewirePanels()) {
            $this->loadViewsFrom(__DIR__.'/../resources/views-filament', 'feedback-board');
            $this->publishes(
                [__DIR__.'/../resources/views-filament' => resource_path('views/vendor/feedback-board')],
                'feedback-board-views',
            );
        }
    }

    /** @param  callable(): int  $perMinute  read on each request, as the app's config can change after boot */
    private function limitPerUser(string $name, callable $perMinute): void
    {
        \Illuminate\Support\Facades\RateLimiter::for($name, function (\Illuminate\Http\Request $request) use ($name, $perMinute) {
            $resolved = app(FeedbackBoard::class)->resolveUser();

            return \Illuminate\Cache\RateLimiting\Limit::perMinute($perMinute())
                ->by($name.':'.($resolved !== null ? $resolved['guard'].':'.$resolved['user']->getKey() : $request->ip()));
        });
    }

    protected function printNextSteps(InstallCommand $command): void
    {
        $command->newLine();
        $command->info('Next steps:');
        $command->line('  1. Add the launcher to your authenticated layout: <x-feedback-board::launcher />');
        $command->line('  2. In AppServiceProvider::boot(), tell the package who your developers are:');
        $command->line('       use YousefAman\\FeedbackBoard\\Facades\\FeedbackBoard;');
        $command->line('       FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->is_admin);');
        $command->line('       FeedbackBoard::notifyDevelopersUsing(fn () => \\App\\Models\\User::where(\'is_admin\', true)->get());');
        $command->line('  3. Reporters who sign in with another guard (a Filament client panel, for example)? List the');
        $command->line('     guards in feedback-board.auth.guards and the developers\' in feedback-board.auth.developer_guards.');
        $command->line('  4. Optional in-app notifications: run `php artisan make:notifications-table`, migrate,');
        $command->line('     and add \'database\' to feedback-board.notifications.channels.');

        // Not by the panel's class, which Filament's React panels have too: they take no plugins.
        if (interface_exists(\Filament\Contracts\Plugin::class)) {
            $command->line('  5. Register the Filament plugin in your panel provider:');
            $command->line('       ->plugin(\\YousefAman\\FeedbackBoard\\Filament\\FeedbackBoardPlugin::make())');
        }

        $command->line('  Pages without Livewire (Inertia, for example)? Set FEEDBACK_BOARD_SCREENS=shared; views published earlier keep theirs.');
        $command->line('  See the README for destinations, AI triage and the runner.');
        $command->newLine();
    }
}
