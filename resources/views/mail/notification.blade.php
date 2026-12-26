{{--
    Laravel's notification template (notifications::email) inside the app's mail layout. The body and the link help take
    the app's text direction. $feedback says what the e-mail is about: the README lists what is in it. Only a message
    that names no report comes without it.

    A blank line inside a table would end it, as this is Markdown. The line breaks in the tables are those of the
    plain-text part, and the marks around what people wrote give it the direction of its own first letter.
--}}
@php($fbDir = __('feedback-board::feedback-board.dir') === 'rtl' ? 'rtl' : 'ltr')
@php($fbStart = $fbDir === 'rtl' ? 'right' : 'left')
@php($fbEnd = $fbDir === 'rtl' ? 'left' : 'right')
@php($fbGreeting = ! empty($greeting) ? $greeting : ($level === 'error' ? __('Whoops!') : ($feedback['greeting'] ?? __('feedback-board::feedback-board.mail.greeting'))))
<x-mail::message>
<div dir="{!! $fbDir !!}">

@isset($feedback)
{{ $fbGreeting }}

# {{ $feedback['line'] }}

@foreach ($feedback['before'] as $line)
{{ $line }}

@endforeach
<table class="fb-mail-report" dir="{!! $fbDir !!}" width="100%" cellpadding="0" cellspacing="0" role="presentation"><tr>
<td class="fb-mail-facts" align="{!! $fbStart !!}">#{{ $feedback['report']['id'] }} · {{ $feedback['report']['type_label'] }}@if (filled($feedback['report']['reporter'])) · &#8296;{{ $feedback['report']['reporter'] }}&#8297;@endif</td>
<td class="fb-mail-badge" align="{!! $fbEnd !!}"><span class="fb-mail-status fb-mail-status-{{ $feedback['report']['color'] }}">{{ $feedback['report']['status_label'] }}</span></td></tr><tr>
<td class="fb-mail-title" align="{!! $fbStart !!}" colspan="2">&#8296;{{ str($feedback['report']['title'])->squish() }}&#8297;</td></tr>
</table>

@if ($feedback['quote'] !== [])
<table class="fb-mail-quote" dir="{!! $fbDir !!}" width="100%" cellpadding="0" cellspacing="0" role="presentation"><tr>
<td align="{!! $fbStart !!}">
@foreach ($feedback['quote'] as $line)
@if (trim($line) !== '')&#8296;{{ trim($line) }}&#8297;@endif{!! $loop->last ? '' : '<br>' !!}
@endforeach
</td></tr>
</table>

@endif
@foreach ([...$feedback['after'], ...array_slice($introLines, $feedback['lines'])] as $line)
{{ $line }}

@endforeach
@else
# {{ $fbGreeting }}

@foreach ($introLines as $line)
{{ $line }}

@endforeach
@endisset
@isset($actionText)
@php($fbColor = in_array($level, ['success', 'error'], true) ? $level : 'primary')
<x-mail::button :url="$actionUrl" :color="$fbColor" :align="isset($feedback) ? $fbStart : 'center'">
{{ $actionText }}
</x-mail::button>

@endisset
@foreach ($outroLines as $line)
{{ $line }}

@endforeach
@if (! empty($salutation))
{{ $salutation }}
@else
{{ $feedback['salutation'] ?? __('feedback-board::feedback-board.mail.salutation') }}<br>
{{ config('app.name') }}
@endif

</div>
@isset($actionText)
<x-slot:subcopy>
<div dir="{!! $fbDir !!}">

{{ $feedback['link_help'] ?? __('feedback-board::feedback-board.mail.link_help', ['action' => $actionText]) }} <span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>

</div>
</x-slot:subcopy>
@endisset
</x-mail::message>
