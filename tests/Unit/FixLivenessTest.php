<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{Http, Process};
use YousefAman\FeedbackBoard\Services\FixLiveness;
use YousefAman\FeedbackBoard\Support\{DeployedCode, ExternalRefs, GithubPullRequest};

const PR = 'https://github.com/acme/app/pull/7';
const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const MERGE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

function liveness(?string $pr = PR, ?string $commit = null, ?string $token = 'tok', ?string $branch = null): array
{
    config()->set('feedback-board.destinations.github.token', $token);
    $item = openReport();
    if ($pr !== null) {
        ExternalRefs::put($item->id, 'pr_url', $pr);
    }
    $reply = prepare($item, 'Fixed.', commit: $commit);

    return app(FixLiveness::class)->check($reply->fresh(), $branch);
}

function fakePr(array $overrides = [], int $status = 200): void
{
    Http::fake(['api.github.com/*' => Http::response(array_replace_recursive([
        'merged' => true, 'merge_commit_sha' => MERGE,
        'base' => ['ref' => 'main', 'repo' => ['default_branch' => 'main']],
    ], $overrides), $status)]);
}

function fakeGit(?int $exit, bool $workTree = true): void
{
    Process::fake(function ($process) use ($exit, $workTree) {
        if (in_array('rev-parse', (array) $process->command, true)) {
            return $workTree ? Process::result('true', exitCode: 0) : Process::result('', exitCode: 128);
        }

        return $exit === null ? throw new RuntimeException('no git') : Process::result(exitCode: $exit);
    });
}

beforeEach(function () {
    onCeiling('drafts');
    Http::preventStrayRequests();
    Process::preventStrayProcesses();
});

it('decides from a merged pull request and the ancestry check', function (?int $git, string $expected) {
    fakePr();
    fakeGit($git);

    expect(liveness()[0])->toBe($expected);
})->with([[0, 'live'], [1, 'not_live'], [null, 'live'], [128, 'not_live']]);

it('treats a merge commit the server lacks as not live, and no work tree as git unable to run', function () {
    fakePr();
    fakeGit(128, workTree: false);
    expect(liveness()[0])->toBe('live');

    fakeGit(128, workTree: false);
    expect(liveness(pr: null, commit: SHA)[0])->toBe('unknown');

    fakeGit(128);
    expect(liveness(pr: null, commit: SHA)[0])->toBe('not_live');
});

it('compares the base with the default branch or --branch', function (string $base, ?string $branch, string $expected) {
    fakePr(['base' => ['ref' => $base]]);
    fakeGit(0);

    expect(liveness(branch: $branch)[0])->toBe($expected);
})->with([['develop', null, 'not_live'], ['develop', 'develop', 'live'], ['main', 'develop', 'not_live']]);

it('is not live while the pull request is open', function () {
    fakePr(['merged' => false]);
    fakeGit(0);

    expect(liveness(commit: SHA)[0])->toBe('not_live');
});

it('falls to the commit check when GitHub fails', function (int $status, ?int $git, string $expected) {
    fakePr(status: $status);
    fakeGit($git);

    expect(liveness(commit: SHA)[0])->toBe($expected);
})->with([[403, 0, 'live'], [404, 0, 'live'], [429, 0, 'live'], [403, 1, 'not_live'], [404, null, 'unknown']]);

it('falls to the commit check when the request times out', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));
    fakeGit(0);

    expect(liveness(commit: SHA)[0])->toBe('live');
});

it('cannot tell when GitHub fails and no commit is stored', function (int $status) {
    fakePr(status: $status);

    expect(liveness()[0])->toBe('unknown');
})->with([403, 404, 429]);

it('cannot tell when the request times out and no commit is stored', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));

    expect(liveness()[0])->toBe('unknown');
});

it('checks the stored commit without a token', function (?int $git, string $expected) {
    fakeGit($git);

    expect(liveness(commit: SHA, token: null)[0])->toBe($expected);
    Http::assertNothingSent();
})->with([[0, 'live'], [1, 'not_live'], [null, 'unknown']]);

it('cannot tell without a usable pull request or commit', function (?string $pr) {
    expect(liveness($pr)[0])->toBe('unknown');
    Http::assertNothingSent();
    Process::assertNothingRan();
})->with(['https://gitlab.com/acme/app/pull/7', null]);

it('never fetches a look-alike address', function (string $url) {
    Http::fake();

    expect(GithubPullRequest::lookup($url, 'tok'))->toBeNull();
    Http::assertNothingSent();
})->with([
    'https://github.com.evil.test/acme/app/pull/7',
    'https://evil.test/github.com/acme/app/pull/7',
    'http://github.com/acme/app/pull/7',
    'https://user@github.com/acme/app/pull/7',
    'https://github.com:444/acme/app/pull/7',
    'https://www.github.com/acme/app/pull/7',
    'https://github.com/acme/app/pull/7/files',
    'https://github.com/acme/app/pull/7?x=1',
    'https://github.com/../app/pull/7',
    'https://github.com/acme/app/issues/7',
]);

it('builds the API address from the parsed parts and never leaks the token', function () {
    fakePr();

    expect(GithubPullRequest::lookup(PR.'/', 'secret-token'))->toMatchArray(['merged' => true, 'base' => 'main']);
    Http::assertSent(fn ($r) => $r->url() === 'https://api.github.com/repos/acme/app/pulls/7' && $r->hasHeader('Authorization', 'Bearer secret-token'));
});

it('never runs git for a malformed sha', function (string $sha) {
    Process::fake();

    expect(DeployedCode::contains($sha))->toBeNull();
    Process::assertNothingRan();
})->with(['--upload-pack=evil', '', 'abc123', str_repeat('A', 40), str_repeat('a', 41), '-'.str_repeat('a', 39)]);

it('runs git as an array command in base_path', function () {
    Process::fake();

    expect(DeployedCode::contains(SHA))->toBeTrue();
    Process::assertRan(fn ($p) => $p->command === ['git', 'merge-base', '--is-ancestor', SHA, 'HEAD'] && $p->path === base_path());
});

it('asks git the work-tree question only after an unknown answer', function () {
    fakeGit(128);
    DeployedCode::contains(SHA);
    Process::assertRanTimes(fn ($p) => $p->command === ['git', 'merge-base', '--is-ancestor', SHA, 'HEAD'], 1);
    Process::assertRan(fn ($p) => $p->command === ['git', 'rev-parse', '--is-inside-work-tree'] && $p->path === base_path() && $p->timeout === 10);
});

it('does not ask the work-tree question after a clear answer', function (int $exit) {
    fakeGit($exit);
    DeployedCode::contains(SHA);
    Process::assertNotRan(fn ($p) => in_array('rev-parse', $p->command, true));
})->with([0, 1]);
