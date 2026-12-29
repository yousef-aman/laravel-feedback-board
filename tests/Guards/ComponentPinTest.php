<?php

use Illuminate\Support\Facades\{Auth, Blade};
use Livewire\{Component, Livewire};
use Livewire\Mechanisms\HandleComponents\Checksum;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Filament\Pages\MyFeedbackPage;
use YousefAman\FeedbackBoard\Livewire\{AgentKeys, FeedbackDetail, FeedbackForm, FeedbackItemModal, MyReportsBoard, TextEdit};
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Tests\Filament\FilamentTestUser;
use YousefAman\FeedbackBoard\Tests\Guards\TestClient;
use YousefAman\FeedbackBoard\Tests\TestUser;

/** A host's own class on top of one of the package's. */
class HostReports extends MyReportsBoard {}

/** A component of the host app, which the package leaves alone. */
class HostGreeting extends Component
{
    public string $seen = '';

    public function look(): void
    {
        $this->seen = FeedbackBoard::user()?->name ?? 'nobody';
    }

    public function render(): string
    {
        return '<div>{{ $seen }}</div>';
    }
}

/** @return list<class-string<Component>> read from the folder, so a component added later is covered too */
function fbComponents(): array
{
    return array_map(
        fn (string $file) => 'YousefAman\\FeedbackBoard\\Livewire\\'.basename($file, '.php'),
        glob(dirname(__DIR__, 2).'/src/Livewire/*.php'),
    );
}

/** What a component is opened with for the developer. */
function fbMounted(string $component): array
{
    return match (true) {
        $component === TextEdit::class => ['item' => test()->staffReport, 'text' => 'report'],
        property_exists($component, 'item') => ['item' => test()->report],
        default => [],
    };
}

// A page stays open in one tab while another tab signs in or out. One browser holds one session for each guard.
beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => str_starts_with($user->name, 'Dev'));
    $this->staffAndClients();
    $this->dev = FilamentTestUser::create(['name' => 'Dev one']);
    $this->client = TestClient::create(['name' => 'Client one']);
    $this->report = FeedbackItem::factory()->for($this->client, 'reporter')->create(['title' => 'Client report']);
    $this->staffReport = FeedbackItem::factory()->for($this->dev, 'reporter')->create(['title' => 'Staff report']);
});

it('files a report and a reply as the client who opened them after staff signs in on another guard', function () {
    $this->signIn($this->client, 'client');
    $form = Livewire::test(FeedbackForm::class)->set('title', 'Invoice total is wrong');
    $report = Livewire::test(FeedbackItemModal::class, ['item' => $this->report])->set('body', 'On every invoice');

    $this->signIn($this->dev, 'web');
    $form->call('submit')->assertHasNoErrors()->assertSet('sent', true);
    $report->call('reply')->assertHasNoErrors();

    expect(FeedbackItem::firstWhere('title', 'Invoice total is wrong')->isReportedBy($this->client))->toBeTrue()
        ->and(FeedbackComment::sole()->author_type)->toBe($this->client->getMorphClass());
});

it('comments as the developer who opened the report after a client signs in on another guard', function () {
    $this->signIn($this->dev, 'web');
    $card = Livewire::test(FeedbackDetail::class, ['item' => $this->report])->set('body', 'Fixed on our side');

    $this->signIn($this->client, 'client');
    Auth::shouldUse('client');
    $card->call('reply')->assertHasNoErrors();

    expect(FeedbackComment::sole()->author_type)->toBe($this->dev->getMorphClass());
});

it('keeps My reports the client\'s after staff signs in on another guard', function (string $component) {
    Livewire::component('host-reports', HostReports::class);
    $this->signIn($this->client, 'client');
    $page = Livewire::test($component);

    $this->signIn($this->dev, 'web');

    $page->call('filterBy', 'open')->assertSee('Client report')->assertDontSee('Staff report')
        ->call('open', $this->staffReport->id)->assertSet('report', null)
        ->call('open', $this->report->id)->assertSet('report', $this->report->id);
})->with(['the package\'s component' => MyReportsBoard::class, 'a host\'s class on top of it' => 'host-reports']);

it('refuses every update of a component once the person it was rendered for is gone from their guard', function (string $component, ?string $since) {
    $this->signIn($this->dev, 'web');
    $open = Livewire::test($component, fbMounted($component));
    $open->call('$refresh')->assertOk();

    $this->signIn($this->client, 'client');
    $since === null ? Auth::guard('web')->forgetUser() : $this->signIn(FilamentTestUser::create(['name' => $since]), 'web');

    $open->call('$refresh')->assertUnauthorized();
})->with(fbComponents())->with(['another developer is signed in on it' => 'Dev two', 'nobody is signed in on it' => null]);

it('has a place in every component that says so in the language of the page', function (string $component) {
    config()->set('feedback-board.mcp.enabled', true);
    if ($component === AgentKeys::class && ! AgentAccess::available()) {
        $this->markTestSkipped('Without laravel/mcp the component shows nothing to press.');
    }

    app()->setLocale('ar');
    $this->signIn($this->dev, 'web');

    Livewire::test($component, fbMounted($component))
        ->assertSeeHtml('<template data-fb-session')->assertSee('سجِّل الدخول من جديد في تبويب آخر');
})->with(fbComponents());

it('saves nothing for the person who signed in on the same guard since', function () {
    $this->signIn($this->client, 'client');
    $form = Livewire::test(FeedbackForm::class)->set('title', 'Invoice total is wrong');
    $report = Livewire::test(FeedbackItemModal::class, ['item' => $this->report])->set('body', 'On every invoice');

    $this->signIn(TestClient::create(['name' => 'Client two']), 'client');
    $form->call('submit')->assertUnauthorized();
    $report->call('reply')->assertUnauthorized();

    expect(FeedbackItem::where('title', 'Invoice total is wrong')->exists())->toBeFalse()
        ->and(FeedbackComment::count())->toBe(0);
});

it('tells apart people whose keys are strings that PHP compares as equal', function () {
    $person = fn (string $key) => (new class extends TestUser
    {
        public $incrementing = false;

        protected $keyType = 'string';
    })->forceFill(['id' => $key, 'name' => 'Dev']);

    $this->signIn($person('0e1'), 'web');
    $form = Livewire::test(FeedbackForm::class)->set('title', 'Mine')->assertOk();

    $this->signIn($person('0e2'), 'web');
    $form->call('submit')->assertUnauthorized();
});

it('still answers 403 to the same person whose rights were taken away', function () {
    $this->signIn($this->dev, 'web');
    $form = Livewire::test(FeedbackForm::class)->set('title', 'One more');
    $card = Livewire::test(FeedbackDetail::class, ['item' => $this->report])->set('body', 'Fixed on our side');

    config()->set('feedback-board.authorization.developer_resolver', fn () => false);
    FeedbackBoard::resolveReportersUsing(fn () => false);

    $form->call('submit')->assertForbidden();
    $card->call('reply')->assertForbidden();
});

it('carries the client from a page of the package to what an update mounts in it', function (string $url) {
    $this->signIn($this->client, 'client');
    $page = $this->snapshotsIn($this->get($url)->assertOk()->getContent());

    $this->nextRequest()->signIn($this->dev, 'web');
    $opened = $this->updateComponents([$page['feedback-board::my-reports-board'], 'open', $this->report->id])->assertOk()->json('components.0.effects.html');
    expect($opened)->toContain('Client report')->not->toContain('Staff report');

    $report = $this->snapshotsIn($opened)['feedback-board::feedback-item-modal'];
    $this->nextRequest();
    $this->updateComponents([$report, 'confirmFixed'])->assertOk();

    $this->nextRequest()->signIn(TestClient::create(['name' => 'Client two']), 'client');
    $this->updateComponents([$report, 'confirmFixed'])->assertUnauthorized();
})->with([
    'the package\'s own page' => fn () => route('feedback-board.page'),
    'a Filament panel' => fn () => MyFeedbackPage::getUrl(panel: 'client'),
]);

it('loads a lazy component for the person its page was rendered for', function () {
    $this->signIn($this->client, 'client');
    $html = Blade::render('<livewire:feedback-board::my-reports-board lazy />');
    preg_match('/__lazyLoad\((?:&#039;|\')([^&\']+)/', $html, $load);
    $placeholder = $this->snapshotsIn($html)['feedback-board::my-reports-board'];

    $this->signIn($this->dev, 'web');
    $loaded = $this->updateComponents([$placeholder, '__lazyLoad', $load[1]])->assertOk()->json('components.0.effects.html');

    expect($loaded)->toContain('Client report')->not->toContain('Staff report');
});

it('leaves the host app\'s components alone, in the same request too', function () {
    Livewire::component('host-greeting', HostGreeting::class);
    $this->signIn($this->client, 'client');
    $html = Blade::render('<div><livewire:feedback-board::my-reports-board /><livewire:host-greeting /></div>');
    $snapshots = $this->snapshotsIn($html);

    $this->signIn($this->dev, 'web');
    $answer = $this->updateComponents(
        [$snapshots['feedback-board::my-reports-board'], 'open', $this->report->id],
        [$snapshots['host-greeting'], 'look'],
    )->assertOk();

    expect($answer->json('components.0.effects.html'))->toContain('Client report')
        ->and($answer->json('components.1.effects.html'))->toContain('Dev one')
        ->and(FeedbackBoard::user()?->name)->toBe('Dev one');
});

it('takes a page that was open before the update as it is, once', function () {
    $this->signIn($this->client, 'client');
    $old = Livewire::test(MyReportsBoard::class)->snapshot;
    unset($old['memo']['feedbackBoard'], $old['checksum']);
    $old['checksum'] = Checksum::generate($old);

    $this->signIn($this->dev, 'web');
    $answer = $this->updateComponents([json_encode($old), 'filterBy', 'open'])->assertOk();
    expect($answer->json('components.0.effects.html'))->toContain('Staff report');

    $this->nextRequest()->signIn(FilamentTestUser::create(['name' => 'Dev two']), 'web');
    $this->updateComponents([$answer->json('components.0.snapshot'), 'filterBy', 'all'])->assertUnauthorized();
});

it('refuses a page whose guard is no longer in config/auth.php', function () {
    config()->set('feedback-board.auth.guards', null);
    $this->signIn($this->client, 'client');
    Auth::shouldUse('client');
    $page = Livewire::test(MyReportsBoard::class);

    config()->set('auth.guards', ['web' => config('auth.guards.web')]);
    Auth::forgetGuards();
    $page->call('filterBy', 'open')->assertUnauthorized();
});
