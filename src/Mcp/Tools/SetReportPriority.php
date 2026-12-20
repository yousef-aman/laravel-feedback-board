<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Laravel\Mcp\Server\Tools\Annotations\{IsDestructive, IsIdempotent};
use YousefAman\FeedbackBoard\Actions\SetPriority;
use YousefAman\FeedbackBoard\Enums\{AgentLevel, FeedbackPriority};
use YousefAman\FeedbackBoard\Mcp\AgentAccess;

#[Name('set_priority')]
#[Description("Set or clear a report's priority. Nothing is sent to the reporter.")]
#[IsDestructive(false)]
#[IsIdempotent]
final class SetReportPriority extends AgentTool
{
    public function shouldRegister(): bool
    {
        return AgentAccess::level()->atLeast(AgentLevel::Drafts);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('The report id.'),
            'priority' => $schema->string()->enum([...array_column(FeedbackPriority::cases(), 'value'), null])->nullable()->required()->description('One of low, medium, high, urgent, or null to clear the priority. Always pass this argument.'),
        ];
    }

    protected function run(Request $request): Response|ResponseFactory
    {
        $item = $this->findReport($request);

        $value = $request->validate([
            'priority' => ['present', 'nullable', 'string', Rule::in(array_column(FeedbackPriority::cases(), 'value'))],
        ])['priority'];

        app(SetPriority::class)->handle($item, $value === null ? null : FeedbackPriority::from($value), $this->owner($request));

        return Response::text($value === null
            ? "Report {$item->id} priority cleared."
            : "Report {$item->id} priority set to {$value}.");
    }
}
