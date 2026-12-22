<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;
use YousefAman\FeedbackBoard\Mcp\ToolError;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

abstract class AgentTool extends Tool
{
    abstract protected function run(Request $request): Response|ResponseFactory;

    // laravel/mcp returns an exception's message with app.debug on, so every error is caught here.
    final public function handle(Request $request): Response|ResponseFactory
    {
        try {
            // laravel/mcp also hides such a tool from tools/call; this check does not rely on it.
            if (method_exists($this, 'shouldRegister') && ! $this->shouldRegister()) {
                return Response::error('This tool is not available for this key.');
            }

            return $this->run($request);
        } catch (ValidationException $e) {
            return Response::error((string) collect($e->errors())->flatten()->first());
        } catch (ToolError $e) {
            return Response::error($e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return Response::error('The tool failed; the error was reported to the app.');
        }
    }

    protected function findReport(Request $request): FeedbackItem
    {
        $id = (int) $request->validate(['id' => ['required', 'integer', 'min:1']])['id'];

        return FeedbackItem::query()->find($id) ?? throw new ToolError("Report {$id} was not found.");
    }

    protected function owner(Request $request): Model
    {
        return $request->user();
    }
}
