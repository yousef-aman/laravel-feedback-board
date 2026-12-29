/**
 * Runs once nobody writes in the field: now, or after it was left. When a press leaves it, what is pressed has to stay
 * under the pointer until it is let go, or the page never hears of a click. Gives back what stops the waiting.
 */
export function whenLeft(field: HTMLElement, run: () => void): () => void {
    const writing = () => (field.getRootNode() as Document | ShadowRoot).activeElement === field
    const waiting = new AbortController()
    const { signal } = waiting
    if (!writing()) {
        run()

        return () => undefined
    }

    let pressed = false
    const look = () =>
        setTimeout(() => {
            if (signal.aborted || pressed || writing()) return
            waiting.abort()
            run()
        })
    const press = () => {
        pressed = true
    }
    const release = () => {
        pressed = false
        look()
    }
    field.addEventListener('blur', look, { signal })
    window.addEventListener('pointerdown', press, { capture: true, signal })
    window.addEventListener('pointerup', release, { capture: true, signal })
    window.addEventListener('pointercancel', release, { capture: true, signal })

    return () => waiting.abort()
}
