import { act, cleanup, render, renderHook } from '@testing-library/react'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { ReportApiError } from '../../../ui/core/client'
import { useLoad } from '../../../ui/react/useLoad'
import { showPage } from '../core/fakes'

interface Doc {
    title: string
    seen?: boolean
}

/** A request the test answers when it likes. */
class Request {
    static all: Request[] = []
    readonly name: string
    readonly answer: Promise<Doc>
    resolve: (doc: Doc) => void = () => undefined
    reject: (error: unknown) => void = () => undefined

    constructor(name: string) {
        this.name = name
        this.answer = new Promise((resolve, reject) => {
            this.resolve = resolve
            this.reject = reject
        })
        Request.all.push(this)
    }
}

const send = (name: string) => () => new Request(name).answer
const names = () => Request.all.map((request) => request.name)
const settle = (index: number, outcome: Doc | Error) =>
    act(async () => {
        const request = Request.all[index]
        if (request === undefined) throw new Error(`No request ${index}: ${names().join()}`)
        if (outcome instanceof Error) request.reject(outcome)
        else request.resolve(outcome)
        await Promise.resolve()
    })

async function open(key: string | null, strict = false) {
    const hook = renderHook(({ key }) => useLoad(key, send(`load ${key}`)), { initialProps: { key }, ...(strict ? { wrapper: StrictMode } : {}) })
    await act(async () => undefined)

    return { ...hook, now: () => hook.result.current, go: (next: string | null) => act(async () => hook.rerender({ key: next })) }
}

afterEach(() => {
    cleanup()
    Request.all = []
})

describe('loading', () => {
    it('asks once for each opening, in Strict Mode too', async () => {
        const { now, go } = await open('a', true)
        expect(names()).toEqual(['load a'])
        expect(now()).toMatchObject({ data: null, error: null, loading: true })

        await settle(0, { title: 'A' })
        expect(now()).toMatchObject({ data: { title: 'A' }, error: null, loading: false })

        await go('a')
        expect(names()).toEqual(['load a'])
        await go(null)
        expect(now()).toMatchObject({ data: null, error: null, loading: false })
        await go('a')
        expect(names()).toEqual(['load a', 'load a'])
        expect(now()).toMatchObject({ data: null, loading: true })
    })

    it('asks for nothing without a key, and still runs a change', async () => {
        const { now } = await open(null)
        expect(names()).toEqual([])
        expect(now()).toMatchObject({ data: null, error: null, loading: false })

        const written = now().change(send('write'))
        await settle(0, { title: 'Server' })
        expect(await written).toEqual({ title: 'Server' })
        expect(now()).toMatchObject({ data: null, loading: false })
    })

    it('is loading from the first render of a key, and never shows the last one', async () => {
        const seen: string[] = []
        function Probe({ id }: { id: string }) {
            const { data, loading } = useLoad(id, send(`load ${id}`))
            seen.push(`${id} ${data === null ? '-' : (data as Doc).title} ${loading}`)

            return null
        }
        const { rerender } = render(<Probe id="a" />)
        await act(async () => undefined)
        await settle(0, { title: 'A' })
        rerender(<Probe id="b" />)
        await act(async () => undefined)

        expect(seen[0]).toBe('a - true')
        expect(seen.filter((line) => line.startsWith('b')).every((line) => line === 'b - true')).toBe(true)
    })

    it('drops an answer that comes after the key changed', async () => {
        const { now, go } = await open('a')
        await go('b')
        await settle(1, { title: 'B' })
        await settle(0, { title: 'A' })
        expect(now().data).toEqual({ title: 'B' })

        await go('c')
        await go('b')
        await settle(2, new Error('late'))
        expect(now()).toMatchObject({ data: null, error: null, loading: true })
    })

    it('says why it failed, and loads again', async () => {
        const { now } = await open('a')
        const lost = new ReportApiError('Lost', 0)
        await settle(0, lost)
        expect(now()).toMatchObject({ data: null, error: lost, loading: false })

        act(() => now().reload())
        expect(now()).toMatchObject({ error: null, loading: true })
        await act(async () => undefined)
        await settle(1, { title: 'A' })
        expect(now()).toMatchObject({ data: { title: 'A' }, loading: false })
    })

    it('keeps the old data while it loads again and when that fails', async () => {
        const { now } = await open('a')
        await settle(0, { title: 'Old' })
        await act(async () => now().reload())
        expect(now()).toMatchObject({ data: { title: 'Old' }, loading: true })
        await settle(1, new Error('lost'))
        expect(now()).toMatchObject({ data: { title: 'Old' }, loading: false })
        expect(now().error).toBeInstanceOf(Error)
    })

    it('drops the old data when it is not for whoever is signed in by now', async () => {
        const { now } = await open('a')
        await settle(0, { title: 'Theirs' })
        await act(async () => now().reload())
        const refused = new ReportApiError('Unauthenticated.', 401)
        await settle(1, refused)
        expect(now()).toMatchObject({ data: null, error: refused, loading: false })
    })

    it('loads with the function of the last render', async () => {
        const { result, rerender } = renderHook(({ filter }) => useLoad('list', send(filter)), { initialProps: { filter: 'first' } })
        await act(async () => undefined)
        rerender({ filter: 'second' })
        await act(async () => result.current.reload())
        await settle(0, { title: '1' })
        expect(names()).toEqual(['first', 'second'])
    })

    it('leaves quietly', async () => {
        const errors = vi.spyOn(console, 'error').mockImplementation(() => undefined)
        const { unmount } = await open('a')
        unmount()
        await settle(0, new Error('lost'))
        expect(errors).not.toHaveBeenCalled()
        errors.mockRestore()
    })
})

describe('a page that the browser brings back', () => {
    it('loads again, and keeps the old data until the answer', async () => {
        const { now } = await open('a')
        await settle(0, { title: 'Old' })

        await act(async () => showPage(true))
        expect(names()).toEqual(['load a', 'load a'])
        expect(now()).toMatchObject({ data: { title: 'Old' }, loading: true })
        await settle(1, { title: 'New' })
        expect(now()).toMatchObject({ data: { title: 'New' }, loading: false })
    })

    it('asks for nothing when the page is a new one, without a key, or after it has left', async () => {
        const { go, unmount } = await open('a')
        await settle(0, { title: 'A' })

        await act(async () => showPage(false))
        await go(null)
        await act(async () => showPage(true))
        await go('b')
        await settle(1, { title: 'B' })
        unmount()
        await act(async () => showPage(true))
        expect(names()).toEqual(['load a', 'load b'])
    })
})

describe('set', () => {
    it('puts a document in place or changes the one there is', async () => {
        const { now } = await open('a')
        act(() => now().set((doc) => ({ ...doc, seen: true })))
        expect(now().data).toBeNull()

        await settle(0, { title: 'A' })
        act(() => now().set((doc) => ({ ...doc, seen: true })))
        expect(now().data).toEqual({ title: 'A', seen: true })
        act(() => now().set({ title: 'New' }))
        expect(now().data).toEqual({ title: 'New' })
    })
})

describe('change', () => {
    const rename = (title: string) => (doc: Doc) => ({ ...doc, title })

    async function loaded() {
        const opened = await open('a')
        await settle(0, { title: 'Old' })

        return opened
    }

    it('shows the guess at once and the answer after it', async () => {
        const { now } = await loaded()
        let answered: Doc | null = null
        await act(async () => {
            void now()
                .change(send('write'), rename('Guess'))
                .then((doc) => (answered = doc))
        })
        expect(now()).toMatchObject({ data: { title: 'Guess' }, loading: false })
        expect(names()).toEqual(['load a', 'write'])

        await settle(1, { title: 'Server' })
        expect(now().data).toEqual({ title: 'Server' })
        expect(answered).toEqual({ title: 'Server' })
    })

    it('goes back when it is refused, or to the document the refusal brings', async () => {
        const { now } = await loaded()
        const failures: unknown[] = []
        const write = () => act(async () => void now().change(send('write'), rename('Guess')).catch((error: unknown) => failures.push(error)))

        await write()
        await settle(1, new ReportApiError('Lost', 0))
        expect(now()).toMatchObject({ data: { title: 'Old' }, error: null })

        await write()
        expect(now().data?.title).toBe('Guess')
        await settle(2, new ReportApiError('Reopened', 409, {}, 'reopened', { title: 'Now' }))
        expect(now()).toMatchObject({ data: { title: 'Now' }, error: null })
        expect(failures).toHaveLength(2)
    })

    it('sends one after another, so the last document wins, and keeps both guesses until then', async () => {
        const { now } = await loaded()
        await act(async () => {
            void now().change(send('first'), (doc) => ({ ...doc, title: `${doc.title} 1` }))
            void now().change(send('second'), (doc) => ({ ...doc, title: `${doc.title} 2` }))
            now().reload()
        })
        expect(names()).toEqual(['load a', 'first'])
        expect(now().data?.title).toBe('Old 1 2')

        await settle(1, { title: 'One' })
        expect(names()).toEqual(['load a', 'first', 'second'])
        expect(now().data?.title).toBe('One 2')
        await settle(2, { title: 'Two' })
        expect(now().data?.title).toBe('Two')
        await settle(3, { title: 'Three' })
        expect(now()).toMatchObject({ data: { title: 'Three' }, loading: false })
    })

    it('goes on after a refused one', async () => {
        const { now } = await loaded()
        await act(async () => {
            now()
                .change(send('first'))
                .catch(() => undefined)
            void now().change(send('second'))
        })
        await settle(1, new Error('lost'))
        await settle(2, { title: 'Two' })
        expect(now().data?.title).toBe('Two')
    })

    it('takes back an old load failure: the document is fresh', async () => {
        const { now } = await loaded()
        await act(async () => now().reload())
        await settle(1, new Error('lost'))
        expect(now().error).not.toBeNull()

        await act(async () => void now().change(send('write')))
        await settle(2, { title: 'Server' })
        expect(now()).toMatchObject({ data: { title: 'Server' }, error: null })
    })

    it('still finishes, without showing it, when the key changed meanwhile', async () => {
        const { now, go } = await loaded()
        let answered: Doc | null = null
        await act(async () => {
            void now()
                .change(send('write'), rename('Guess'))
                .then((doc) => (answered = doc))
        })
        await go('b')
        expect(now().data).toBeNull()
        await settle(1, { title: 'A again' })
        expect(answered).toEqual({ title: 'A again' })
        expect(now()).toMatchObject({ data: null, loading: true })
    })
})
