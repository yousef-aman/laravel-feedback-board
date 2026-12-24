<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use YousefAman\FeedbackBoard\Actions\{CreateFeedbackItem, ReplyToFeedback, TransitionStatus};
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    Storage::fake('local');
    config()->set('auth.providers.users.model', TestUser::class);
    config()->set('auth.providers.users.driver', 'eloquent');
    $this->client = TestUser::create(['name' => 'Client', 'email' => 'c@x.com']);
    $this->dev = TestUser::create(['name' => 'Dev', 'email' => 'd@x.com']);
});

function reportFrom(TestUser $reporter): FeedbackItem
{
    return app(CreateFeedbackItem::class)->handle([
        'title' => 'Broken', 'description' => 'It broke',
        'meta' => [
            'url' => 'https://app.test/users/client?token=abc', 'user_agent' => 'Firefox', 'locale' => 'en',
            'context' => [
                'v' => 1,
                'page' => ['path' => '/users/client', 'route' => ['uri' => 'users/{user}'], 'handler' => ['class' => 'App\\UserPage']],
                'app' => ['version' => '3f2a9c1'],
                'errors' => [['class' => 'TypeError', 'message' => 'c@x.com is not valid']],
            ],
        ],
    ], $reporter);
}

function commentOn(FeedbackItem $item, TestUser $author, AuthorRole $role): FeedbackComment
{
    return FeedbackComment::factory()->for($item, 'item')->create([
        'author_type' => $author->getMorphClass(), 'author_id' => $author->getKey(), 'author_role' => $role, 'body' => 'Words of '.$author->name,
    ]);
}

function attachTo(FeedbackItem $item, ?FeedbackComment $comment = null): FeedbackAttachment
{
    return app(AttachmentStorage::class)->store(UploadedFile::fake()->image('shot.png'), $item, $comment);
}

it('strips the reporter from their reports and keeps the reports', function () {
    $item = reportFrom($this->client);
    $before = $item->fresh()->updated_at;
    $this->travel(5)->minutes();

    expect(FeedbackBoard::forgetReporter($this->client))->toBe(1);

    $item = $item->fresh();
    expect($item->only(['reporter_type', 'reporter_id', 'reporter_name', 'reporter_email']))
        ->each->toBeNull()
        ->and($item->title)->toBe('Broken')
        ->and($item->description)->toBe('It broke')
        ->and($item->updated_at->equalTo($before))->toBeTrue()
        ->and($item->meta)->toBe([
            'locale' => 'en',
            'context' => [
                'v' => 1,
                'page' => ['route' => ['uri' => 'users/{user}'], 'handler' => ['class' => 'App\\UserPage']],
                'app' => ['version' => '3f2a9c1'],
            ],
        ])
        ->and($item->activities()->whereNotNull('actor_id')->count())->toBe(0);
});

it("deletes the reporter's files and unlinks their replies, and leaves the team's alone", function () {
    $item = reportFrom($this->client);
    $theirs = commentOn($item, $this->client, AuthorRole::Reporter);
    $ours = commentOn($item, $this->dev, AuthorRole::Developer);
    $gone = [attachTo($item), attachTo($item, $theirs)];
    $kept = attachTo($item, $ours);

    FeedbackBoard::forgetReporter($this->client);

    foreach ($gone as $attachment) {
        expect($attachment->fresh())->toBeNull();
        Storage::disk('local')->assertMissing($attachment->path);
    }

    Storage::disk('local')->assertExists($kept->path);
    expect($kept->fresh())->not->toBeNull()
        ->and($theirs->fresh()->only(['author_type', 'author_id']))->each->toBeNull()
        ->and($theirs->fresh()->body)->toBe('Words of Client')
        ->and($theirs->fresh()->author_role)->toBe(AuthorRole::Reporter)
        ->and($ours->fresh()->author_id)->toBe($this->dev->getKey());
});

it("leaves other people's reports alone", function () {
    reportFrom($this->client);
    $other = reportFrom($this->dev);
    $attachment = attachTo($other);

    FeedbackBoard::forgetReporter($this->client);

    expect($other->fresh()->reporter_email)->toBe('d@x.com')
        ->and($other->fresh()->meta['user_agent'])->toBe('Firefox');
    Storage::disk('local')->assertExists($attachment->path);
});

it('strips every report when there are more than one batch', function () {
    FeedbackItem::factory()->count(205)->for($this->client, 'reporter')->create();

    expect(FeedbackBoard::forgetReporter($this->client))->toBe(205)
        ->and(FeedbackItem::query()->whereNotNull('reporter_id')->count())->toBe(0);
});

it('keeps the files when the surrounding transaction rolls back', function () {
    $attachment = attachTo(reportFrom($this->client));

    try {
        DB::transaction(function () {
            FeedbackBoard::forgetReporter($this->client);
            throw new RuntimeException('no');
        });
    } catch (RuntimeException) {
    }

    expect($attachment->fresh())->not->toBeNull();
    Storage::disk('local')->assertExists($attachment->path);
});

it('works from a deleted user, and the team can still work the report', function () {
    $item = reportFrom($this->client);
    $this->client->delete();

    expect(FeedbackBoard::forgetReporter($this->client))->toBe(1);

    app(ReplyToFeedback::class)->handle($item->fresh(), 'Fixed.', $this->dev, AuthorRole::Developer);
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::Resolved, $this->dev);
    expect($item->fresh()->status)->toBe(FeedbackStatus::Resolved);
});

it('asks before the command forgets anyone', function () {
    $item = reportFrom($this->client);
    $question = "Remove user {$this->client->id} from 1 report and delete the files they sent? This cannot be undone.";

    $this->artisan('feedback-board:forget-reporter', ['user' => $this->client->id])
        ->expectsConfirmation($question, 'no')->expectsOutputToContain('Nothing was changed.')->assertExitCode(1);
    expect($item->fresh()->reporter_id)->not->toBeNull();

    $this->artisan('feedback-board:forget-reporter', ['user' => $this->client->id])
        ->expectsConfirmation($question, 'yes')->expectsOutputToContain('Removed user '.$this->client->id.' from 1 report.')->assertExitCode(0);
    expect($item->fresh()->reporter_id)->toBeNull();
});

it('forgets a user whose account is already gone, without asking when forced', function () {
    $item = reportFrom($this->client);
    $this->client->delete();

    $this->artisan('feedback-board:forget-reporter', ['user' => $this->client->id, '--force' => true])->assertExitCode(0);

    expect($item->fresh()->reporter_email)->toBeNull();
});

it('says so when the user has no reports', function () {
    $this->artisan('feedback-board:forget-reporter', ['user' => 999])
        ->expectsOutputToContain('User 999 has no reports.')->assertExitCode(0);
});

it('needs a guard when several are configured, and refuses an unknown one', function () {
    $item = reportFrom($this->client);
    config()->set('auth.guards.client', ['driver' => 'session', 'provider' => 'users']);
    config()->set('feedback-board.auth.guards', ['web', 'client']);

    $this->artisan('feedback-board:forget-reporter', ['user' => $this->client->id, '--force' => true])
        ->expectsOutputToContain('Name the guard the user signs in with: --guard=web or --guard=client.')->assertExitCode(1);
    $this->artisan('feedback-board:forget-reporter', ['user' => $this->client->id, '--guard' => 'nope', '--force' => true])
        ->expectsOutputToContain('The guard "nope" is not one this package recognises.')->assertExitCode(1);
    expect($item->fresh()->reporter_id)->not->toBeNull();

    $this->artisan('feedback-board:forget-reporter', ['user' => $this->client->id, '--guard' => 'client', '--force' => true])->assertExitCode(0);
    expect($item->fresh()->reporter_id)->toBeNull();
});
