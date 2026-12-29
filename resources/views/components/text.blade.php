@props(['text', 'format', 'attachments' => []])
@if ($format === \YousefAman\FeedbackBoard\Enums\TextFormat::Markdown)
    <div {{ $attributes->class('fb-md') }} x-on:click="const link = $event.target.closest('.fb-md__zoom'); if (link && ! ($event.ctrlKey || $event.metaKey || $event.shiftKey)) { $event.preventDefault(); lightbox = { src: link.href, name: link.firstElementChild.alt } }">{{ \YousefAman\FeedbackBoard\Support\Markdown::html($text, $attachments) }}</div>
@else
    <p {{ $attributes->class('fb-prose') }} dir="auto">{{ $text }}</p>
@endif
