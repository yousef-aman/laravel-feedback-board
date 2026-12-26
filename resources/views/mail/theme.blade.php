{{-- The app's mail theme (mail.markdown.theme), found the way Laravel's Markdown renderer finds it, plus right-aligned text in a right-to-left e-mail: Laravel's default theme sets every paragraph to text-align: left. A theme naming this view would include itself, so it falls back to Laravel's default. --}}
@php($fbTheme = (string) config('mail.markdown.theme', 'default'))
@php($fbTheme = view()->exists(\Illuminate\Support\Str::start($fbTheme, 'mail.')) ? \Illuminate\Support\Str::start($fbTheme, 'mail.') : (str_contains($fbTheme, '::') ? $fbTheme : 'mail::themes.'.$fbTheme))
@include($fbTheme === 'feedback-board::mail.theme' ? 'mail::themes.default' : $fbTheme)

[dir="rtl"] h1, [dir="rtl"] h2, [dir="rtl"] h3, [dir="rtl"] p, [dir="rtl"] ul, [dir="rtl"] ol, [dir="rtl"] blockquote {
    text-align: right;
}

.fb-mail-report {
    background-color: #fafafa;
    border: 1px solid #e4e4e7;
    border-collapse: separate;
    border-radius: 8px;
    margin: 0 0 24px;
}

.fb-mail-report td {
    line-height: 1.5;
    vertical-align: top;
}

.fb-mail-facts {
    color: #71717a;
    font-size: 13px;
    padding: 14px 16px 0;
}

.fb-mail-badge {
    font-size: 12px;
    padding: 12px 16px 0;
    white-space: nowrap;
}

.fb-mail-title {
    color: #18181b;
    font-size: 16px;
    font-weight: 600;
    padding: 4px 16px 14px;
    word-break: break-word;
}

.fb-mail-status {
    background-color: #e4e4e7;
    border-radius: 999px;
    color: #3f3f46;
    display: inline-block;
    font-size: 12px;
    font-weight: 600;
    line-height: 1.5;
    padding: 2px 10px;
}

.fb-mail-status-info {
    background-color: #e0f2fe;
    color: #075985;
}

.fb-mail-status-warning {
    background-color: #fef3c7;
    color: #92400e;
}

.fb-mail-status-success {
    background-color: #dcfce7;
    color: #166534;
}

.fb-mail-status-danger {
    background-color: #fee2e2;
    color: #991b1b;
}

.fb-mail-quote {
    margin: 0 0 24px;
}

.fb-mail-quote td {
    border-left: 3px solid #d4d4d8;
    font-size: 16px;
    line-height: 1.5;
    padding: 4px 16px;
    word-break: break-word;
}

[dir="rtl"] .fb-mail-quote td, .fb-mail-quote[dir="rtl"] td {
    border-left: 0;
    border-right: 3px solid #d4d4d8;
}
