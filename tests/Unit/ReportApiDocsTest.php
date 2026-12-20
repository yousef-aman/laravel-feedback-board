<?php

declare(strict_types=1);

it('documents the report API contract', function () {
    $doc = file_get_contents(__DIR__.'/../../docs/report-api.md');

    $needles = [
        'Contract version: v1', 'api/v1/reports', '/attachments', 'feedbackBoard',
        '201', '401', '403', '409', '413', '419', '422', '429',
        '30 minutes', 'max_files', 'open_until', 'page.inertia.component',
        'guard', 'locale', 'signature',
    ];

    foreach ($needles as $needle) {
        expect($doc)->toContain($needle);
    }
});

it('shows the three set-up steps in the README', function () {
    $readme = file_get_contents(__DIR__.'/../../README.md');

    foreach ([
        'npm install ./vendor/yousefaman/laravel-feedback-board/ui',
        'FeedbackBoard::reportConfig()',
        '@yousefaman/feedback-board-ui/inertia',
        'docs/report-api.md',
    ] as $needle) {
        expect($readme)->toContain($needle);
    }
});

it('no longer promises the hub', function () {
    $readme = file_get_contents(__DIR__.'/../../README.md');

    expect($readme)->not->toContain('developer hub')
        ->and($readme)->toContain('Receiving signed reports from another system is planned — see the [Roadmap](#roadmap).')
        ->and($readme)->toContain('Shipped in 1.1: report context and the MCP server. Shipped in 1.2: the report API and the React button for Inertia apps.')
        ->and($readme)->toContain('Planned: receiving signed reports from another system, and Filament Neo support once Neo reaches beta.');
});
