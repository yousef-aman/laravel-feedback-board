<?php

use Illuminate\Support\Facades\Notification;
use YousefAman\FeedbackBoard\Actions\{CreateFeedbackItem, ReplyToFeedback, TransitionStatus};
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus, FeedbackType};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Notifications\{FeedbackRepliedNotification, FeedbackResolvedNotification, NewFeedbackNotification};
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    Notification::fake();
    config()->set('feedback-board.notifications.developers', ['dev@team.com']);
    config()->set('feedback-board.notifications.channels', ['mail']);
});

it('notifies developers on a new item', function () {
    app(CreateFeedbackItem::class)->handle(['title' => 'X', 'type' => FeedbackType::Bug], null);
    Notification::assertSentOnDemand(NewFeedbackNotification::class);
});

it('notifies the reporter when resolved and on developer reply', function () {
    $client = TestUser::create(['name' => 'C', 'email' => 'c@x.com']);
    $item = FeedbackItem::factory()->for($client, 'reporter')->create(['status' => FeedbackStatus::New]);

    app(TransitionStatus::class)->handle($item, FeedbackStatus::Resolved, null);
    Notification::assertSentTo($client, FeedbackResolvedNotification::class);

    app(ReplyToFeedback::class)->handle($item, 'done', null, AuthorRole::Developer);
    Notification::assertSentTo($client, FeedbackRepliedNotification::class);
});

it('does not notify the reporter for internal notes', function () {
    $client = TestUser::create(['name' => 'C', 'email' => 'c@x.com']);
    $item = FeedbackItem::factory()->for($client, 'reporter')->create();
    app(ReplyToFeedback::class)->handle($item, 'secret', null, AuthorRole::Developer, isInternal: true);
    Notification::assertNotSentTo($client, FeedbackRepliedNotification::class);
});

it('drops the database channel for on-demand (email-only) developer recipients', function () {
    config()->set('feedback-board.notifications.channels', ['mail', 'database']);
    $item = FeedbackItem::factory()->create();
    $onDemand = Notification::route('mail', 'dev@team.com'); // AnonymousNotifiable
    expect((new NewFeedbackNotification($item))->via($onDemand))->toBe(['mail']);
});

it('stores a Filament-format database payload when Filament is installed', function () {
    if (! class_exists(\Filament\Notifications\Notification::class)) {
        test()->markTestSkipped('Filament not installed');
    }
    $item = FeedbackItem::factory()->create(['title' => 'X']);
    $data = (new NewFeedbackNotification($item))->toArray(new \Illuminate\Notifications\AnonymousNotifiable());
    expect($data)->toHaveKey('format', 'filament')->and($data)->toHaveKey('feedback_item_id', $item->id);
});

it('mails a fallback line for an image-only reply', function () {
    $client = TestUser::create(['name' => 'C', 'email' => 'c@x.com']);
    $item = FeedbackItem::factory()->for($client, 'reporter')->create();

    $comment = app(ReplyToFeedback::class)->handle($item, '', null, AuthorRole::Developer);
    $mail = (new FeedbackRepliedNotification($comment))->toMail($client);

    expect($mail->introLines)->toBe(['There is a new reply on report #'.$item->id.'.', 'A reply with images was added.']);
});

it('tells the reporter which report got the reply', function () {
    $client = TestUser::create(['name' => 'C', 'email' => 'c@x.com']);
    $item = FeedbackItem::factory()->for($client, 'reporter')->create(['title' => 'Checkout button broken']);

    $comment = app(ReplyToFeedback::class)->handle($item, 'Fixed now', null, AuthorRole::Developer);
    $mail = (new FeedbackRepliedNotification($comment))->toMail($client);

    expect($mail->subject)->toBe('New reply on your feedback: Checkout button broken')
        ->and($mail->introLines)->toBe(['There is a new reply on report #'.$item->id.'.', "\u{2068}Fixed now\u{2069}"]);
});

it('tells the reporter which report got the reply, in Arabic', function () {
    app()->setLocale('ar');
    $client = TestUser::create(['name' => 'C', 'email' => 'c@x.com']);
    $item = FeedbackItem::factory()->for($client, 'reporter')->create(['title' => 'زر الحفظ لا يعمل']);

    $comment = app(ReplyToFeedback::class)->handle($item, 'تم الإصلاح', null, AuthorRole::Developer);
    $mail = (new FeedbackRepliedNotification($comment))->toMail($client);

    expect($mail->subject)->toBe('رد جديد على ملاحظتك: زر الحفظ لا يعمل')
        ->and($mail->introLines[0])->toBe('وصل رد جديد على البلاغ رقم '.$item->id.'.');
});

it('ends the resolved e-mail by asking the reporter to tell us when the problem is still there', function (string $locale, string $resolved, string $ask) {
    app()->setLocale($locale);
    $client = TestUser::create(['name' => 'C', 'email' => 'c@x.com']);
    $item = FeedbackItem::factory()->for($client, 'reporter')->create();
    $reply = FeedbackComment::factory()->for($item, 'item')->create(['body' => 'Fixed now']);

    expect((new FeedbackResolvedNotification($item, $reply))->toMail($client)->introLines)->toBe([$resolved, "\u{2068}Fixed now\u{2069}", $ask])
        ->and((new FeedbackResolvedNotification($item))->toMail($client)->introLines)->toBe([$resolved, $ask]);
})->with([
    'English' => ['en', 'Your report was resolved.', 'If the problem is still there, open the report and tell us.'],
    'Arabic' => ['ar', 'تم حل ملاحظتك.', 'إذا كانت المشكلة ما زالت موجودة، فافتح البلاغ وأخبرنا.'],
]);

it('does not send the reporter to a report the resolved e-mail cannot link to', function () {
    FeedbackBoard::linkReportsUsing(fn () => null);
    $client = TestUser::create(['name' => 'C', 'email' => 'c@x.com']);
    $item = FeedbackItem::factory()->for($client, 'reporter')->create();
    $reply = FeedbackComment::factory()->for($item, 'item')->create(['body' => 'Fixed now']);

    $mail = (new FeedbackResolvedNotification($item, $reply))->toMail($client);

    expect($mail->actionUrl)->toBeNull()
        ->and($mail->introLines)->toBe(['Your report was resolved.', "\u{2068}Fixed now\u{2069}"]);
});

it('keeps the question out of the resolved bell entry', function () {
    $client = TestUser::create(['name' => 'C', 'email' => 'c@x.com']);
    $item = FeedbackItem::factory()->for($client, 'reporter')->create(['title' => 'Checkout button broken']);
    $reply = FeedbackComment::factory()->for($item, 'item')->create(['body' => 'Fixed now']);

    $data = (new FeedbackResolvedNotification($item, $reply))->toArray($client);

    expect($data)->toMatchArray(['feedback_item_id' => $item->id, 'kind' => 'resolved', 'feedback_comment_id' => $reply->id, 'reply' => 'Fixed now'])
        ->and(json_encode($data))->not->toContain('still there');
});
