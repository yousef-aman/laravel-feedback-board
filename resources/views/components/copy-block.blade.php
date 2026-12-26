@props(['text', 'code' => false])
<div class="fb-agents__copy" x-data="{ copied: false, copy() { const el = this.$refs.text; const done = () => { this.copied = true; setTimeout(() => this.copied = false, 2000); }; const pick = () => { const r = document.createRange(); r.selectNodeContents(el); const s = window.getSelection(); s.removeAllRanges(); s.addRange(r); }; navigator.clipboard ? navigator.clipboard.writeText(el.textContent.trim()).then(done, pick) : pick(); } }">
    <pre class="fb-agents__code" dir="ltr" x-ref="text">{!! $code ? '<code>'.e($text).'</code>' : e($text) !!}</pre>
    <button type="button" class="fb-btn fb-btn--sm" x-on:click="copy()"><span x-show="!copied">{{ __('feedback-board::feedback-board.agents.copy') }}</span><span x-show="copied" x-cloak>{{ __('feedback-board::feedback-board.agents.copied') }}</span></button>
</div>
