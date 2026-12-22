@php
    $t = fn (string $key, array $values = []) => __('feedback-board::feedback-board.numbers.'.$key, $values);
    // Isolated (FSI … PDI): Carbon writes some right-to-left languages' durations in Latin letters.
    $time = $numbers['median'] === null ? '—' : "\u{2068}".\YousefAman\FeedbackBoard\Support\Time::span($numbers['median'])."\u{2069}";
    $entries = [
        [$t('median', ['time' => $time]), $t('median_hint')],
        $numbers['by_agent'] === null
            ? [$t('resolved', ['count' => $numbers['resolved']]), $t('resolved_hint')]
            : [$t('resolved_agent', ['count' => $numbers['resolved'], 'agents' => $numbers['by_agent']]), $t('resolved_agent_hint')],
        [$t('confirmed', ['count' => $numbers['confirmed']]), $t('confirmed_hint')],
        [$t('not_yet', ['count' => $numbers['not_yet']]), $t('not_yet_hint')],
    ];
@endphp
<section class="fb-numbers" aria-labelledby="fb-numbers-title">
    <h3 id="fb-numbers-title" class="fb-section-title">{{ $t('period') }}</h3>
    <ul class="fb-numbers__list">
        @foreach ($entries as [$text, $hint])
            <li title="{{ $hint }}">{{ $text }} <span class="fb-sr-only">{{ $hint }}</span></li>
        @endforeach
    </ul>
</section>
