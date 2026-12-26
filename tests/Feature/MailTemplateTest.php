<?php

use Illuminate\Support\Facades\{Notification, View};
use Illuminate\Support\{HtmlString, ServiceProvider};
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus};
use YousefAman\FeedbackBoard\FeedbackBoardServiceProvider;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Notifications\{FeedbackClosedNotification, FeedbackRepliedNotification, FeedbackResolvedNotification, NewFeedbackNotification};
use YousefAman\FeedbackBoard\Support\MailLayout;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    config()->set('mail.default', 'array');
    config()->set('mail.mailers.array', ['transport' => 'array']);
    config()->set('feedback-board.notifications.channels', ['mail']);
    config()->set('app.name', 'Shop');
});

/** @return array{subject: string, html: string, text: string} */
function hSentMail(Illuminate\Notifications\Notification $notification, ?object $to = null): array
{
    ($to ?? Notification::route('mail', 'dev@team.test'))->notify($notification);
    $email = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    return ['subject' => $email->getSubject(), 'html' => (string) $email->getHtmlBody(), 'text' => (string) $email->getTextBody()];
}

function hMailPart(string $html, string $class): string
{
    $doc = new DOMDocument;
    $doc->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $found = (new DOMXPath($doc))->query("//*[contains(concat(' ', @class, ' '), ' $class ')]")->item(0);

    return trim((string) preg_replace('/\s+/u', ' ', (string) $found?->textContent));
}

/** @param  array<string, string>  $texts */
function hMailTexts(array $texts, string $locale = 'en'): void
{
    app('translator')->load('feedback-board', 'feedback-board', $locale);
    app('translator')->addLines(array_combine(array_map(fn ($name) => 'feedback-board.mail.'.$name, array_keys($texts)), $texts), $locale, 'feedback-board');
}

/** Runs $send in an app that has these views of its own under resources/views/vendor/feedback-board. */
function hWithOwnViews(array $views, Closure $send): mixed
{
    // A path of its own each time: Laravel may reuse the text it compiled from an earlier template here.
    $path = sys_get_temp_dir().'/'.uniqid('fb-own-mail-'.getmypid().'-');
    @mkdir($path.'/mail', 0777, true);
    foreach ($views as $name => $contents) {
        file_put_contents("$path/mail/$name.blade.php", $contents);
    }
    View::prependNamespace('feedback-board', $path);

    try {
        return $send();
    } finally {
        array_map(unlink(...), glob($path.'/mail/*'));
        rmdir($path.'/mail');
        rmdir($path);
    }
}

it('shows the report in a card: its number, type, status and title', function () {
    $item = FeedbackItem::factory()->create(['title' => "Totals\nare missing", 'status' => FeedbackStatus::Resolved]);

    ['html' => $html, 'text' => $text] = hSentMail(new FeedbackResolvedNotification($item));

    expect(hMailPart($html, 'fb-mail-facts'))->toBe("#{$item->id} · {$item->type->label()}")
        ->and(hMailPart($html, 'fb-mail-status-success'))->toBe('Resolved')
        ->and(hMailPart($html, 'fb-mail-title'))->toBe("\u{2068}Totals are missing\u{2069}")
        ->and($text)->toContain("#{$item->id} · {$item->type->label()}")->toContain('Totals are missing')->not->toContain('<');
});

it('names the reporter to developers only', function () {
    $item = FeedbackItem::factory()->create(['reporter_name' => 'Lena Hart', 'reporter_type' => null, 'reporter_id' => null]);

    expect(hMailPart(hSentMail(new NewFeedbackNotification($item))['html'], 'fb-mail-facts'))->toContain('Lena Hart')
        ->and(hSentMail(new FeedbackResolvedNotification($item))['html'])->not->toContain('Lena Hart');
});

it('quotes what somebody wrote, with its lines, at the side where the language starts', function (string $locale, string $border) {
    app()->setLocale($locale);
    $comment = FeedbackComment::factory()->for(FeedbackItem::factory(), 'item')
        ->create(['author_role' => AuthorRole::Developer, 'body' => "First line\n\nThird line"]);

    ['html' => $html, 'text' => $text] = hSentMail(new FeedbackRepliedNotification($comment));

    expect(hMailPart($html, 'fb-mail-quote'))->toBe("\u{2068}First line\u{2069} \u{2068}Third line\u{2069}")
        ->and($html)->toContain($border)
        ->and($text)->toContain("\u{2068}First line\u{2069}\n\n\u{2068}Third line\u{2069}");
})->with([
    'English' => ['en', 'border-left: 3px solid #d4d4d8'],
    'Arabic' => ['ar', 'border-right: 3px solid #d4d4d8'],
]);

it("puts the report's and the recipient's details in any text of the app's own", function () {
    hMailTexts([
        'greeting' => 'Dear :name,',
        'resolved_subject' => '[:app #:id] :title',
        'resolved_line' => ':type “:title” by :reporter is now :status.',
        'view_report' => 'Open #:id',
        'salutation' => ':app support',
    ]);
    $lena = TestUser::create(['name' => 'Lena', 'email' => 'lena@app.test']);
    $item = FeedbackItem::factory()->create(['title' => 'Save & close', 'status' => FeedbackStatus::Resolved]);
    $item->reporter()->associate($lena)->save();

    ['subject' => $subject, 'html' => $html, 'text' => $text] = hSentMail(new FeedbackResolvedNotification($item), $lena);

    expect($subject)->toBe("[Shop #{$item->id}] Save & close")
        ->and(hMailPart($html, 'button'))->toBe("Open #{$item->id}")
        ->and(strip_tags($html))->toContain('Dear Lena,')
        ->toContain("{$item->type->label()} “Save &amp; close” by {$item->reporterLabel()} is now Resolved.")
        ->toContain('Shop support')
        ->and($text)->toContain('Dear Lena,')->toContain("Open #{$item->id}: http");
});

it('names an e-mail address without a user by the address', function () {
    hMailTexts(['greeting' => 'Hello :name']);

    expect(hSentMail(new NewFeedbackNotification(FeedbackItem::factory()->create()))['text'])->toContain('Hello dev@team.test');
});

it("keeps a title inert in a text of the app's own", function () {
    hMailTexts(['new_line' => 'New: :title']);
    $item = FeedbackItem::factory()->create(['title' => '**Bold** [link](https://evil.example) <b>x</b>']);

    $html = hSentMail(new NewFeedbackNotification($item))['html'];

    expect($html)->not->toContain('href="https://evil.example')->not->toContain('<b>x</b>')->not->toContain('<strong>')
        ->and(html_entity_decode(strip_tags($html)))->toContain('New: **Bold** [link](https://evil.example) <b>x</b>');
});

it("puts the report's details in the bell's title, escaped", function () {
    if (! class_exists(\Filament\Notifications\Notification::class)) {
        test()->markTestSkipped('Filament is not installed.');
    }
    hMailTexts(['closed_subject' => '#:id :title for :name']);
    $lena = TestUser::create(['name' => 'Lena <i>', 'email' => 'lena@app.test']);
    $item = FeedbackItem::factory()->create(['title' => '<b>Bold</b>']);

    $data = (new FeedbackClosedNotification($item, FeedbackStatus::Closed))->toArray($lena);

    expect($data['title'])->toBe("#{$item->id} &lt;b&gt;Bold&lt;/b&gt; for Lena &lt;i&gt;");
});

it("gives a template of the app's own the details of the report", function () {
    $lena = TestUser::create(['name' => 'Lena', 'email' => 'lena@app.test']);
    $item = FeedbackItem::factory()->create(['title' => 'Totals', 'description' => 'They are gone.', 'status' => FeedbackStatus::Declined]);
    $template = <<<'BLADE'
        <x-mail::message>
        {{ $feedback['kind'] }}|{{ $feedback['name'] }}|{{ $feedback['line'] }}|{{ $feedback['report']['id'] }}|{{ $feedback['report']['title'] }}|{{ $feedback['report']['description'] }}|{{ $feedback['report']['type'] }}|{{ $feedback['report']['status'] }}|{{ $feedback['report']['status_label'] }}|{{ $actionUrl }}
        </x-mail::message>
        BLADE;

    $text = hWithOwnViews(['notification' => $template], fn () => hSentMail(new FeedbackClosedNotification($item, FeedbackStatus::Declined), $lena))['text'];

    expect($text)->toContain("declined|Lena|Your report was declined.|{$item->id}|Totals|They are gone.|{$item->type->value}|declined|Declined|http://localhost/feedback-board/feedback?report={$item->id}");
});

it('still fills a template that was published before the card', function () {
    $template = <<<'BLADE'
        <x-mail::message>
        @foreach ($introLines as $line)
        {{ $line }}

        @endforeach
        <x-mail::button :url="$actionUrl">{{ $actionText }}</x-mail::button>
        </x-mail::message>
        BLADE;
    $item = FeedbackItem::factory()->create(['title' => 'Totals']);
    $comment = FeedbackComment::factory()->for($item, 'item')->create(['author_role' => AuthorRole::Developer, 'body' => 'Fixed.']);

    [$new, $reply] = hWithOwnViews(['notification' => $template], fn () => [
        hSentMail(new NewFeedbackNotification($item))['text'],
        hSentMail(new FeedbackRepliedNotification($comment))['text'],
    ]);

    expect($new)->toContain('A new report was submitted.')->toContain('Totals')
        ->and($reply)->toContain("There is a new reply on report #{$item->id}.")->toContain('Fixed.');
});

it('shows a line that an app adds to the e-mail once, before the button', function () {
    $item = FeedbackItem::factory()->create();

    $html = (string) MailLayout::report('new', $item, 'developer', null)->line(new HtmlString('<em>Ours.</em>'))->render();

    expect(substr_count($html, 'Ours.'))->toBe(1)
        ->and(strpos($html, 'Ours.'))->toBeLessThan(strpos($html, 'button-primary'))
        ->and(substr_count($html, 'A new report was submitted.'))->toBe(1);
});

it('styles every class of the e-mails, and no other', function () {
    $classes = function (string $name): array {
        preg_match_all('/fb-mail-[a-z-]*[a-z]/', (string) file_get_contents(__DIR__."/../../resources/views/mail/$name.blade.php"), $found);

        return array_values(array_unique($found[0]));
    };
    // Gray is the look of a badge without a colour.
    $colors = array_map(fn (FeedbackStatus $status) => 'fb-mail-status-'.$status->color(), FeedbackStatus::cases());

    expect(array_diff($classes('notification'), $classes('theme')))->toBe([])
        ->and(array_diff($classes('theme'), $classes('notification'), $colors))->toBe([])
        ->and(array_values(array_unique(array_diff($colors, $classes('theme')))))->toBe(['fb-mail-status-gray']);
});

it('publishes the two views of the e-mails under a tag of their own', function () {
    $paths = ServiceProvider::pathsToPublish(FeedbackBoardServiceProvider::class, 'feedback-board-mail');

    expect($paths)->toHaveCount(1)
        ->and(array_map(basename(...), glob(array_key_first($paths).'/*')))->toBe(['notification.blade.php', 'theme.blade.php'])
        ->and(reset($paths))->toBe(resource_path('views/vendor/feedback-board/mail'));
});
