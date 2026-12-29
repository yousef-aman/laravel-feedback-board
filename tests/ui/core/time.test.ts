import { describe, expect, it } from 'vitest'
import ar from '../../../resources/time/ar.json'
import en from '../../../resources/time/en.json'
import pl from '../../../resources/time/pl.json'
import ru from '../../../resources/time/ru.json'
import type { TimePatterns, TimeTable, TimeUnit } from '../../../ui/core/contract'
import { ago, day, span, today } from '../../../ui/core/time'

const UNITS: readonly TimeUnit[] = ['year', 'month', 'week', 'day', 'hour', 'minute', 'second']
const strings = { numbers: { two_units: ':first :second' } }

function table(patterns: (unit: TimeUnit) => { ago: TimePatterns; span: TimePatterns }): TimeTable {
    const rows = UNITS.map((unit) => [unit, patterns(unit)] as const)

    return {
        ago: Object.fromEntries(rows.map(([unit, row]) => [unit, row.ago])) as TimeTable['ago'],
        span: Object.fromEntries(rows.map(([unit, row]) => [unit, row.span])) as TimeTable['span'],
    }
}

const shipped: Readonly<Record<'ar' | 'en' | 'pl' | 'ru', TimeTable>> = { ar, en, pl, ru }

const english = table((unit) => ({
    ago: { p: [`:n ${unit} ago`, `:n ${unit}s ago`], i: '01' },
    span: { p: [`:n ${unit}`, `:n ${unit}s`], i: '01' },
}))

function at(iso: string): number {
    return Date.parse(iso)
}

describe('ago', () => {
    const now = at('2026-12-24T10:00:00Z')

    it.each([
        ['2026-12-24T09:59:59+00:00', '1 second ago'],
        ['2026-12-24T09:59:15+00:00', '45 seconds ago'],
        ['2026-12-24T09:59:00+00:00', '1 minute ago'],
        ['2026-12-24T09:00:01+00:00', '59 minutes ago'],
        ['2026-12-24T09:00:00+00:00', '1 hour ago'],
        ['2026-12-23T10:00:01+00:00', '23 hours ago'],
        ['2026-12-23T10:00:00+00:00', '1 day ago'],
        ['2026-12-18T10:00:00+00:00', '6 days ago'],
        ['2026-12-17T10:00:00+00:00', '1 week ago'],
        ['2026-11-25T10:00:00+00:00', '4 weeks ago'],
        ['2026-11-24T10:00:00+00:00', '1 month ago'],
        ['2025-12-24T10:00:01+00:00', '11 months ago'],
        ['2025-12-24T10:00:00+00:00', '1 year ago'],
        ['2020-01-01T00:00:00+00:00', '6 years ago'],
    ])('reads %s as %s', (iso, text) => {
        expect(ago(iso, now, english, 'en')).toBe(text)
    })

    it('counts months by the calendar', () => {
        expect(ago('2026-01-29T00:00:00Z', at('2026-03-01T00:00:00Z'), english, 'en')).toBe('1 month ago')
        expect(ago('2026-01-31T00:00:00Z', at('2026-03-01T00:00:00Z'), english, 'en')).toBe('4 weeks ago')
        expect(ago('2024-02-29T00:00:00Z', at('2025-02-28T00:00:00Z'), english, 'en')).toBe('11 months ago')
    })

    it('compares moments, whatever offset they are written in', () => {
        expect(ago('2026-12-24T12:00:00+03:00', now, english, 'en')).toBe('1 hour ago')
    })

    it('never counts under one, and reads the future as one second ago', () => {
        expect(ago('2026-12-24T10:00:00Z', now, english, 'en')).toBe('1 second ago')
        expect(ago('2027-05-01T00:00:00Z', now, english, 'en')).toBe('1 second ago')
    })

    it('picks the pattern for the count, the last one for every later count', () => {
        const slavic = table((unit) => ({ ago: { p: [`${unit} one`, `:n ${unit} few`, `:n ${unit} many`], i: '01112' }, span: { p: [''], i: '0' } }))

        expect(ago('2026-12-24T09:59:00Z', now, slavic, 'xx')).toBe('minute one')
        expect(ago('2026-12-24T09:56:00Z', now, slavic, 'xx')).toBe('4 minute few')
        expect(ago('2026-12-24T09:55:00Z', now, slavic, 'xx')).toBe('5 minute many')
        expect(ago('2026-12-24T09:15:00Z', now, slavic, 'xx')).toBe('45 minute many')
    })

    it.each([
        ['en', '2026-12-24T09:58:00Z', '2 minutes ago'],
        ['ar', '2026-12-23T10:00:00Z', 'منذ يوم'],
        ['ar', '2026-12-22T10:00:00Z', 'منذ يومين'],
        ['ar', '2026-12-24T07:00:00Z', 'منذ 3 ساعات'],
        ['ar', '2026-12-24T09:49:00Z', 'منذ 11 دقيقة'],
        ['ru', '2026-12-24T09:59:00Z', '1 минуту назад'],
        ['ru', '2026-12-24T09:58:00Z', '2 минуты назад'],
        ['ru', '2026-12-24T09:55:00Z', '5 минут назад'],
        ['ru', '2026-12-24T09:39:00Z', '21 минуту назад'],
        ['pl', '2026-12-24T07:00:00Z', '3 godziny temu'],
        ['pl', '2026-12-24T05:00:00Z', '5 godzin temu'],
    ] as const)('uses the shipped words: %s, %s', (language, iso, text) => {
        expect(ago(iso, now, shipped[language], language)).toBe(text)
    })

    it('falls back to the browser without a table, and to English for a tag it cannot read', () => {
        expect(ago('2026-12-24T09:58:00Z', now, null, 'en')).toBe('2 minutes ago')
        expect(ago('2026-12-23T10:00:00Z', now, null, 'en')).toBe('1 day ago')
        expect(ago('2026-12-24T09:58:00Z', now, null, 'sr@latin')).toBe('2 minutes ago')
    })
})

describe('span', () => {
    it.each([
        [0, '1 minute'],
        [59, '1 minute'],
        [119, '1 minute'],
        [120, '2 minutes'],
        [3600, '1 hour'],
        [2 * 86400 + 4 * 3600 + 59 * 60, '2 days 4 hours'],
        [7 * 86400, '1 week'],
        [8 * 86400 + 60, '1 week 1 day'],
        [86400 + 60, '1 day 1 minute'],
        [31 * 86400, '1 month'],
        [365 * 86400 + 3600, '1 year 1 hour'],
    ])('reads %i seconds as %s', (seconds, text) => {
        expect(span(seconds, english, strings, 'en')).toBe(text)
    })

    it('joins two units with the text of the language', () => {
        expect(span(90 * 60, shipped.ar, { numbers: { two_units: ':first و:second' } }, 'ar')).toBe('ساعة و30 دقيقة')
        expect(span(90 * 60, shipped.ru, strings, 'ru')).toBe('1 час 30 минут')
    })

    it('falls back to the browser without a table', () => {
        expect(span(2 * 86400 + 4 * 3600, null, strings, 'en')).toBe('2 days 4 hours')
        expect(span(3600, null, strings, 'sr@latin')).toBe('1 hour')
    })
})

describe('day', () => {
    it.each([
        ['en', 'Jun 20, 2026'],
        ['de', '20. Juni 2026'],
        ['ar-SA', '20 يونيو 2026'],
        ['fa', '20 ژوئن 2026'],
        ['sr@latin', 'Jun 20, 2026'],
    ])('is written with the year, of the same calendar and digits everywhere: %s', (locale, text) => {
        expect(day('2026-06-20', locale)).toBe(text)
    })

    it('shows what it cannot read as it is', () => {
        expect(day('soon', 'en')).toBe('soon')
    })
})

it('knows which day it is for the reader', () => {
    expect(today(new Date(2026, 0, 5, 23, 59).getTime())).toBe('2026-01-05')
    expect(today(new Date(2026, 0, 6).getTime())).toBe('2026-01-06')
})
