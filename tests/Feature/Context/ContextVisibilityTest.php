<?php

use Illuminate\Support\Facades\{Http, Notification};
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Destinations\Drivers\{GithubIssueDriver, SlackDriver};
use YousefAman\FeedbackBoard\Destinations\Support\WebhookPayload;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus};
use YousefAman\FeedbackBoard\Events\{FeedbackItemCreated, FeedbackReplied, FeedbackStatusChanged};
use YousefAman\FeedbackBoard\Livewire\{FeedbackItemModal, MyReportsBoard};
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Notifications\{DeliveryFailedNotification, FeedbackClosedNotification, FeedbackRepliedNotification, FeedbackResolvedNotification, NewFeedbackNotification, ReporterReopenedNotification, ReporterRepliedNotification};
use YousefAman\FeedbackBoard\Tests\TestUser;
use YousefAman\FeedbackBoard\Triage\Drivers\{AnthropicDriver, GeminiDriver, OpenAiDriver};
use YousefAman\FeedbackBoard\Triage\Support\TriagePrompt;

const FB_CTX_MARKERS = ['CTX-FILE-MARKER.php', 'CTX-ROUTE-MARKER', 'CTX-ERR-MARKER'];

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($u) => $u->name === 'Dev');
    config()->set('mail.default', 'array');
    config()->set('mail.mailers.array', ['transport' => 'array']);
    config()->set('feedback-board.notifications.channels', ['mail']);
    Sleep::fake();
});

function fbMarkedItem(?TestUser $reporter = null): FeedbackItem
{
    $attributes = [
        'title' => 'Checkout total is wrong',
        'description' => 'The total on the checkout page does not add up.',
        'reporter_name' => 'Nora',
        'reporter_email' => 'nora@example.com',
        'meta' => [
            'url' => 'https://app.test/orders/15/edit',
            'user_agent' => 'Mozilla/5.0',
            'locale' => 'en',
            'context' => [
                'v' => 1,
                'page' => [
                    'path' => '/orders/15/edit',
                    'route' => ['name' => 'CTX-ROUTE-MARKER', 'uri' => 'orders/{order}/edit'],
                    'handler' => ['kind' => 'controller', 'class' => 'App\\Http\\Controllers\\OrderController', 'file' => 'app/Http/CTX-FILE-MARKER.php', 'line' => 42],
                ],
                'app' => ['version' => '3f2a9c1', 'environment' => 'production'],
                'errors' => [[
                    'at' => '2026-12-16T10:21:03+00:00',
                    'class' => 'TypeError',
                    'message' => 'CTX-ERR-MARKER total() on null',
                    'file' => 'app/Services/OrderService.php',
                    'line' => 88,
                    'frames' => [['file' => 'app/Services/OrderService.php', 'line' => 88, 'call' => 'App\\Services\\OrderService->total']],
                ]],
            ],
        ],
    ];

    $factory = FeedbackItem::factory();

    return ($reporter ? $factory->for($reporter, 'reporter') : $factory)->create($attributes);
}

function fbMarkedComment(FeedbackItem $item, AuthorRole $role): FeedbackComment
{
    return FeedbackComment::factory()->for($item, 'item')->create(['author_role' => $role, 'body' => 'Looking into the total now.', 'is_internal' => false]);
}

function fbExpectNoMarker(string $surface): void
{
    foreach (FB_CTX_MARKERS as $marker) {
        expect($surface)->not->toContain($marker);
    }
}

it('keeps the context out of the reporter\'s dialog', function () {
    $me = TestUser::create(['name' => 'Me', 'email' => 'me@x.com']);
    $item = fbMarkedItem($me);
    fbMarkedComment($item, AuthorRole::Developer);

    $html = Livewire::actingAs($me)->test(FeedbackItemModal::class, ['item' => $item])
        ->assertSee('Checkout total is wrong')
        ->assertSee('Looking into the total now.')
        ->html();

    expect($html)->toContain('The total on the checkout page does not add up.');
    fbExpectNoMarker($html);
});

it('keeps the context out of My reports', function () {
    $me = TestUser::create(['name' => 'Me', 'email' => 'me@x.com']);
    $item = fbMarkedItem($me);

    $html = Livewire::actingAs($me)->test(MyReportsBoard::class)
        ->assertSee('Checkout total is wrong')
        ->call('open', $item->id)
        ->assertSee('The total on the checkout page does not add up.')
        ->html();

    fbExpectNoMarker($html);
});

it('keeps the context out of every notification', function () {
    $item = fbMarkedItem(TestUser::create(['name' => 'Me', 'email' => 'me@x.com']));

    $notifications = [
        'new report' => new NewFeedbackNotification($item),
        'reply to the reporter' => new FeedbackRepliedNotification(fbMarkedComment($item, AuthorRole::Developer)),
        'reporter reply' => new ReporterRepliedNotification(fbMarkedComment($item, AuthorRole::Reporter)),
        'not fixed' => new ReporterReopenedNotification($item, fbMarkedComment($item, AuthorRole::Reporter)),
        'resolved' => new FeedbackResolvedNotification($item),
        'closed' => new FeedbackClosedNotification($item, FeedbackStatus::Closed),
        'declined' => new FeedbackClosedNotification($item, FeedbackStatus::Declined),
        'delivery failure' => new DeliveryFailedNotification($item, 'slack', 'connection_error'),
    ];
    $mailer = app('mail.manager')->mailer('array')->getSymfonyTransport();
    $notifiable = new Illuminate\Notifications\AnonymousNotifiable;

    foreach ($notifications as $name => $notification) {
        Notification::route('mail', 'dev@team.test')->notify($notification);
        $email = $mailer->messages()->last()->getOriginalMessage();

        $surface = $email->getSubject().(string) $email->getHtmlBody().(string) $email->getTextBody();
        foreach (['toArray', 'toDatabase'] as $method) {
            if (method_exists($notification, $method)) {
                $surface .= json_encode($notification->$method($notifiable));
            }
        }

        expect($surface)->toContain('Checkout total is wrong');
        fbExpectNoMarker($surface);
    }
});

it('keeps the context out of the webhook payload', function () {
    $item = fbMarkedItem();
    $comment = fbMarkedComment($item, AuthorRole::Developer);

    $events = [
        new FeedbackItemCreated($item),
        new FeedbackReplied($comment),
        new FeedbackStatusChanged($item, FeedbackStatus::New, FeedbackStatus::Resolved, null),
    ];

    foreach ($events as $event) {
        $json = json_encode(WebhookPayload::build($item, $event, 'd'));

        expect($json)->toContain('The total on the checkout page does not add up.');
        fbExpectNoMarker($json);
    }
});

it('keeps the context out of the Slack message', function () {
    config()->set('feedback-board.destinations.slack.webhook_url', 'https://hooks.slack.test/services/T/B/X');
    Http::fake(['hooks.slack.test/*' => Http::response('ok', 200)]);
    $item = fbMarkedItem();

    foreach ([new FeedbackItemCreated($item), new FeedbackStatusChanged($item, FeedbackStatus::New, FeedbackStatus::Resolved, null)] as $event) {
        (new SlackDriver)->send($item, $event, 'dlv-ctx');
        $body = json_encode(Http::recorded()->last()[0]->data());

        expect($body)->toContain('Checkout total is wrong');
        fbExpectNoMarker($body);
    }
});

it('keeps the context out of the GitHub issue', function () {
    config()->set('feedback-board.destinations.lock_store', 'array');
    config()->set('feedback-board.destinations.github.token', 'ghp_test');
    config()->set('feedback-board.destinations.github.repo', 'acme/app');
    Http::fake([
        'api.github.com/repos/acme/app/issues' => Http::response(['number' => 7, 'node_id' => 'N_1', 'html_url' => 'https://github.com/acme/app/issues/7'], 201),
        'api.github.com/repos/acme/app/issues/7/comments' => Http::response(['id' => 1], 201),
    ]);
    $item = fbMarkedItem();

    (new GithubIssueDriver)->send($item, new FeedbackItemCreated($item), 'dlv-create');
    $comment = fbMarkedComment($item, AuthorRole::Developer);
    (new GithubIssueDriver)->send($item->refresh(), new FeedbackReplied($comment), 'dlv-reply');

    $bodies = Http::recorded()->map(fn ($pair) => json_encode($pair[0]->data()))->implode("\n");

    expect(Http::recorded())->toHaveCount(2)
        ->and($bodies)->toContain('Checkout total is wrong')->toContain('Looking into the total now.');
    fbExpectNoMarker($bodies);
});

it('keeps the context out of the triage prompt', function () {
    config()->set('feedback-board.ai.anthropic.api_key', 'k');
    config()->set('feedback-board.ai.openai.api_key', 'k');
    config()->set('feedback-board.ai.gemini.api_key', 'k');
    Http::fake(['*' => Http::response([], 500)]);
    $item = fbMarkedItem();

    $prompt = TriagePrompt::system().TriagePrompt::system(false).TriagePrompt::user($item->title, $item->description, 4000);
    expect($prompt)->toContain('Checkout total is wrong')->toContain('does not add up');
    fbExpectNoMarker($prompt);

    foreach ([AnthropicDriver::class, OpenAiDriver::class, GeminiDriver::class] as $driver) {
        try {
            (new $driver)->triage($item->title, $item->description);
        } catch (Throwable) {
            // the faked provider answers 500: only the request it received matters
        }
    }

    $sent = Http::recorded();
    expect($sent)->not->toBeEmpty();
    foreach ($sent as [$request]) {
        $body = $request->url().json_encode($request->data()).json_encode($request->headers());

        expect($body)->toContain('Checkout total is wrong');
        fbExpectNoMarker($body);
    }
});
