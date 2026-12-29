<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Exceptions, Notification, Storage};
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Enums\TextFormat;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Livewire\{FeedbackDetail, FeedbackItemModal, TextEdit};
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    $this->travelTo('2026-10-31 12:00:00');
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => str_starts_with($user->name, 'Dev'));
    $this->lena = TestUser::create(['name' => 'Lena']);
    $this->dev = TestUser::create(['name' => 'Dev']);
    $this->item = FeedbackItem::factory()->for($this->lena, 'reporter')->create(['title' => 'Save', 'description' => 'It fails.'])->fresh();
});

function ownComment(TestUser $author, string $role = 'reporter', array $attributes = []): FeedbackComment
{
    return FeedbackComment::factory()->for(test()->item, 'item')->for($author, 'author')->create(['author_role' => $role, 'body' => 'Before', ...$attributes]);
}

function editingText(TestUser $person, FeedbackComment|string $text = 'report'): Testable
{
    return Livewire::actingAs($person)->test(TextEdit::class, ['item' => test()->item, 'text' => is_string($text) ? $text : (string) $text->id]);
}

function withNewImage(Testable $form, ?string $key = 'new12345', string $name = 'new.png'): Testable
{
    return $form->set('fileKey', $key)->set('upload', UploadedFile::fake()->image($name));
}

it('changes a report, and tells the screens around it', function () {
    $form = editingText($this->lena)->assertSet('title', 'Save')->assertSet('body', 'It fails.')->assertSet('bodyFormat', 'plain')
        ->set('title', 'Save fails')->set('body', '![new.png](image:new12345)')->set('bodyFormat', 'markdown');

    withNewImage($form)->call('save')->assertHasNoErrors()
        ->assertDispatched('feedback-text-edited', report: $this->item->id, text: 'report', done: true);

    expect($this->item->fresh())->title->toBe('Save fails')->description->toBe('![new.png](image:new12345)')
        ->description_format->toBe(TextFormat::Markdown)->edited_at->toIso8601String()->toBe('2026-10-31T12:00:00+00:00')
        ->and(FeedbackAttachment::sole())->inline_key->toBe('new12345')->feedback_comment_id->toBeNull();
    Notification::assertNothingSent();
});

it('changes a comment of its author', function (string $person, string $role, bool $internal) {
    $comment = ownComment($this->{$person}, $role, ['is_internal' => $internal]);

    withNewImage(editingText($this->{$person}, $comment)->assertDontSeeHtml('wire:model="title"')->set('body', 'After ![new.png](image:new12345)')->set('bodyFormat', 'markdown'))
        ->call('save')->assertHasNoErrors()->assertDispatched('feedback-text-edited', report: $this->item->id, text: (string) $comment->id, done: true);

    expect($comment->fresh())->body->toBe('After ![new.png](image:new12345)')->is_internal->toBe($internal)
        ->and(FeedbackAttachment::sole()->feedback_comment_id)->toBe($comment->id);
    Notification::assertNothingSent();
})->with([
    'a reporter\'s reply' => ['lena', 'reporter', false],
    'a developer\'s reply' => ['dev', 'developer', false],
    'an internal note' => ['dev', 'developer', true],
]);

it('refuses to change what somebody else wrote', function () {
    editingText($this->dev)->assertForbidden();
    editingText($this->lena, ownComment($this->dev, 'developer'))->assertForbidden();
    editingText($this->dev, ownComment($this->lena))->assertForbidden();
    editingText($this->dev, ownComment($this->dev, 'ai'))->assertForbidden();
});

it('refuses a comment of another report', function () {
    $comment = ownComment($this->lena);
    $this->item = FeedbackItem::factory()->for($this->lena, 'reporter')->create();

    editingText($this->lena, $comment)->assertNotFound();
});

it('asks again who somebody is when the text is saved', function () {
    $comment = ownComment($this->dev, 'developer');
    $form = editingText($this->dev, $comment)->set('body', 'After');
    FeedbackBoard::resolveDevelopersUsing(fn () => false);

    $form->call('save')->assertForbidden();
    expect($comment->fresh()->body)->toBe('Before');
});

it('says when the text was changed in another window, and saves over it only then', function () {
    $form = editingText($this->lena)->set('body', 'From here');
    $this->item->forceFill(['description' => 'From there', 'edited_at' => now()])->save();

    $form->call('save')->assertHasErrors('edit')->assertSee(__('feedback-board::feedback-board.edit.changed'))->assertSet('body', 'From here')->assertNotDispatched('feedback-text-edited');
    expect($this->item->fresh()->description)->toBe('From there');

    $form->call('save')->assertHasNoErrors()->assertDispatched('feedback-text-edited');
    expect($this->item->fresh()->description)->toBe('From here');
});

it('says when the report was closed meanwhile', function () {
    $form = editingText($this->lena)->set('body', 'After');
    $this->item->update(['status' => 'closed']);

    $form->call('save')->assertHasErrors('edit')->assertNotDispatched('feedback-text-edited');
    expect($this->item->fresh()->description)->toBe('It fails.');
});

it('asks for a text, unless an image stands beside it', function () {
    $comment = ownComment($this->lena);
    editingText($this->lena, $comment)->set('body', '')->call('save')->assertHasErrors('body')->assertDispatched('feedback-refused');
    editingText($this->lena)->set('title', '')->call('save')->assertHasErrors('title');
    editingText($this->lena)->set('body', '')->call('save')->assertHasNoErrors();

    app(AttachmentStorage::class)->store(UploadedFile::fake()->image('beside.png'), $this->item, $comment);
    editingText($this->lena, $comment)->set('body', '')->call('save')->assertHasNoErrors();
    expect($this->item->fresh()->description)->toBeNull()->and($comment->fresh()->body)->toBe('');
});

it('shows the images the text has, and deletes those that were taken out', function () {
    $comment = ownComment($this->lena, 'reporter', ['body' => '![a.png](image:kept12345) ![b.png](image:gone12345)', 'body_format' => 'markdown']);
    [$kept, $gone] = array_map(fn (string $key) => app(AttachmentStorage::class)->store(UploadedFile::fake()->image('a.png'), $this->item, $comment, $key), ['kept12345', 'gone12345']);

    $form = editingText($this->lena, $comment)->assertSet('bodyFormat', 'markdown');
    expect($form->viewData('images'))->toBe(['kept12345' => $kept->url(), 'gone12345' => $gone->url()]);

    $form->set('body', '![a.png](image:kept12345)')->call('save')->assertHasNoErrors();
    expect(FeedbackAttachment::pluck('id')->all())->toBe([$kept->id]);
});

it('counts the files the text has already', function () {
    config()->set('feedback-board.attachments.max_files', 2);
    foreach (['kept12345', 'gone12345'] as $key) {
        app(AttachmentStorage::class)->store(UploadedFile::fake()->image('a.png'), $this->item, null, $key);
    }
    $form = editingText($this->lena)->set('body', '![a.png](image:kept12345) ![new.png](image:new12345)')->set('bodyFormat', 'markdown');

    withNewImage($form)->assertHasNoErrors();
    withNewImage($form, 'more12345', 'more.png')->assertHasErrors('upload')->assertSet('fileKeys', ['new12345']);
});

it('keeps an image that could not be stored, and stores it with the next attempt', function () {
    Exceptions::fake();
    $form = withNewImage(editingText($this->lena)->set('body', '![new.png](image:new12345)')->set('bodyFormat', 'markdown'));
    $storage = $this->partialMock(AttachmentStorage::class);
    $storage->shouldReceive('add')->once()->andThrow(new RuntimeException('disk full'));

    $form->call('save')->assertSet('imagesFailed', true)->assertSee(__('feedback-board::feedback-board.composer.images_failed'))
        ->assertSet('fileKeys', ['new12345'])->assertDispatched('feedback-text-edited', done: false);
    Exceptions::assertReported(RuntimeException::class);

    app()->forgetInstance(AttachmentStorage::class);
    $form->call('save')->assertHasNoErrors()->assertSet('imagesFailed', false)->assertSet('files', [])->assertDispatched('feedback-text-edited', done: true);
    expect(FeedbackAttachment::sole()->inline_key)->toBe('new12345');
});

it('opens in place of the text, on both screens', function (string $person, string $screen, string $role) {
    $mine = ownComment($this->{$person}, $role);
    $theirs = ownComment($person === 'lena' ? $this->dev : $this->lena, $person === 'lena' ? 'developer' : 'reporter');
    $page = Livewire::actingAs($this->{$person})->test($screen, ['item' => $this->item])->assertSeeHtml('editText(\''.$mine->id.'\')')->assertDontSeeHtml('editText(\''.$theirs->id.'\')');

    $page->call('editText', (string) $mine->id)->assertSeeHtml('wire:submit="save"')->assertDontSeeHtml('wire:click="editText(\''.$mine->id.'\')"')
        ->call('editText', (string) $mine->id)->assertSet('editing', [(string) $mine->id]);
    $page->call('editText', (string) $theirs->id)->call('editText', '999')->assertSet('editing', [(string) $mine->id]);

    // One of another report, and one that keeps its images.
    $page->dispatch('feedback-text-edited', report: 999, text: (string) $mine->id, done: true)->assertSet('editing', [(string) $mine->id]);
    $page->dispatch('feedback-text-edited', report: $this->item->id, text: (string) $mine->id, done: false)->assertSet('editing', [(string) $mine->id]);
    $page->dispatch('feedback-text-edited', report: $this->item->id, text: (string) $mine->id, done: true)->assertSet('editing', [])->assertSet('editClosed', (string) $mine->id);
})->with([
    'the reporter\'s' => ['lena', FeedbackItemModal::class, 'reporter'],
    'the developer\'s' => ['dev', FeedbackDetail::class, 'developer'],
]);

it('offers the report\'s own text to its reporter alone, until it is closed', function () {
    $offer = 'editText(\'report\')';
    Livewire::actingAs($this->lena)->test(FeedbackItemModal::class, ['item' => $this->item])->assertSeeHtml($offer)->call('editText', 'report')->assertSet('editing', ['report'])->assertDontSeeHtml($offer);
    Livewire::actingAs($this->dev)->test(FeedbackDetail::class, ['item' => $this->item])->assertDontSeeHtml($offer)->call('editText', 'report')->assertSet('editing', []);

    $this->item->update(['status' => 'closed']);
    Livewire::actingAs($this->lena)->test(FeedbackItemModal::class, ['item' => $this->item])->assertDontSeeHtml($offer)->call('editText', 'report')->assertSet('editing', []);
});

it('says that a text was edited, and when', function () {
    ownComment($this->lena);
    $page = fn () => Livewire::actingAs($this->dev)->test(FeedbackDetail::class, ['item' => $this->item->fresh()]);
    $page()->assertDontSeeHtml('fb-edited');

    $this->item->comments()->update(['edited_at' => now()->subHour()]);
    $page()->assertSeeHtml('<span class="fb-edited" title="1 hour ago">');
});
