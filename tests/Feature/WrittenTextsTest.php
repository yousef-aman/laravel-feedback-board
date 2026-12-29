<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Schema, Storage};
use Illuminate\Support\Js;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Enums\TextFormat;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Livewire\{FeedbackDetail, FeedbackForm, FeedbackItemModal};
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Support\Ui;
use YousefAman\FeedbackBoard\Tests\TestUser;

const WRITTEN = "1. Open **Orders**\n2. Press Save:\n\n   ![one.png](image:one12345)";

beforeEach(function () {
    Storage::fake('local');
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->name === 'Dev');
    $this->lena = TestUser::create(['name' => 'Lena', 'email' => 'lena@example.com']);
    $this->dev = TestUser::create(['name' => 'Dev']);
    $this->item = FeedbackItem::factory()->for($this->lena, 'reporter')->create(['title' => 'Save fails', 'description' => 'It fails.']);
});

/** The names of the fields differ: where the text is, where its format is, and what sends it. */
dataset('fields', [
    'a report' => ['lena', FeedbackForm::class, 'description', 'descriptionFormat', 'submit'],
    'a reply of the reporter' => ['lena', FeedbackItemModal::class, 'body', 'bodyFormat', 'reply'],
    'a reply to the reporter' => ['dev', FeedbackDetail::class, 'body', 'bodyFormat', 'reply'],
    'an internal note' => ['dev', FeedbackDetail::class, 'body', 'bodyFormat', 'internalNote'],
]);

function writtenOn(string $person, string $screen): Testable
{
    $page = Livewire::actingAs(test()->{$person})->test($screen, $screen === FeedbackForm::class ? [] : ['item' => test()->item]);

    return $screen === FeedbackForm::class ? $page->set('title', 'Cannot save') : $page;
}

/** As the browser does it: the key first, without a request of its own. */
function stageImage(Testable $page, ?string $key, string $name = 'one.png'): Testable
{
    return $page->set('fileKey', $key)->set('upload', UploadedFile::fake()->image($name));
}

/** @return array{?string, TextFormat} the text that was stored last, and its format */
function lastWritten(string $screen): array
{
    $stored = $screen === FeedbackForm::class ? FeedbackItem::latest('id')->first() : FeedbackComment::latest('id')->first();

    return $stored instanceof FeedbackItem ? [$stored->description, $stored->descriptionFormat()] : [$stored->body, $stored->bodyFormat()];
}

it('stores a text as it was written, with its images in their places', function (string $person, string $screen, string $text, string $format, string $send) {
    $page = writtenOn($person, $screen)->set($text, WRITTEN)->set($format, 'markdown');
    stageImage($page, 'one12345')->assertSet('fileKeys', ['one12345'])->assertSet('fileKey', null);
    stageImage($page, null, 'beside.png')->assertSet('fileKeys', ['one12345', null]);

    // Only the one beside the text is listed below it.
    expect(array_keys($page->instance()->stagedBeside()))->toBe([1]);

    $page->call($send)->assertHasNoErrors()->assertSet($text, '')->assertSet($format, 'plain')->assertSet('files', [])->assertSet('fileKeys', []);

    expect(lastWritten($screen))->toBe([WRITTEN, TextFormat::Markdown])
        ->and(FeedbackAttachment::orderBy('id')->pluck('inline_key', 'original_name')->all())->toBe(['one.png' => 'one12345', 'beside.png' => null]);
})->with('fields');

it('stores what is typed into the plain field as plain text', function (string $person, string $screen, string $text, string $format, string $send) {
    writtenOn($person, $screen)->set($text, '2 * 3 * 4')->call($send)->assertHasNoErrors();

    expect(lastWritten($screen))->toBe(['2 * 3 * 4', TextFormat::Plain]);
})->with('fields');

it('refuses a format it does not know', function (string $person, string $screen, string $text, string $format, string $send) {
    writtenOn($person, $screen)->set($text, 'A')->set($format, 'html')->call($send)->assertHasErrors($format);
})->with('fields');

it('does not store an image that was taken out of the text again', function (string $person, string $screen, string $text, string $format, string $send) {
    $page = writtenOn($person, $screen)->set($text, WRITTEN)->set($format, 'markdown');
    stageImage($page, 'one12345');
    stageImage($page, 'two12345', 'two.png');

    $page->call($send)->assertHasNoErrors();

    expect(FeedbackAttachment::pluck('original_name')->all())->toBe(['one.png']);
})->with('fields');

it('does not count images that were taken out of the text', function () {
    config()->set('feedback-board.attachments.max_files', 2);
    $page = writtenOn('lena', FeedbackForm::class)->set('description', '![one.png](image:one12345) ![three.png](image:three123)')->set('descriptionFormat', 'markdown');
    stageImage($page, 'one12345');
    stageImage($page, 'two12345', 'two.png');

    stageImage($page, 'three123', 'three.png')->assertHasNoErrors()->assertSet('fileKeys', ['one12345', 'three123']);
    stageImage($page, null, 'four.png')->assertHasErrors('upload')->assertSet('fileKeys', ['one12345', 'three123'])->assertSet('fileKey', null);
});

it('gives no key to a file that no text can draw', function (?string $key, UploadedFile $file, array $keys) {
    writtenOn('lena', FeedbackForm::class)->set('fileKey', $key)->set('upload', $file)->assertHasNoErrors()->assertSet('fileKeys', $keys);
})->with([
    'an image' => ['one12345', fn () => UploadedFile::fake()->image('a.png'), ['one12345']],
    'a document' => ['one12345', fn () => UploadedFile::fake()->create('a.pdf', 1, 'application/pdf'), [null]],
    'an invalid key' => ['../../etc', fn () => UploadedFile::fake()->image('a.png'), [null]],
]);

it('takes a key once', function () {
    $page = writtenOn('lena', FeedbackForm::class);
    stageImage($page, 'one12345');

    stageImage($page, 'one12345', 'two.png')->assertSet('fileKeys', ['one12345', null]);
});

it('removes a file together with its key', function () {
    $page = writtenOn('lena', FeedbackForm::class);
    stageImage($page, null, 'beside.png');
    stageImage($page, 'one12345');

    $page->call('removeFile', 0)->assertCount('files', 1)->assertSet('fileKeys', ['one12345']);
    $page->call('removeFile', 5)->assertCount('files', 1);
});

it('keeps the keys from being set by the browser', function () {
    writtenOn('lena', FeedbackForm::class)->set('fileKeys', ['one12345']);
})->throws(CannotUpdateLockedPropertyException::class);

it('puts the editor over every field, with what it needs', function (string $person, string $screen, string $text, string $format) {
    writtenOn($person, $screen)
        ->assertSeeHtml('wire:model="'.$text.'"')
        ->assertSeeHtml("this.\$wire.{$format} === 'markdown'")
        ->assertSeeHtml('class="fb-rich"')
        ->assertSeeHtml((string) Js::from(Ui::scriptUrl('editor')));
})->with('fields');

it('leaves the plain field alone in an app that has not run the migration', function (string $person, string $screen, string $text, string $format, string $send) {
    Schema::table('feedback_items', fn ($t) => $t->dropColumn(['description_format', 'edited_at']));
    Schema::table('feedback_comments', fn ($t) => $t->dropColumn(['body_format', 'edited_at']));
    Schema::table('feedback_attachments', fn ($t) => $t->dropColumn('inline_key'));

    $page = writtenOn($person, $screen)->assertSeeHtml('wire:model="'.$text.'"')->assertDontSeeHtml('fb-rich')->assertDontSeeHtml('editText(');
    stageImage($page->set($text, 'Again'), 'one12345')->assertSet('fileKeys', [null])->call($send)->assertHasNoErrors();

    expect(lastWritten($screen))->toBe(['Again', TextFormat::Plain])->and(FeedbackAttachment::count())->toBe(1);
})->with('fields');

it('goes on with files from a page that knew no keys', function () {
    $form = stageImage(writtenOn('lena', FeedbackForm::class), null, 'old.png')->instance();
    $form->fileKeys = [];
    expect(array_keys($form->stagedBeside()))->toBe([0]);

    $form->fileKey = 'one12345';
    $form->updatedUpload($form->files[0]);

    expect($form->fileKeys)->toBe([null, 'one12345'])->and(array_keys($form->stagedBeside()))->toBe([0]);
});

it('keeps an unsent note below a formatted reply, as it was typed', function () {
    $this->item->update(['status' => 'resolved', 'resolved_at' => now()->subMinute()]);
    $page = writtenOn('lena', FeedbackItemModal::class)->set('body', 'Still **broken**')->set('bodyFormat', 'markdown')->set('note', "2 * 3 * 4\n# not a heading");
    $this->item->update(['status' => 'in_progress', 'resolved_at' => null]);

    $page->call('notYet')->assertSet('answerResult', 'late')
        ->assertSet('body', "Still **broken**\n\n2 \\* 3 \\* 4\n\\# not a heading")
        ->assertSet('bodyFormat', 'markdown');
});
