<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Livewire\Mechanisms\HandleComponents\ComponentContext;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\FeedbackBoard;
use function Livewire\{after, before, on};

/**
 * Every Livewire component of the package acts for the person it was rendered for, as a page with a
 * ReportPin does: their guard and a digest of who they are travel in the component's snapshot.
 */
final class ComponentPin
{
    private const MEMO = 'feedbackBoard';

    public static function register(): void
    {
        // Between the first two, Livewire runs the persistent middleware of the component's page: it
        // reads the pin, and may be what signs the person in.
        before('snapshot-verified', self::apply(...));
        after('snapshot-verified', self::verify(...));
        on('dehydrate', self::remember(...));
        on('destroy', self::release(...));
    }

    private static function apply(array $snapshot): void
    {
        $pin = $snapshot['memo'][self::MEMO] ?? null;

        if ($pin !== null) {
            request()->attributes->add([ReportPin::ATTRIBUTE => $pin['guard'], ReportPin::USER_ATTRIBUTE => $pin['user']]);
        }
    }

    private static function verify(array $snapshot): void
    {
        if (! isset($snapshot['memo'][self::MEMO])) {
            return;
        }

        $person = app(FeedbackBoard::class)->resolveUser();

        abort_if($person === null || ! ReportPin::allows(request(), $person['guard'], $person['user']), 401);
    }

    private static function remember(object $component, ComponentContext $context): void
    {
        if (self::covers($component) && ($pin = ReportPin::of(request())) !== null) {
            $context->addMemo(self::MEMO, $pin);
        }
    }

    private static function release(object $component, ComponentContext $context): void
    {
        // What an update mounts is destroyed before the component it is in, which still needs the pin.
        if (! $context->isMounting()) {
            request()->attributes->remove(ReportPin::ATTRIBUTE);
            request()->attributes->remove(ReportPin::USER_ATTRIBUTE);
        }
    }

    /** The package's components, and a host's own classes on top of them. */
    private static function covers(object $component): bool
    {
        foreach ([$component::class, ...class_parents($component)] as $class) {
            if (str_starts_with($class, 'YousefAman\\FeedbackBoard\\Livewire\\')) {
                return true;
            }
        }

        return false;
    }
}
