import { act, cleanup, fireEvent, render, screen } from '@testing-library/react'
import { StrictMode, useState } from 'react'
import { afterEach, expect, it } from 'vitest'
import { useFocusBack } from '../../../ui/react/useFocusBack'

afterEach(cleanup)

function Sender() {
    const [busy, setBusy] = useState(false)
    const send = useFocusBack(busy)

    return (
        <>
            <button ref={send} type="button" disabled={busy} onClick={() => setBusy(true)}>
                Send
            </button>
            <button type="button" onClick={() => setBusy(false)}>
                Other
            </button>
        </>
    )
}

const button = (name: string) => screen.getByRole('button', { name })

/** Browsers take the focus from a button that gets disabled; jsdom does not. */
function press(): void {
    act(() => button('Send').focus())
    fireEvent.click(button('Send'))
    act(() => button('Send').blur())
}

it('gives the focus back to the button that was disabled while it sent', () => {
    render(<Sender />, { wrapper: StrictMode })

    expect(document.activeElement).toBe(document.body)

    press()

    expect(document.activeElement).toBe(document.body)

    fireEvent.click(button('Other'))

    expect(document.activeElement).toBe(button('Send'))
})

it('leaves the focus where the person went meanwhile', () => {
    render(<Sender />)
    press()
    act(() => button('Other').focus())
    fireEvent.click(button('Other'))

    expect(document.activeElement).toBe(button('Other'))
})
