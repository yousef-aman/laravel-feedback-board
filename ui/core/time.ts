import type { StringTree, TimePatterns, TimeTable, TimeUnit } from './contract'
import { t } from './text'

interface Part {
    unit: TimeUnit
    count: number
}

const DAY = 86_400

function secondsOfDay(date: Date): number {
    return date.getUTCHours() * 3600 + date.getUTCMinutes() * 60 + date.getUTCSeconds()
}

/** The calendar difference in UTC as PHP counts it, largest unit first, without the empty units. */
function difference(from: number, to: number): Part[] {
    const start = new Date(from)
    const end = new Date(to)
    let months = (end.getUTCFullYear() - start.getUTCFullYear()) * 12 + end.getUTCMonth() - start.getUTCMonth()
    let days = end.getUTCDate() - start.getUTCDate()
    let seconds = secondsOfDay(end) - secondsOfDay(start)
    if (seconds < 0) {
        seconds += DAY
        days -= 1
    }
    for (let back = 0; days < 0; back++) {
        days += new Date(Date.UTC(end.getUTCFullYear(), end.getUTCMonth() - back, 0)).getUTCDate()
        months -= 1
    }

    const parts: Part[] = [
        { unit: 'year', count: Math.floor(months / 12) },
        { unit: 'month', count: months % 12 },
        { unit: 'week', count: Math.floor(days / 7) },
        { unit: 'day', count: days % 7 },
        { unit: 'hour', count: Math.floor(seconds / 3600) },
        { unit: 'minute', count: Math.floor(seconds / 60) % 60 },
        { unit: 'second', count: seconds % 60 },
    ]

    return parts.filter(({ count }) => count > 0)
}

function worded(patterns: TimePatterns, count: number): string {
    const index = Number(patterns.i[Math.min(count, patterns.i.length) - 1])

    return (patterns.p[index] ?? '').replace(':n', String(count))
}

/** Intl throws on a tag it cannot read, and a screen must not fail over a language's name. */
function readable(locale: string): string {
    try {
        new Intl.Locale(locale)

        return locale
    } catch {
        return 'en'
    }
}

export function ago(iso: string, now: number, table: TimeTable | null, locale: string): string {
    const time = Date.parse(iso)
    const { unit, count } = (time < now ? difference(time, now)[0] : undefined) ?? { unit: 'second', count: 1 }

    return table === null
        ? new Intl.RelativeTimeFormat(readable(locale), { numeric: 'always' }).format(-count, unit)
        : worded(table.ago[unit], count)
}

/** A day without a time: `2026-06-20` as "Jun 20, 2026". */
export function day(date: string, locale: string): string {
    const time = Date.parse(`${date}T00:00:00Z`)
    if (Number.isNaN(time)) return date

    return new Intl.DateTimeFormat(readable(locale), {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        calendar: 'gregory',
        numberingSystem: 'latn',
        timeZone: 'UTC',
    }).format(time)
}

/** Today where the reader is. */
export function today(now: number): string {
    const date = new Date(now)

    return [String(date.getFullYear()).padStart(4, '0'), date.getMonth() + 1, date.getDate()].map((part) => String(part).padStart(2, '0')).join('-')
}

/** At most two units, rounded down to the minute, never under one. */
export function span(seconds: number, table: TimeTable | null, strings: StringTree, locale: string): string {
    const [first = '', second] = difference(0, Math.max(60, Math.floor(seconds / 60) * 60) * 1000).map(({ unit, count }) =>
        table === null
            ? new Intl.NumberFormat(readable(locale), { style: 'unit', unit, unitDisplay: 'long' }).format(count)
            : worded(table.span[unit], count),
    )

    return second === undefined ? first : t(strings, 'numbers.two_units', { first, second })
}
