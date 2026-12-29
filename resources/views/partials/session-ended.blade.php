{{--
    Says in place that the session has ended, where Livewire would open its error window or leave the page:
    what was typed stays. Once for the page, a hook looks at the answers to the package's own components (their
    memo has a pin, see ComponentPin) and leaves those of the host's alone. The line appears in the last place
    that can be seen inside the refused component, because a dialog comes after the page that it covers.
    No double quotes in x-init. Optional: $class.
--}}
<template data-fb-session x-data="{ ended: false }" x-if="ended"
          x-on:feedback-session-ended.window="ended = $event.detail.includes($el) || (ended && $event.detail.length > 0)"
          x-init="if (! window.fbSession) window.fbSession = Livewire.hook('request', ({ url, options, payload, respond, succeed, fail }) => {
              if (! payload.includes('feedbackBoard')) return;
              const { components } = JSON.parse(payload);
              const ours = components.map(({ snapshot }) => JSON.parse(snapshot).memo).filter((memo) => memo.feedbackBoard);
              const alone = ours.length === components.length;
              if (ours.length === 0) return;

              const cookie = () => (document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) || [])[1];
              const token = cookie();
              const tell = (places) => window.dispatchEvent(new CustomEvent('feedback-session-ended', { detail: places }));
              const place = ({ id }) => {
                  const places = Array.from(document.querySelectorAll(`[wire\\:id='${id}'] [data-fb-session]`));
                  const seen = places.filter((one) => one.parentElement.getClientRects().length > 0);
                  return seen.pop() || places.find((one) => one.closest('[wire\\:id]').getAttribute('wire:id') === id);
              };

              /* What a person sends again may be refused again, and is then said again; a poll repeats nothing. */
              if (components.some(({ calls }) => calls.some(({ method }) => ! method.startsWith('$')))) tell([]);

              let panels;
              const restore = () => panels && setTimeout(() => { window.filamentErrorNotifications = panels; });

              alone && respond(({ response }) => {
                  /* A Filament panel with debug off would also send a notice of its own, and the request for that notice leads to the login page. */
                  if (response.redirected || response.status === 401 || response.status === 419) {
                      panels = window.filamentErrorNotifications;
                      window.filamentErrorNotifications = null;
                  }

                  /* A redirect leads to a login page, and Livewire would follow it. */
                  const take = ({ ok, status, redirected }) => Object.defineProperties(response, { ok: { value: ok && ! redirected }, status: { value: redirected ? 401 : status } });
                  if (response.redirected) return take(response);

                  /* Signed in again in another tab: the token of this page is old, and the one in the cookie is not.
                     A cookie that did not change means that the token was refused before anything was done. */
                  if (response.status !== 419 || ! token || token !== cookie()) return;
                  const refused = response.text.bind(response);
                  response.text = async () => {
                      try {
                          const headers = { ...options.headers, 'X-XSRF-TOKEN': decodeURIComponent(token) };
                          const again = await fetch(url, { ...options, headers, body: JSON.stringify({ ...JSON.parse(options.body), _token: '' }) });
                          const text = await again.text();
                          take(again);
                          return text;
                      } catch (error) {
                          return refused();
                      }
                  };
              });
              succeed(() => { restore(); tell([]); });
              fail(({ status, preventDefault }) => {
                  restore();
                  /* In Livewire 4, wire:loading puts back the disabled state that wire:submit gave to the send button. */
                  setTimeout(() => ours.forEach(({ id }) => document.querySelectorAll(`[wire\\:id='${id}'] form[wire\\:submit] [type=submit]`).forEach((button) => { button.disabled = false; })));
                  if (status !== 401 && status !== 419) return;
                  /* A list and a checkbox save at once, so what was chosen would look saved when the line is gone. */
                  ours.forEach(({ id }) => {
                      document.querySelectorAll(`[wire\\:id='${id}'] select[wire\\:change] [selected]`).forEach((saved) => { saved.selected = true; });
                      document.querySelectorAll(`[wire\\:id='${id}'] .fb-check input`).forEach((box) => { box.checked = box.defaultChecked; });
                  });
                  const places = ours.map(place);
                  tell(places);
                  alone && places.every(Boolean) && preventDefault();
              });
          })">
    <p class="{{ $class ?? 'fb-error' }}" role="alert" x-init="$el.scrollIntoView({ block: 'center' })">{{ __('feedback-board::feedback-board.form.error_signed_out') }}</p>
</template>
