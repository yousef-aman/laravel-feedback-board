/// <reference types="vite/client" />
import { beforeEach, expect, it } from 'vitest'
import partial from '../../../resources/views/partials/focus-back.blade.php?raw'

const script = partial.slice(partial.indexOf('--}}') + 4)
const observed = () => new Promise((resolve) => setTimeout(resolve))
let send: HTMLButtonElement
let other: HTMLInputElement

/** What Livewire does with the button while it sends, and what Chromium does with the focus, which jsdom leaves on it. */
async function sending(meanwhile = () => {}): Promise<void> {
    send.disabled = true
    await observed()
    send.blur()
    send.setAttribute('disabled', 'true')
    await observed()
    meanwhile()
    send.disabled = false
    await observed()
}

beforeEach(() => {
    document.body.innerHTML = '<button id="send">Send</button><input id="other">'
    send = document.querySelector('button')!
    other = document.querySelector('input')!
    new Function('$el', script)(send)
})

it('gives the focus back to the button that was pressed, each time', async () => {
    for (let time = 0; time < 2; time++) {
        send.focus()
        await sending()
        expect(document.activeElement).toBe(send)
    }
})

it('leaves the focus where the person has gone meanwhile', async () => {
    send.focus()
    await sending(() => other.focus())
    expect(document.activeElement).toBe(other)
})

it('takes no focus for a button that did not have it, also after it once had', async () => {
    await sending()
    expect(document.activeElement).toBe(document.body)

    send.focus()
    await sending(() => other.focus())
    other.blur()
    await sending()
    expect(document.activeElement).toBe(document.body)
})
