/// <reference types="vite/client" />
import { beforeEach, expect, it } from 'vitest'
import partial from '../../../resources/views/partials/wrong-field.blade.php?raw'

const script = partial.slice(partial.indexOf('--}}') + 4)
let shown: string[]

/** What Alpine does with the partial when the server has refused a form; tells where the focus is then. */
function lead(html: string): string | undefined {
    document.body.innerHTML = `<main id="screen">${html}</main>`
    new Function('$el', script)(document.getElementById('screen'))

    return document.activeElement?.id
}

const types = (tie: string, checked: string) => `<fieldset class="fb-fieldset" ${tie}><input type="radio" id="bug"><input type="radio" id="idea" ${checked}></fieldset>`
const title = (wrong: string) => `<div class="fb-field"><input id="title" ${wrong}></div>`

beforeEach(() => {
    shown = []
    // jsdom draws nothing.
    Element.prototype.scrollIntoView = function (this: Element) {
        shown.push(this.className)
    }
})

it('leads to the first field that is marked as wrong, and brings it into view with its label and message', () => {
    expect(lead(`${types('', 'checked')}${title('')}<div class="fb-field"><textarea id="details" aria-invalid="true"></textarea></div>`)).toBe('details')
    expect(shown).toEqual(['fb-field'])
})

it('leads to the chosen type when the group has a message, or else to its first one', () => {
    expect(lead(types('aria-describedby="type-error"', 'checked') + title('aria-invalid="true"'))).toBe('idea')
    expect(lead(types('aria-describedby="type-error"', '') + title('aria-invalid="true"'))).toBe('bug')
    expect(shown).toEqual(['fb-fieldset', 'fb-fieldset'])
})

it('brings a whole composer into view', () => {
    expect(lead('<form class="fb-dev-composer"><textarea id="comment" aria-invalid="true"></textarea></form>')).toBe('comment')
    expect(shown).toEqual(['fb-dev-composer'])
})

it('leaves the focus alone when no field is wrong', () => {
    expect(lead(types('', 'checked') + title('') + '<input type="file" aria-describedby="upload-error">')).toBe('')
    expect(shown).toEqual([])
})
