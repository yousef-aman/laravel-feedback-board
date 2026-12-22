<?php

declare(strict_types=1);

use YousefAman\FeedbackBoard\Mcp\Support\ReportPresenter;

it('documents the MCP contract', function () {
    $doc = file_get_contents(__DIR__.'/../../docs/mcp.md');

    $needles = [
        'Contract version: v1',
        'list_reports', 'get_report', 'get_report_images', 'add_note', 'link_pull_request',
        'status', 'type', 'priority', 'limit', 'page', 'id', 'thread_page', 'body', 'url',
        '30,000', '8 MB', 'reporter_answer', '{answer, at, comment_id}',
        'finish_report', 'release_reply', 'set_priority', 'attach_fix_image',
        'reply', 'outcome', 'live', 'commit', 'replace', 'priority',
        'FEEDBACK_BOARD_MCP_OUTCOMES', 'feedback-board:release-replies', 'work-reports',
        'anthropic/requiresUserInteraction', '`notes`', '`drafts`', '`send`',
        ...ReportPresenter::USER_WRITTEN,
    ];

    foreach ($needles as $needle) {
        expect($doc)->toContain($needle);
    }
});

it('links the MCP docs from the README and names the switch', function () {
    $readme = file_get_contents(__DIR__.'/../../README.md');

    expect($readme)->toContain('docs/mcp.md', 'FEEDBACK_BOARD_MCP', 'FEEDBACK_BOARD_MCP_OUTCOMES', 'feedback-board:release-replies');
});
