<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Models\Concerns\UsesFeedbackConnection;

final class FeedbackAgentKey extends Model
{
    use UsesFeedbackConnection;

    public const PREFIX = 'fbk_';
    public const MAX_PER_OWNER = 10;
    private const RANDOM_LENGTH = 48;

    protected $table = 'feedback_agent_keys';
    protected $guarded = [];
    protected $casts = ['last_used_at' => 'datetime'];

    public function owner(): MorphTo { return $this->morphTo(); }

    /** @return array{key: self, plain: string} */
    public static function issue(Model $owner, string $name, AgentLevel $level = AgentLevel::Notes): array
    {
        $lock = Cache::store(config('feedback-board.destinations.lock_store'))
            ->lock('feedback-board:agent-keys:'.$owner->getMorphClass().':'.$owner->getKey(), 10);

        return $lock->block(5, function () use ($owner, $name, $level) {
            // reorder(): PostgreSQL rejects an ORDER BY column in a bare aggregate.
            if (self::ownedBy($owner)->reorder()->count() >= self::MAX_PER_OWNER) {
                throw new \LengthException('An owner can have at most '.self::MAX_PER_OWNER.' agent keys.');
            }

            $plain = self::PREFIX.Str::random(self::RANDOM_LENGTH);
            $key = self::create([
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
                'name' => $name,
                'key_hash' => hash('sha256', $plain),
                ...($level === AgentLevel::Notes ? [] : ['level' => $level->value]),
            ]);

            return ['key' => $key, 'plain' => $plain];
        });
    }

    public function agentLevel(): AgentLevel
    {
        return AgentLevel::tryFrom((string) ($this->attributes['level'] ?? '')) ?? AgentLevel::Notes;
    }

    public static function findByPlain(#[\SensitiveParameter] string $plain): ?self
    {
        if (strlen($plain) !== strlen(self::PREFIX) + self::RANDOM_LENGTH || ! str_starts_with($plain, self::PREFIX)) {
            return null;
        }

        return self::where('key_hash', hash('sha256', $plain))->first();
    }

    public function touchUsed(): void
    {
        if ($this->last_used_at === null || $this->last_used_at->diffInSeconds(now(), true) >= 60) {
            $this->forceFill(['last_used_at' => now()])->save();
        }
    }

    public static function ownedBy(Model $owner): Builder
    {
        return self::where('owner_type', $owner->getMorphClass())
            ->where('owner_id', $owner->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
