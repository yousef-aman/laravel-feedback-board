type Name = 'report' | 'type'

function read(name: Name): string | null {
    return new URLSearchParams(window.location.search).get(name)
}

export function reportInAddress(): number | null {
    const value = read('report') ?? ''
    const id = Number(value)

    return /^\d+$/.test(value) && id > 0 && Number.isSafeInteger(id) ? id : null
}

export function typeInAddress(): string | null {
    return read('type') || null
}

/** Changes one parameter in place; null removes it. */
export function setInAddress(name: Name, value: string | number | null): void {
    if (read(name) === (value === null ? null : String(value))) return

    // The others stay as they are written: a signed address breaks when it is encoded again.
    const parts = window.location.search.slice(1).split('&').filter((part) => part !== '' && part.split('=')[0] !== name)
    if (value !== null) parts.push(`${name}=${encodeURIComponent(value)}`)
    const url = new URL(window.location.href)
    url.search = parts.join('&')
    // Inertia and Livewire keep their own data in the state.
    window.history.replaceState(window.history.state, '', url)
}
