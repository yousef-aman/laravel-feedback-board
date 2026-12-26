{{-- For a button that is disabled while it sends: browsers take the focus from it then. It gets it back, unless the person has gone on. Printed inside x-init="…", so no double quotes. --}}
let held = false;
new MutationObserver(() => {
    if ($el.disabled) {
        held = held || document.activeElement === $el;
        return;
    }
    if (held && document.activeElement === document.body) $el.focus({ preventScroll: true });
    held = false;
}).observe($el, { attributeFilter: ['disabled'] });
