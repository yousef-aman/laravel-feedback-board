<?php

use Illuminate\Support\Facades\Schema;

it('has an index for every column that a report is found by', function (string $table, string $column) {
    $first = array_map(fn (array $index) => $index['columns'][0], Schema::getIndexes($table));

    expect($first)->toContain($column);
})->with([
    ['feedback_comments', 'feedback_item_id'],
    ['feedback_attachments', 'feedback_item_id'],
    ['feedback_attachments', 'feedback_comment_id'],
    ['feedback_activities', 'feedback_item_id'],
    ['feedback_reads', 'feedback_item_id'],
    ['feedback_prepared_replies', 'feedback_item_id'],
]);

it('adds the indexes once, and takes away only its own', function () {
    $migration = require __DIR__.'/../../database/migrations/update_feedback_tables_add_indexes.php';
    $columns = fn () => array_column(Schema::getIndexes('feedback_attachments'), 'columns');
    $before = $columns();

    $migration->up();
    expect($columns())->toBe($before);

    $migration->down();
    $migration->down();
    $migration->up();
    expect($columns())->toEqualCanonicalizing($before);
});
