<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Notification, Storage};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->name === 'Dana');
    $this->lena = TestUser::create(['name' => 'Lena']);
    $this->dana = TestUser::create(['name' => 'Dana']);
    $this->report = FeedbackItem::factory()->for($this->lena, 'reporter')->create(['title' => 'Save fails', 'status' => 'resolved', 'resolved_at' => now()]);
});

it('refuses a text that is not UTF-8', function (string $person, string $name, string $field, array $body) {
    $url = route('feedback-board.api.v1.'.$name, $name === 'reports.store' ? [] : [$this->report]);

    // Sent as a form: JSON is always UTF-8.
    $this->actingAs($this->$person)->post($url, [...$body, $field => "Caf\xE9"], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors([$field]);

    expect([FeedbackItem::pluck('title')->all(), FeedbackComment::count()])->toBe([['Save fails'], 0]);
})->with([
    'a title' => ['lena', 'reports.store', 'title', ['type' => 'bug']],
    'a description' => ['lena', 'reports.store', 'description', ['type' => 'bug', 'title' => 'Save fails']],
    'a reply' => ['lena', 'reports.replies.store', 'body', []],
    'a note with an answer' => ['lena', 'reports.answer.store', 'note', ['fixed' => '0', 'asked_at' => '2026-01-01T00:00:00+00:00']],
    'a comment' => ['dana', 'board.reports.comments.store', 'body', ['internal' => '0']],
    'a prepared reply' => ['dana', 'board.reports.prepared.edit', 'body', ['fingerprint' => 'seen']],
]);

it('keeps a report whose address, browser or file name is not UTF-8', function () {
    $image = UploadedFile::fake()->image('a.png');
    $file = new UploadedFile($image->getPathname(), "\xE9cran.png", 'image/png', null, true);

    $report = $this->actingAs($this->lena)->post(route('feedback-board.api.v1.reports.store'), [
        'type' => 'bug', 'title' => 'Save fails', 'page' => ['url' => "https://app.test/caf\xE9"],
    ], ['User-Agent' => "Probe \xE9", 'Accept' => 'application/json'])->assertCreated()->json('data');
    $this->post($report['attachments']['url'], ['file' => $file])->assertCreated();

    expect(FeedbackItem::find($report['id'])->meta)->toMatchArray(['url' => 'https://app.test/caf?', 'user_agent' => 'Probe ?'])
        ->and(FeedbackAttachment::sole())->original_name->toBe('?cran.png')->isImage()->toBeTrue();
});

it('answers although a saved text is broken', function () {
    FeedbackComment::factory()->for($this->report, 'item')->create(['author_role' => 'reporter']);
    $this->report->attachments()->create(['disk' => 'local', 'path' => 'a.png', 'original_name' => 'a.png', 'mime' => 'image/png', 'size' => 9]);
    // As an import may have written them.
    DB::table('feedback_items')->update(['title' => "Caf\xE9", 'description' => "Caf\xE9", 'reporter_name' => "Caf\xE9"]);
    DB::table('feedback_comments')->update(['body' => "Caf\xE9"]);
    DB::table('feedback_attachments')->update(['original_name' => "Caf\xE9.png"]);
    $read = fn (string $name, array $parameters = []) => $this->getJson(route('feedback-board.api.v1.'.$name, $parameters))->assertOk()->json('data');

    $this->actingAs($this->lena);
    expect($read('reports.index')[0]['title'])->toBe("Caf\u{FFFD}")
        ->and($read('reports.show', [$this->report]))->description->toBe("Caf\u{FFFD}")->comments->{0}->body->toBe("Caf\u{FFFD}")->attachments->{0}->name->toBe("Caf\u{FFFD}.png");

    $this->actingAs($this->dana);
    expect($read('board.show')['reports'][0]['title'])->toBe("Caf\u{FFFD}")
        ->and($read('board.reports.show', [$this->report])['reporter'])->toBe("Caf\u{FFFD}");
});
