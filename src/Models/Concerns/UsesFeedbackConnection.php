<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Models\Concerns;

use YousefAman\FeedbackBoard\Support\FeedbackDatabase;

trait UsesFeedbackConnection
{
    public function getConnectionName(): ?string
    {
        return FeedbackDatabase::connectionName() ?? parent::getConnectionName();
    }
}
