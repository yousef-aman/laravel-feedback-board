// @vitest-environment-options {"url": "http://localhost/"}
import { beforeEach, describe, expect, it } from 'vitest'
import { labelInAddress, reportInAddress, setInAddress, typeInAddress } from '../../../ui/core/page'

function visit(path: string, state: unknown = null): void {
    window.history.replaceState(state, '', path)
}

function address(): string {
    return window.location.pathname + window.location.search + window.location.hash
}

beforeEach(() => visit('/board'))

describe('reportInAddress', () => {
    it('reads a positive whole number', () => {
        visit('/board?type=bug&report=42')
        expect(reportInAddress()).toBe(42)

        visit('/board?report=1')
        expect(reportInAddress()).toBe(1)
    })

    it.each(['', '?report=', '?report=0', '?report=-1', '?report=1.5', '?report=abc', '?report=12abc', '?report=1e3', '?reports=4', '?report=99999999999999999999'])(
        'reads nothing from "%s"',
        (search) => {
            visit(`/board${search}`)

            expect(reportInAddress()).toBeNull()
        },
    )
})

describe('labelInAddress', () => {
    it('reads the number of the label, not that of the report', () => {
        visit('/board?report=42&label=3')
        expect(labelInAddress()).toBe(3)

        visit('/board?report=42&label=x')
        expect(labelInAddress()).toBeNull()
    })
})

describe('typeInAddress', () => {
    it('reads the type as it is written', () => {
        visit('/board?type=bug')
        expect(typeInAddress()).toBe('bug')

        visit('/board?type=')
        expect(typeInAddress()).toBeNull()

        visit('/board')
        expect(typeInAddress()).toBeNull()
    })
})

describe('setInAddress', () => {
    it('adds, changes and removes one parameter', () => {
        setInAddress('report', 7)
        expect(address()).toBe('/board?report=7')

        setInAddress('report', 8)
        expect(address()).toBe('/board?report=8')

        setInAddress('report', null)
        expect(address()).toBe('/board')
    })

    it('keeps the other parameters exactly as they were written, and the hash', () => {
        visit('/board?a=1%2C2&b=x+y&report=3&c&signature=ab%2fc#notes')

        setInAddress('report', 4)
        expect(address()).toBe('/board?a=1%2C2&b=x+y&c&signature=ab%2fc&report=4#notes')

        setInAddress('report', null)
        expect(address()).toBe('/board?a=1%2C2&b=x+y&c&signature=ab%2fc#notes')

        setInAddress('type', 'a b&c')
        expect(address()).toBe('/board?a=1%2C2&b=x+y&c&signature=ab%2fc&type=a%20b%26c#notes')
    })

    it('leaves an address alone that already says it', () => {
        visit('/board?report=4&type=bug')

        setInAddress('report', 4)

        expect(address()).toBe('/board?report=4&type=bug')
    })

    it('keeps the history state another library stored, and adds no history entry', () => {
        const state = { page: { component: 'orders/show' }, scrollRegions: [] }
        visit('/board', state)
        const entries = window.history.length

        setInAddress('report', 7)

        expect(window.history.state).toEqual(state)
        expect(window.history.length).toBe(entries)
    })
})
