<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use YousefAman\FeedbackBoard\Actions\ReplyToFeedback;
use YousefAman\FeedbackBoard\Enums\AuthorRole;

#[Name('add_note')]
#[Description("Write an internal note on a report; only the app's developers see it.")]
#[IsDestructive(false)]
final class AddNote extends AgentTool
{
    private static function max(): int
    {
        return (int) config('feedback-board.runner.max_analysis_chars', 10000);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('The report id.'),
            'body' => $schema->string()->min(1)->max(self::max())->required()->description('The note text.'),
        ];
    }

    protected function run(Request $request): Response|ResponseFactory
    {
        $item = $this->findReport($request);
        $body = $request->validate(['body' => ['required', 'string', 'min:1', 'max:'.self::max()]])['body'];

        $note = app(ReplyToFeedback::class)->handle($item, $body, $this->owner($request), AuthorRole::Ai, isInternal: true);

        return Response::text("Note {$note->id} added to report {$item->id}.");
    }
}
