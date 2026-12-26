<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Livewire\{FeedbackDetail, FeedbackForm, FeedbackItemModal};
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->name === 'Dev');
    Storage::fake('local');
});

dataset('composers', [
    'a reply to the reporter' => [FeedbackDetail::class, 'reply'],
    'an internal note' => [FeedbackDetail::class, 'internalNote'],
    'a reply of the reporter' => [FeedbackItemModal::class, 'reply'],
]);

/** The report form or a composer, opened by someone who may write there. */
function writingIn(string $component): Testable
{
    $person = TestUser::create(['name' => $component === FeedbackDetail::class ? 'Dev' : 'Lena', 'email' => 'l@x.com']);

    return Livewire::actingAs($person)->test($component, $component === FeedbackForm::class ? [] : [
        'item' => FeedbackItem::factory()->for($person, 'reporter')->create(),
    ]);
}

it('ties the messages of the report form to their fields, and leads there', function () {
    $form = writingIn(FeedbackForm::class);
    $uid = 'fb-'.$form->id();
    $title = 'aria-invalid="true" aria-describedby="'.$uid.'-title-error"';

    $form->assertSeeHtml('x-on:feedback-refused="')
        ->assertDontSeeHtml('aria-invalid=')
        ->assertDontSeeHtml('aria-describedby="')
        ->set('type', 'nonsense')
        ->call('submit')
        ->assertDispatched('feedback-refused')
        ->assertSeeHtml('<fieldset class="fb-fieldset" aria-describedby="'.$uid.'-type-error">')
        ->assertSeeHtml('<span id="'.$uid.'-type-error" class="fb-error">')
        ->assertSeeHtml($title)
        ->assertSeeHtml('<span id="'.$uid.'-title-error" class="fb-error">')
        ->set('type', 'bug')
        ->assertNotDispatched('feedback-refused')
        ->call('submit')
        ->assertSeeHtml('<fieldset class="fb-fieldset">')
        ->assertSeeHtml($title)
        ->set('title', 'Cannot export')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertNotDispatched('feedback-refused');
});

it('ties the message about an empty comment to its text, and leads there', function (string $component, string $send) {
    $composer = writingIn($component);
    $body = 'aria-invalid="true" aria-describedby="fb-'.$composer->id().'-body-error"';

    $composer->assertSeeHtml('x-on:feedback-refused="')
        ->assertDontSeeHtml('aria-invalid=')
        ->call($send)
        ->assertDispatched('feedback-refused')
        ->assertSeeHtml($body)
        ->assertSeeHtml('<span id="fb-'.$composer->id().'-body-error" class="fb-error">')
        ->set('body', 'Here is more.')
        ->call($send)
        ->assertHasNoErrors()
        ->assertDontSeeHtml('aria-invalid=')
        ->assertNotDispatched('feedback-refused');
})->with('composers');

it('has the message about a refused file read out, and ties it to the file field without calling that one wrong', function (string $component) {
    $screen = writingIn($component);
    $tie = 'aria-describedby="fb-'.$screen->id().'-upload-error"';

    $screen->assertDontSeeHtml($tie)
        ->set('upload', UploadedFile::fake()->create('virus.exe', 10))
        ->assertSeeHtml($tie)
        ->assertSeeHtml('<div id="fb-'.$screen->id().'-upload-error" class="fb-field" role="alert">')
        ->assertDontSeeHtml('aria-invalid=')
        ->assertNotDispatched('feedback-refused')
        ->set('upload', UploadedFile::fake()->image('shot.png'))
        ->assertDontSeeHtml($tie);
})->with([FeedbackForm::class, FeedbackDetail::class, FeedbackItemModal::class]);

it('gives the button that sends its focus back, which goes while the button is disabled', function (string $component) {
    writingIn($component)->assertSeeHtml('x-init="'.view('feedback-board::partials.focus-back')->render().'" x-bind:disabled="uploading > 0"');
})->with([FeedbackForm::class, FeedbackDetail::class, FeedbackItemModal::class]);
