<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Services;

use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Support\{DeployedCode, GithubPullRequest};

class FixLiveness
{
    /** @return array{0: string, 1: string} */
    public function check(FeedbackPreparedReply $reply, ?string $branch): array
    {
        $token = config('feedback-board.destinations.github.token');
        $prUrl = $reply->item?->external_refs['pr_url'] ?? null;

        if (is_string($token) && $token !== '' && is_string($prUrl) && $prUrl !== '') {
            $pr = GithubPullRequest::lookup($prUrl, $token);

            if ($pr !== null) {
                return $this->fromPullRequest($pr, $branch);
            }
        }

        return $this->fromCommit($reply->commit_sha);
    }

    /** @return array{0: string, 1: string} */
    private function fromPullRequest(array $pr, ?string $branch): array
    {
        if (! $pr['merged']) {
            return ['not_live', 'the pull request is not merged yet'];
        }

        $deploy = ($branch !== null && $branch !== '') ? $branch : $pr['default_branch'];
        if ($pr['base'] !== $deploy) {
            return ['not_live', "the pull request was merged into {$pr['base']}, not {$deploy}"];
        }

        $merged = $pr['merge_commit_sha'] === null ? null : DeployedCode::contains($pr['merge_commit_sha']);

        return match ($merged) {
            false => ['not_live', 'the merged pull request is not in the deployed code yet'],
            true => ['live', 'the pull request is merged and in the deployed code'],
            null => ['live', 'the pull request is merged into '.$deploy],
        };
    }

    /** @return array{0: string, 1: string} */
    private function fromCommit(?string $sha): array
    {
        if ($sha === null || $sha === '') {
            return ['unknown', 'no pull request or commit to check'];
        }

        return match (DeployedCode::contains($sha)) {
            true => ['live', 'the commit is in the deployed code'],
            false => ['not_live', 'the commit is not in the deployed code yet'],
            null => ['unknown', 'git cannot tell whether the commit is deployed'],
        };
    }
}
