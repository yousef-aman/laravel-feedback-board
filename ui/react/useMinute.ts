import { useSyncExternalStore } from 'react'

const listeners = new Set<() => void>()
let minutes = 0
let timer: ReturnType<typeof setInterval> | undefined

function tick(): void {
    minutes++
    for (const listener of listeners) listener()
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener)
    timer ??= setInterval(tick, 60_000)

    return () => {
        listeners.delete(listener)
        if (listeners.size > 0) return
        clearInterval(timer)
        timer = undefined
    }
}

/** Draws the component again every minute, with one timer for the whole page. */
export function useMinute(): number {
    return useSyncExternalStore(subscribe, () => minutes, () => 0)
}
