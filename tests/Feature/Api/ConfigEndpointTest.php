<?php

use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\Support\ContractScenario;
use YousefAman\FeedbackBoard\Tests\TestUser;

function buttonConfig(array $query = []): TestResponse
{
    return test()->getJson(route('feedback-board.api.v1.config', $query))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
}

function configUser(): TestUser
{
    $user = TestUser::create(['name' => 'Lena']);
    test()->actingAs($user);

    return $user;
}

it('gives the button\'s configuration', function () {
    configUser();

    buttonConfig()->assertExactJson(['data' => FeedbackBoard::reportConfig()])->assertJsonPath('data.access', 'form');
});

it('gives the link alone to a user who only follows earlier reports', function () {
    FeedbackBoard::resolveReportersUsing(fn () => false);
    FeedbackItem::factory()->for(configUser(), 'reporter')->create();

    buttonConfig()->assertJsonPath('data.access', 'reports')->assertJsonMissingPath('data.types');
});

it('is null for a user who has nothing here', function () {
    FeedbackBoard::resolveReportersUsing(fn () => false);
    configUser();

    buttonConfig()->assertExactJson(['data' => null]);
});

it('speaks the language of the page that asks, and leaves the app\'s own alone', function () {
    configUser();

    $config = buttonConfig(['lang' => 'ar'])->assertJsonPath('data.dir', 'rtl')->json('data');
    parse_str((string) parse_url($config['urls']['reports'], PHP_URL_QUERY), $query);

    expect($config['strings']['submit'])->toBe(__('feedback-board::feedback-board.form.submit', locale: 'ar'))
        ->and($query)->toHaveKey('locale', 'ar')
        ->and(app()->getLocale())->toBe('en');
});

it('keeps to the app\'s language when the name of the other makes no sense', function (mixed $lang) {
    configUser();

    buttonConfig(['lang' => $lang])->assertJsonPath('data.dir', 'ltr')->assertJsonPath('data.strings.close', 'Close');
})->with(['empty' => '', 'a path' => '../../ar', 'a list' => [['ar']], 'too long' => str_repeat('a', 36)]);

it('answers for whoever is signed in now', function () {
    $scenario = ContractScenario::seed();
    $reportsAs = function (): array {
        parse_str((string) parse_url(buttonConfig()->json('data.urls.reports'), PHP_URL_QUERY), $query);

        return $query;
    };

    $this->actingAs($scenario->person('lena'), 'client');
    expect($reportsAs())->toBe(ReportPin::query('client', 'en'));
    $lena = $reportsAs();

    $this->actingAs($scenario->person('yara'), 'client');
    expect($reportsAs())->toBe(ReportPin::query('client', 'en'))->not->toBe($lena);
});
