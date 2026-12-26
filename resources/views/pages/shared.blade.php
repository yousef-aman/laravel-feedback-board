{{-- A standalone page without Livewire: assets/screens draws the whole screen inside the element. --}}
@php(abort_if($config === null, 403))
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ __('feedback-board::feedback-board.dir') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="{{ \YousefAman\FeedbackBoard\Support\Ui::colorScheme() }}">
    <title>{{ $title }}</title>
    <link rel="stylesheet" href="{{ \YousefAman\FeedbackBoard\Support\Ui::stylesheetUrl() }}"@if ($fbNonce = \Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ $fbNonce }}"@endif>
</head>
<body class="fb-scope fb-standalone" data-fb-theme="{{ \YousefAman\FeedbackBoard\Support\Ui::theme() }}">
    <{{ $element }} class="fb-scope" standalone>
        <script type="application/json">{!! \YousefAman\FeedbackBoard\Support\Ui::inlineJson($config) !!}</script>
    </{{ $element }}>
    <script type="module" src="{{ \YousefAman\FeedbackBoard\Support\Ui::scriptUrl('screens') }}"@if ($fbNonce) nonce="{{ $fbNonce }}"@endif></script>
</body>
</html>
