<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use YousefAman\FeedbackBoard\Actions\CreateFeedbackItem;
use YousefAman\FeedbackBoard\Enums\FeedbackType;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackAgentKey, FeedbackAttachment, FeedbackChecklist, FeedbackComment, FeedbackItem, FeedbackLabel, FeedbackMember, FeedbackPreparedReply, FeedbackRead, FeedbackTask};
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;

$models = [
    FeedbackActivity::class,
    FeedbackAgentKey::class,
    FeedbackAttachment::class,
    FeedbackChecklist::class,
    FeedbackComment::class,
    FeedbackItem::class,
    FeedbackLabel::class,
    FeedbackMember::class,
    FeedbackPreparedReply::class,
    FeedbackRead::class,
    FeedbackTask::class,
];

$orderedMigrations = [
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
];

function runOrderedPackageMigrations(array $orderedMigrations): void
{
    $dir = __DIR__.'/../../database/migrations';

    foreach ($orderedMigrations as $name) {
        $migration = require "{$dir}/{$name}.php";
        $migration->up();
    }
}

it('uses the default connection and global morph key type when database config is null', function () use ($models) {
    config([
        'feedback-board.database.connection' => null,
        'feedback-board.database.morph_key_type' => null,
    ]);

    expect(FeedbackDatabase::connectionName())->toBeNull()
        ->and(FeedbackDatabase::morphKeyType())->toBe(Builder::$defaultMorphKeyType);

    foreach ($models as $modelClass) {
        expect((new $modelClass)->getConnectionName())->toBeNull();
    }
});

it('routes all models, migrations, transactions, and afterCommit callbacks to the configured connection', function () use ($models, $orderedMigrations) {
    $originalDefault = config('database.default');

    try {
        config([
            'database.connections.feedback_central' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.connections.tenant_other' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'feedback-board.database.connection' => 'feedback_central',
            'feedback-board.database.morph_key_type' => null,
        ]);

        DB::purge('feedback_central');
        DB::purge('tenant_other');

        runOrderedPackageMigrations($orderedMigrations);

        // Switch default connection away to simulate a database-per-tenant request.
        config(['database.default' => 'tenant_other']);

        expect(FeedbackDatabase::connectionName())->toBe('feedback_central')
            ->and(Schema::connection('feedback_central')->hasTable('feedback_items'))->toBeTrue()
            ->and(Schema::connection('tenant_other')->hasTable('feedback_items'))->toBeFalse();

        foreach ($models as $modelClass) {
            expect((new $modelClass)->getConnectionName())->toBe('feedback_central');
        }

        $afterCommitRan = false;
        $item = FeedbackDatabase::transaction(function () use (&$afterCommitRan) {
            FeedbackDatabase::afterCommit(function () use (&$afterCommitRan) {
                $afterCommitRan = true;
            });

            return app(CreateFeedbackItem::class)->handle([
                'title' => 'Routed to central',
                'description' => 'Created while default connection is tenant_other.',
                'type' => FeedbackType::Bug,
            ], null);
        });

        expect($afterCommitRan)->toBeTrue()
            ->and($item->getConnectionName())->toBe('feedback_central')
            ->and(DB::connection('feedback_central')->table('feedback_items')->count())->toBe(1)
            ->and(Schema::connection('tenant_other')->hasTable('feedback_items'))->toBeFalse();
    } finally {
        config([
            'database.default' => $originalDefault,
            'feedback-board.database.connection' => null,
            'feedback-board.database.morph_key_type' => null,
        ]);
        DB::disconnect('feedback_central');
        DB::disconnect('tenant_other');
    }
});

it('creates uuid morph columns without mutating global Builder defaultMorphKeyType', function () use ($orderedMigrations) {
    $originalDefaultMorph = Builder::$defaultMorphKeyType;

    try {
        config([
            'database.connections.feedback_uuid' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'feedback-board.database.connection' => 'feedback_uuid',
            'feedback-board.database.morph_key_type' => 'uuid',
        ]);

        DB::purge('feedback_uuid');

        runOrderedPackageMigrations($orderedMigrations);

        expect(Builder::$defaultMorphKeyType)->toBe($originalDefaultMorph)
            ->and(FeedbackDatabase::morphKeyType())->toBe('uuid');

        $uuid = (string) Str::uuid();
        $item = FeedbackItem::query()->create([
            'project' => 'default',
            'reporter_type' => 'App\\Models\\User',
            'reporter_id' => $uuid,
            'title' => 'UUID reporter test',
            'type' => 'bug',
            'status' => 'new',
        ]);

        expect($item->getAttribute('reporter_id'))->toBe($uuid)
            ->and(DB::connection('feedback_uuid')->table('feedback_items')->where('reporter_id', $uuid)->count())->toBe(1);

        $readRow = FeedbackRead::query()->create([
            'feedback_item_id' => $item->getKey(),
            'reader_type' => 'App\\Models\\User',
            'reader_id' => $uuid,
            'read_at' => now(),
        ]);

        expect($readRow->getAttribute('reader_id'))->toBe($uuid);
    } finally {
        config([
            'feedback-board.database.connection' => null,
            'feedback-board.database.morph_key_type' => null,
        ]);
        DB::disconnect('feedback_uuid');
    }
});
