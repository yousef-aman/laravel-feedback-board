<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Actions\{CreateFeedbackItem, ReplyToFeedback};
use YousefAman\FeedbackBoard\Destinations\Support\WebhookPayload;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, TextFormat};
use YousefAman\FeedbackBoard\Events\FeedbackReplied;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Livewire\{FeedbackDetail, FeedbackItemModal};
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackItem};
use YousefAman\FeedbackBoard\Notifications\FeedbackRepliedNotification;
use YousefAman\FeedbackBoard\Runner\Support\RunnerTaskPayload;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\InlineImages;
use YousefAman\FeedbackBoard\Tests\TestUser;

const STEPS = "1. Open **Orders**\n2. Press Save:\n\n   ![save.png](image:save12345)";

beforeEach(function () {
    Storage::fake('local');
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->name === 'Dev');
    $this->lena = TestUser::create(['name' => 'Lena', 'email' => 'lena@example.com']);
    $this->dev = TestUser::create(['name' => 'Dev']);
    $this->item = app(CreateFeedbackItem::class)->handle(['title' => 'Save fails', 'description' => STEPS, 'format' => TextFormat::Markdown], $this->lena);
    $this->image = app(AttachmentStorage::class)->store(UploadedFile::fake()->image('save.png'), $this->item, key: 'save12345');
    $this->reply = app(ReplyToFeedback::class)->handle($this->item, 'It is **fixed**. See ![x.png](image:none12345)', $this->dev, AuthorRole::Developer, format: TextFormat::Markdown);
});

it('writes no formatting signs in an e-mail', function () {
    $mail = (new FeedbackRepliedNotification($this->reply))->toMail($this->lena)->render()->toHtml();

    expect($mail)->toContain('It is fixed. See x.png')->not->toContain('**fixed**')->not->toContain('image:');
});

it('says in the payloads for other programs how a text was written', function () {
    $payload = WebhookPayload::build($this->item, new FeedbackReplied($this->reply), 'd');

    expect($payload['item'])->toMatchArray(['description' => STEPS, 'description_format' => 'markdown'])
        ->and($payload['change'])->toMatchArray(['body_format' => 'markdown'])
        ->and(RunnerTaskPayload::build($this->item, 't', null)['item']['description_format'])->toBe('markdown');
});

it('names an image where nobody outside the app can load it', function () {
    expect(InlineImages::named('A ![b \] c.png](image:abcd12345) ![d](https://example.com/d.png)'))->toBe('A b \] c.png ![d](https://example.com/d.png)');
});

it('draws a formatted report with its image in place, once', function (string $screen, string $person, int $thumbs) {
    $this->actingAs($this->{$person});

    $html = Livewire::test($screen, ['item' => $this->item])->assertOk()->html();

    expect($html)->toContain('<li dir="auto">')->toContain('Open <strong>Orders</strong>')
        ->toContain('<img class="fb-md__image" loading="lazy" src="'.$this->image->url().'"')
        ->toContain('It is <strong>fixed</strong>. See x.png')
        ->and(substr_count($html, 'data-fb-src="'.$this->image->url().'"'))->toBe($thumbs);
})->with([
    'the reporter\'s' => [FeedbackItemModal::class, 'lena', 0],
    // The cover and the list of files.
    'the developer\'s' => [FeedbackDetail::class, 'dev', 2],
]);

it('keeps a key for images only', function () {
    $storage = app(AttachmentStorage::class);

    $storage->store(UploadedFile::fake()->create('a.log', 1, 'text/plain'), $this->item, key: 'log123456');

    expect(FeedbackAttachment::latest('id')->first()->inline_key)->toBeNull();
});

it('leaves a text from before the editor as it was written', function () {
    $item = FeedbackItem::factory()->for($this->lena, 'reporter')->create(['description' => 'Use *all* <b>5</b>']);
    $this->actingAs($this->lena);

    Livewire::test(FeedbackItemModal::class, ['item' => $item])->assertSeeHtml('<p class="fb-prose" dir="auto">Use *all* &lt;b&gt;5&lt;/b&gt;</p>');
});
