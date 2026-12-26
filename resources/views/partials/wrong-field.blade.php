{{-- Leads to the first wrong field, as the shared form does. Printed inside x-on:feedback-refused="…" of a component's root, so no double quotes. --}}
const field = $el.querySelector('fieldset[aria-describedby] input:checked') || $el.querySelector('fieldset[aria-describedby] input, [aria-invalid]');
if (field) {
    field.focus({ preventScroll: true });
    field.closest('.fb-field, .fb-fieldset, form').scrollIntoView({ block: 'nearest' });
}
