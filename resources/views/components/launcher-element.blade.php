{{-- The launcher without Livewire. Its script draws the button inside a shadow root, in .fb-root > .fb-scope; in an Inertia app a visitor without access gets the element empty, because the layout is not rendered again after a sign-in. --}}
@if ($fbElement = \YousefAman\FeedbackBoard\Support\Ui::launcherElement())
<feedback-board-button class="fb-scope" data-form="{{ \YousefAman\FeedbackBoard\Support\Ui::scriptUrl('form') }}"@if ($fbElement['config_url']) data-config="{{ $fbElement['config_url'] }}"@endif>
@if ($fbElement['config'])
    <script type="application/json">{!! \YousefAman\FeedbackBoard\Support\Ui::inlineJson($fbElement['config']) !!}</script>
@endif
</feedback-board-button>
@once
<script type="module" src="{{ \YousefAman\FeedbackBoard\Support\Ui::scriptUrl('button') }}"@if ($fbNonce = \Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ $fbNonce }}"@endif></script>
@endonce
@endif
