/// <reference types="vite/types/importMeta.d.ts" />
import { act, cleanup, fireEvent, screen } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import type { StringTree } from '../../../../ui/core/contract'
import refusedAnswer from '../../../contract/report-refused-answer.json'
import recorded from '../../../contract/reports-screen.json'
import { FakeUpload } from '../../core/fakes'
import { file } from '../helpers'
import { data, drawReports, fakeScrolling, FakeServer, refusal, REPLY, REPORTS, settle } from './helpers'

const SOURCES = import.meta.glob<string>('../../../../ui/react/reports/*.tsx', { query: '?raw', import: 'default', eager: true })
const { asked } = vi.hoisted(() => ({ asked: new Set<string>() }))

vi.mock('../../../../ui/core/text', async (importOriginal) => {
    const original = await importOriginal<typeof import('../../../../ui/core/text')>()

    return {
        ...original,
        t: (...call: Parameters<typeof original.t>) => {
            asked.add(call[1])

            return original.t(...call)
        },
    }
})

let server: FakeServer

beforeEach(() => {
    server = new FakeServer()
    FakeUpload.install()
    fakeScrolling()
    URL.createObjectURL = () => 'blob:picture'
    URL.revokeObjectURL = () => undefined
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const press = async (name: string | RegExp) => {
    fireEvent.click(screen.getByRole('button', { name }))
    await settle()
}
const attach = (...files: File[]) => fireEvent.change(document.querySelector('.fb-reply input[type="file"]') as Element, { target: { files } })

async function openReport(id: number): Promise<void> {
    cleanup()
    window.history.replaceState(null, '', `/reports?report=${id}`)
    await drawReports({ standalone: true })
}

function known(key: string): boolean {
    const found = key.split('.').reduce<StringTree | string | undefined>((tree, part) => (typeof tree === 'object' ? tree[part] : undefined), recorded.strings)

    return typeof found === 'string'
}

// Walks through every state in one go, which takes long on a busy machine.
it('asks only for texts that the configuration has, in every state', { timeout: 30_000 }, async () => {
    const { conversation } = REPORTS
    const comments = conversation.comments.map((comment) => ({ ...comment, mine: false }))
    server.on('GET reports/5', data({ ...conversation, comments }))
    for (const { id } of Object.values(REPORTS)) await openReport(id)

    await openReport(5)
    await press('Enlarge checkout.png')

    await openReport(10)
    await press('Send')
    attach(file('page.svg', 'image/svg+xml'), file('huge.png', 'image/png', 2_000_000), ...['1', '2', '3', '4', '5', '6'].map((name) => file(`${name}.png`)))
    await press('Send')
    await act(async () => FakeUpload.last.respond(201, { data: REPLY }))
    await settle()
    for (let left = 4; left > 0; left--) {
        await act(async () => FakeUpload.last.respond(500, {}))
        await settle()
    }

    for (const answer of [refusal(409, refusedAnswer), data(REPORTS.answeredNo)]) {
        server.on('POST reports/8/answer', answer)
        await openReport(8)
        await press('Not yet')
        fireEvent.submit(document.querySelector('.fb-panel form') as Element)
        await settle()
    }

    const text = { id: 10, title: 'Dark mode', description: '', format: 'plain', edited_at: '2026-06-15T11:00:00+00:00', attachments: [] }
    server.on('GET reports/10', data({ ...REPORTS.waiting, edited_at: '2026-06-15T10:00:00+00:00' }))
    for (const code of ['changed', 'closed']) {
        server.on('POST reports/10/edit', refusal(409, { message: 'Refused.', code, data: text }))
        await openReport(10)
        await press('Edit')
        await press('Save')
    }

    for (const status of [401, 429, 500]) {
        server.on('GET reports', refusal(status))
        server.on('POST reports/10/replies', refusal(status))
        await openReport(10)
        fireEvent.change(screen.getByRole('textbox'), { target: { value: 'Hello' } })
        await press('Send')
    }

    server.on('GET reports', data([]))
    await openReport(77)
    await press(/^Open/)
    await press(/^Done/)

    const written = Array.from(Object.values(SOURCES).join('\n').matchAll(/\bt\('([^']+)'/g), ([, key]) => key as string)

    expect([...asked].filter((key) => !known(key))).toEqual([])
    expect(written.filter((key) => !asked.has(key))).toEqual([])
    expect(written.length).toBeGreaterThan(20)
})
