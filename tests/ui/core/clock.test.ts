import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const HOUR = 3_600_000
const local = Date.parse('2026-12-24T10:00:00Z')

let clock: typeof import('../../../ui/core/clock')

function headers(date: number | string, age?: string): (name: string) => string | null {
    const values: Record<string, string | undefined> = { Date: typeof date === 'number' ? new Date(date).toUTCString() : date, Age: age }

    return (name) => values[name] ?? null
}

beforeEach(async () => {
    vi.useFakeTimers({ now: local })
    vi.resetModules()
    clock = await import('../../../ui/core/clock')
})

afterEach(() => {
    vi.useRealTimers()
})

describe('serverNow', () => {
    it('is the local clock before any answer', () => {
        expect(clock.serverNow()).toBe(local)
    })

    it('follows the server and keeps running', () => {
        clock.followServer(headers(local + 5 * HOUR))
        expect(clock.serverNow()).toBe(local + 5 * HOUR)

        vi.advanceTimersByTime(90_000)
        expect(clock.serverNow()).toBe(local + 5 * HOUR + 90_000)

        clock.followServer(headers(local + 6 * HOUR))
        expect(clock.serverNow()).toBe(local + 6 * HOUR)
    })

    it('follows a server behind a local clock that runs ahead', () => {
        clock.followServer(headers(local - 3 * HOUR))

        expect(clock.serverNow()).toBe(local - 3 * HOUR)
    })

    it('ignores an answer from a cache', () => {
        clock.followServer(headers(local - HOUR, '3600'))

        expect(clock.serverNow()).toBe(local)
    })

    it('ignores a date far older than the time the last answers gave', () => {
        clock.followServer(headers(local + HOUR))
        vi.advanceTimersByTime(10 * 60_000)

        clock.followServer(headers(local + HOUR))

        expect(clock.serverNow()).toBe(local + HOUR + 10 * 60_000)
    })

    it('still follows small corrections backwards', () => {
        clock.followServer(headers(local + HOUR))
        clock.followServer(headers(local + HOUR - 5000))

        expect(clock.serverNow()).toBe(local + HOUR - 5000)
    })

    it('follows the server again after the visitor corrects their clock on a page open for hours', () => {
        vi.advanceTimersByTime(2 * HOUR)
        clock.followServer(headers(local + 2 * HOUR))
        vi.setSystemTime(local + 5 * HOUR)

        clock.followServer(headers(local + 2 * HOUR + 2000))

        expect(clock.serverNow()).toBe(local + 2 * HOUR + 2000)
    })

    it('ignores a missing or broken date', () => {
        clock.followServer(headers('yesterday'))
        clock.followServer(() => null)

        expect(clock.serverNow()).toBe(local)
    })
})
