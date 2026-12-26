<?php

namespace YousefAman\FeedbackBoard\Tests\Fixtures;

/** Inertia\Inertia as an app without the adapter's middleware sees it, until a test shares props. */
class InertiaStandIn
{
    public static array $shared = [];

    public static function getShared(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? self::$shared : data_get(self::$shared, $key, $default);
    }
}
