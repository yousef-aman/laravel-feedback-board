<?php

use Illuminate\Support\Facades\Blade;
use Symfony\Component\Yaml\Yaml;

function boostFile(string $path): string
{
    return file_get_contents(dirname(__DIR__, 2).'/resources/boost/'.$path);
}

it('gives the skill the frontmatter Boost reads', function () {
    preg_match('/\A---\R(.*?)\R---\R(.*)\z/s', boostFile('skills/feedback-board-reports/SKILL.md'), $parts);
    $frontmatter = Yaml::parse($parts[1]);

    expect($frontmatter['name'])->toBe('feedback-board-reports')
        ->and($frontmatter['description'])->toBeString()->not->toBeEmpty();

    foreach (['list_reports', 'get_report', 'get_report_images', 'add_note', 'link_pull_request', 'user_written', 'finish_report', 'release_reply', 'set_priority', 'attach_fix_image', 'live: true', 'replace: true'] as $word) {
        expect($parts[2])->toContain($word);
    }
});

it('renders the guideline through Blade the way Boost does', function () {
    // Boost hides backticks and component tags from Blade before rendering.
    $source = str_replace(['`', '<x-'], ['___TICK___', '___X___'], boostFile('guidelines/core.blade.php'));

    $rendered = str_replace(['___TICK___', '___X___'], ['`', '<x-'], Blade::render($source));

    expect($rendered)->toContain('feedback-board:install', '<x-feedback-board::launcher />', 'resolveDevelopersUsing', 'feedback-board-reports', 'FEEDBACK_BOARD_MCP_OUTCOMES', '`off`', '`drafts`', '`send`');
});
