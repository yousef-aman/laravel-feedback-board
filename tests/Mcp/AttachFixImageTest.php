<?php

use YousefAman\FeedbackBoard\Enums\{AgentLevel, PreparedReplyState};
use YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer;
use YousefAman\FeedbackBoard\Mcp\Tools\AttachFixImage;
use YousefAman\FeedbackBoard\Services\PendingFixImage;

function attachImage($dev, array $args)
{
    return FeedbackBoardServer::actingAs($dev)->tool(AttachFixImage::class, $args);
}

it('gives a one-time upload command and returns the reply to draft', function () {
    $key = $this->keyFor($dev = $this->developer(), 'drafts');
    $reply = approve(prepare($item = openReport(), 'Fixed.', key: $key));

    attachImage($dev, ['id' => $item->id])->assertOk()
        ->assertSee('curl -sS -F image=@')->assertSee(route('feedback-board.mcp.fix-image', $reply));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($reply->fresh()->approved_at)->toBeNull()
        ->and($reply->fresh()->upload_token_hash)->not->toBeNull()
        ->and($reply->fresh()->upload_expires_at->isFuture())->toBeTrue();
});

it('stores only the hash of a 40 character token that lasts ten minutes', function () {
    $reply = prepare(openReport(), 'Fixed.');

    $token = PendingFixImage::issueToken($reply);

    expect($token)->toHaveLength(40)
        ->and($reply->fresh()->upload_token_hash)->toBe(hash('sha256', $token))
        ->and($reply->fresh()->upload_expires_at->diffInSeconds(now(), true))->toBeGreaterThan(590)->toBeLessThanOrEqual(600);
});

it('says to call finish_report first when no reply is active', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();

    attachImage($dev, ['id' => $item->id])->assertHasErrors(["Report {$item->id} has no prepared reply. Call finish_report first with live: false."]);
});

it('refuses when the app accepts no image types', function () {
    $key = $this->keyFor($dev = $this->developer());
    prepare($item = openReport(), 'Fixed.', key: $key);
    config()->set('feedback-board.attachments.allowed_mimes', ['pdf', 'txt']);

    attachImage($dev, ['id' => $item->id])->assertHasErrors(['This app does not accept images.']);
});

it('is not offered to a notes key or under an off ceiling', function (string $level, string $ceiling) {
    $this->keyFor($dev = $this->developer(), $level, $ceiling);
    FeedbackBoardServer::actingAs($dev)->tools()->assertNotRegistered(AttachFixImage::class);
})->with([['notes', 'drafts'], ['drafts', 'off']]);

it('is offered to a drafts key', function () {
    $this->keyFor($dev = $this->developer(), 'drafts');
    FeedbackBoardServer::actingAs($dev)->tools()->assertRegistered(AttachFixImage::class);
});

it('gives an https upload address when APP_URL is https and the request came over http', function () {
    config()->set('app.url', 'https://shop.test');
    $key = $this->keyFor($dev = $this->developer(), 'drafts');
    $reply = prepare($item = openReport(), 'Fixed.', key: $key);
    url()->forceScheme('http');
    url()->forceRootUrl('http://shop.test');

    attachImage($dev, ['id' => $item->id])->assertOk()
        ->assertSee('https://shop.test/'.config('feedback-board.route_prefix', 'feedback-board').'/mcp/fix-image/'.$reply->id.'?token=');
});
