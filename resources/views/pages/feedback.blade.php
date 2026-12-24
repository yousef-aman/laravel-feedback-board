{{-- resources/views/pages/feedback.blade.php --}}
@if (\YousefAman\FeedbackBoard\Support\Ui::sharedScreens())
@include('feedback-board::pages.shared', [
    'element' => 'feedback-board-reports',
    'title' => __('feedback-board::feedback-board.board.my_reports'),
    'config' => app(\YousefAman\FeedbackBoard\FeedbackBoard::class)->reportsConfig(),
])
@else
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ __('feedback-board::feedback-board.dir') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="{{ \YousefAman\FeedbackBoard\Support\Ui::colorScheme() }}">
    <title>{{ __('feedback-board::feedback-board.board.my_reports') }}</title>
    @livewireStyles
</head>
<body class="fb-scope fb-standalone" data-fb-theme="{{ \YousefAman\FeedbackBoard\Support\Ui::theme() }}">
    @include('feedback-board::partials.assets')
    @include('feedback-board::partials.standalone-header')
    <main class="fb-standalone__main">
        @livewire('feedback-board::my-reports-board')
    </main>
    @livewireScripts
</body>
</html>
@endif
