<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use YousefAman\FeedbackBoard\Actions\TransitionStatus;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Mcp\Support\ReportPresenter;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Tests\TestUser;

function attach(FeedbackItem $item, string $name, string $mime, ?int $commentId = null): FeedbackAttachment
{
    return FeedbackAttachment::create([
        'feedback_item_id' => $item->id, 'feedback_comment_id' => $commentId, 'disk' => 'local',
        'path' => "x/{$name}", 'original_name' => $name, 'mime' => $mime, 'size' => 99,
    ]);
}

function threadItem(int $count, int $length = 12000): FeedbackItem
{
    $item = FeedbackItem::factory()->create();
    foreach (range(1, $count) as $i) {
        FeedbackComment::factory()->create([
            'feedback_item_id' => $item->id, 'body' => str_repeat((string) $i, $length), 'created_at' => now()->subMinutes(10 - $i),
        ]);
    }

    return $item;
}

it('presents every field of a full report', function () {
    $item = FeedbackItem::factory()->create([
        'title' => 'Crash', 'description' => 'It breaks', 'priority' => 'high',
        'meta' => [
            'url' => 'https://app.test/orders/15?token=abc#x', 'locale' => 'ar', 'user_agent' => 'Firefox',
            'context' => ['errors' => [['message' => 'Boom']]],
        ],
        'ai_state' => ['triage' => ['status' => 'completed', 'suggested_type' => 'bug', 'suggested_priority' => 'high', 'summary' => 'Sum']],
    ]);
    $item->forceFill(['external_refs' => ['pr_url' => 'https://git.test/pr/1', 'github' => ['html_url' => 'https://git.test/i/2']]])->save();
    $reportFile = attach($item, 'shot.png', 'image/png');
    $comment = FeedbackComment::factory()->create(['feedback_item_id' => $item->id]);
    $commentFile = attach($item, 'log.txt', 'text/plain', $comment->id);

    $data = ReportPresenter::present($item->fresh());

    expect(array_keys($data))->toBe([
        'id', 'url', 'title', 'description', 'type', 'status', 'priority', 'created_at', 'page_url', 'locale', 'browser',
        'triage', 'context', 'links', 'attachments', 'images', 'comments', 'comments_total', 'thread_page', 'has_older', 'user_written',
    ])
        ->and($data['id'])->toBe($item->id)
        ->and($data['title'])->toBe('Crash')
        ->and($data['created_at'])->toBe($item->fresh()->created_at->toIso8601String())
        ->and($data['page_url'])->toBe('https://app.test/orders/15')
        ->and($data['locale'])->toBe('ar')
        ->and($data['browser'])->toBe('Firefox')
        ->and($data['triage'])->toBe(['suggested_type' => 'bug', 'suggested_priority' => 'high', 'summary' => 'Sum'])
        ->and($data['context'])->toBe(['errors' => [['message' => 'Boom']]])
        ->and($data['links'])->toBe(['pr_url' => 'https://git.test/pr/1', 'github_issue_url' => 'https://git.test/i/2'])
        ->and($data['attachments'])->toBe([['id' => $reportFile->id, 'name' => 'shot.png', 'mime' => 'image/png', 'size' => 99, 'image' => true]])
        ->and($data['images'])->toBe(['report' => 1, 'thread' => 0])
        ->and($data['comments'][0]['attachments'])->toBe([['id' => $commentFile->id, 'name' => 'log.txt', 'mime' => 'text/plain', 'size' => 99, 'image' => false]])
        ->and($data['comments_total'])->toBe(1)
        ->and($data['thread_page'])->toBe(1)
        ->and($data['has_older'])->toBeFalse()
        ->and($data['user_written'])->toBe(ReportPresenter::USER_WRITTEN);
});

it('leaves out what a report does not have', function () {
    $item = FeedbackItem::factory()->create(['meta' => ['url' => 'javascript:alert(1)']]);

    $data = ReportPresenter::present($item);

    expect($data)->not->toHaveKeys(['page_url', 'locale', 'browser', 'triage', 'context', 'links'])
        ->and($data['attachments'])->toBe([])
        ->and($data['comments'])->toBe([]);
});

it('never outputs the stored reporter name or e-mail', function () {
    $user = TestUser::create(['name' => 'Nora Reporter', 'email' => 'nora@example.com']);
    $item = FeedbackItem::factory()->create([
        'reporter_type' => $user->getMorphClass(), 'reporter_id' => $user->id,
        'reporter_name' => 'Nora Reporter', 'reporter_email' => 'nora@example.com',
        'title' => 'Broken page', 'description' => 'Nothing loads',
    ]);
    FeedbackComment::factory()->create([
        'feedback_item_id' => $item->id, 'author_type' => $user->getMorphClass(), 'author_id' => $user->id, 'body' => 'Still broken',
    ]);

    $json = json_encode(ReportPresenter::present($item->fresh()));

    expect($json)->not->toContain('Nora')->and($json)->not->toContain('nora@example.com');
});

it('names team members and leaves the reporter out of comment authors', function () {
    $dev = TestUser::create(['name' => 'Dina Dev', 'email' => 'dina@example.com']);
    $reporter = TestUser::create(['name' => 'Rami', 'email' => 'rami@example.com']);
    $item = FeedbackItem::factory()->create();
    $at = now()->subMinutes(5);
    FeedbackComment::factory()->create([
        'feedback_item_id' => $item->id, 'author_role' => AuthorRole::Reporter, 'author_type' => $reporter->getMorphClass(),
        'author_id' => $reporter->id, 'created_at' => $at,
    ]);
    FeedbackComment::factory()->create([
        'feedback_item_id' => $item->id, 'author_role' => AuthorRole::Developer, 'author_type' => $dev->getMorphClass(),
        'author_id' => $dev->id, 'is_internal' => true, 'created_at' => $at->copy()->addMinute(),
    ]);

    [$first, $second] = ReportPresenter::present($item)['comments'];

    expect($first)->not->toHaveKey('author')
        ->and($first['role'])->toBe('reporter')
        ->and($first['internal'])->toBeFalse()
        ->and($second['author'])->toBe('Dina Dev')
        ->and($second['role'])->toBe('developer')
        ->and($second['internal'])->toBeTrue();
});

it('pages the thread by its character budget', function () {
    $item = threadItem(4);

    $one = ReportPresenter::present($item);
    $two = ReportPresenter::present($item, 2);

    expect(array_map(fn ($c) => $c['body'][0], $one['comments']))->toBe(['3', '4'])
        ->and($one['has_older'])->toBeTrue()
        ->and($one['comments_total'])->toBe(4)
        ->and(array_map(fn ($c) => $c['body'][0], $two['comments']))->toBe(['1', '2'])
        ->and($two['has_older'])->toBeFalse()
        ->and($two['thread_page'])->toBe(2);
});

it('keeps a single comment longer than the budget whole', function () {
    $item = threadItem(1, 40000);

    $data = ReportPresenter::present($item);

    expect($data['comments'])->toHaveCount(1)
        ->and(mb_strlen($data['comments'][0]['body']))->toBe(40000)
        ->and($data['has_older'])->toBeFalse();
});

it('returns an empty thread for a report without comments and past the last page', function () {
    $empty = ReportPresenter::present(FeedbackItem::factory()->create());
    $past = ReportPresenter::present(threadItem(2), 5);

    expect($empty['comments'])->toBe([])->and($empty['comments_total'])->toBe(0)->and($empty['has_older'])->toBeFalse()
        ->and($past['comments'])->toBe([])->and($past['has_older'])->toBeFalse()->and($past['comments_total'])->toBe(2);
});

it('lists the Inertia component as user-written', function () {
    expect(ReportPresenter::USER_WRITTEN)->toContain('context.page.inertia.component');
});

it('shows a yes after the links, without a comment id even after an earlier not yet', function () {
    $this->freezeSecond();
    [$item, $reporter] = resolvedReport();
    $item->forceFill(['external_refs' => ['pr_url' => 'https://git.test/pr/1']])->save();
    reporterAnswers($item, ReporterAnswer::NotFixed, $reporter, 'Still broken');
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::Resolved, null);
    reporterAnswers($item, ReporterAnswer::Fixed, $reporter);

    $data = ReportPresenter::present($item->fresh());
    $keys = array_keys($data);

    expect($data['reporter_answer'])->toBe(['answer' => 'fixed', 'at' => now()->toIso8601String()])
        ->and($keys[array_search('links', $keys, true) + 1])->toBe('reporter_answer');
});

it('points at the note of a not yet', function () {
    $this->freezeSecond();
    [$item, $reporter] = resolvedReport();
    reporterAnswers($item, ReporterAnswer::NotFixed, $reporter, 'Still broken');

    $data = ReportPresenter::present($item->fresh());
    $note = $item->comments()->sole();

    expect($data['reporter_answer'])->toBe(['answer' => 'not_fixed', 'at' => now()->toIso8601String(), 'comment_id' => $note->id])
        ->and($data['comments'][0]['id'])->toBe($note->id)
        ->and($data['comments'][0]['body'])->toBe('Still broken');
});

it('has no comment id for a not yet without a note', function () {
    [$item, $reporter] = resolvedReport();
    reporterAnswers($item, ReporterAnswer::NotFixed, $reporter);

    expect(array_keys(ReportPresenter::present($item->fresh())['reporter_answer']))->toBe(['answer', 'at']);
});

it('takes the comment id from the latest not yet only', function (?string $latest) {
    // Both rounds share one second, so only the id orders them.
    $this->freezeSecond();
    [$item, $reporter] = resolvedReport();
    reporterAnswers($item, ReporterAnswer::NotFixed, $reporter, 'First round');
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::Resolved, null);
    reporterAnswers($item, ReporterAnswer::NotFixed, $reporter, $latest);

    $answer = ReportPresenter::present($item->fresh())['reporter_answer'];

    expect($answer['comment_id'] ?? null)->toBe($latest === null ? null : $item->comments()->where('body', $latest)->sole()->id)
        ->and(array_key_exists('comment_id', $answer))->toBe($latest !== null);
})->with(['with a note' => 'Second round', 'without a note' => null]);

it('leaves reporter_answer out without an answer', function () {
    [$item] = resolvedReport();

    expect(ReportPresenter::present($item))->not->toHaveKey('reporter_answer');
});

it('leaves reporter_answer out before the migration has run, in strict mode too', function () {
    [$item, $reporter] = resolvedReport();
    reporterAnswers($item, ReporterAnswer::NotFixed, $reporter, 'Still broken');
    Schema::table('feedback_items', fn ($t) => $t->dropColumn(['reporter_answer', 'reporter_answered_at']));
    Model::preventAccessingMissingAttributes();

    try {
        expect(ReportPresenter::present($item->fresh()))->not->toHaveKey('reporter_answer');
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }
});

it('counts file names, the page address and the browser as user-written', function () {
    expect(ReportPresenter::USER_WRITTEN)
        ->toContain('attachments[].name', 'comments[role=reporter].attachments[].name', 'page_url', 'browser');
});
