<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Support\Facades\Http;
use Throwable;
use YousefAman\FeedbackBoard\Destinations\Support\TransientRetry;

final class GithubPullRequest
{
    /** @return array{merged: bool, base: string, default_branch: string, merge_commit_sha: ?string}|null */
    public static function lookup(string $prUrl, string $token): ?array
    {
        if (! preg_match('#^https://github\.com/([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)/pull/(\d+)/?$#D', $prUrl, $m)) {
            return null;
        }
        [, $owner, $repo, $number] = $m;
        if (trim($owner, '.') === '' || trim($repo, '.') === '') {
            return null;
        }

        try {
            $response = Http::withToken($token)
                ->timeout(8)->connectTimeout(4)
                ->retry(2, 200, TransientRetry::when(), throw: false)
                ->withHeaders([
                    'Accept' => 'application/vnd.github+json',
                    'X-GitHub-Api-Version' => '2022-11-28',
                ])
                ->get("https://api.github.com/repos/{$owner}/{$repo}/pulls/{$number}");

            if ($response->status() !== 200) {
                return null;
            }

            $data = $response->json();
            $base = $data['base']['ref'] ?? null;
            $default = $data['base']['repo']['default_branch'] ?? null;
            if (! is_array($data) || ! is_string($base) || ! is_string($default)) {
                return null;
            }
            $merge = $data['merge_commit_sha'] ?? null;

            return [
                'merged' => ($data['merged'] ?? false) === true,
                'base' => $base,
                'default_branch' => $default,
                'merge_commit_sha' => is_string($merge) ? $merge : null,
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
