// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
/// <reference types="vite/types/importMeta.d.ts" />
import { act, cleanup, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, it, vi } from 'vitest'
import type { ActivityAction, ContextField, DeveloperReport, FeedActivity, FeedComment, PreparedReply, StringTree } from '../../../../ui/core/contract'
import reportsScreen from '../../../contract/reports-screen.json'
import { FakeUpload } from '../../core/fakes'
import { file } from '../helpers'
import type { Answer } from './helpers'
import { boardConfig, boardWith, button, drag, draw, ok, open, recorded, reportWith, Server, settle, visit } from './helpers'

const SOURCES = import.meta.glob<string>(['../../../../ui/react/board/*', '../../../../ui/react/parts/*', '../../../../ui/core/errors.ts'], {
    query: '?raw',
    import: 'default',
    eager: true,
})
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

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const { strings } = boardConfig()

/** Every key under `tree`: `status.new`, `activity.sentence.created`. */
function keysOf(tree: StringTree, prefix = ''): string[] {
    return Object.entries(tree).flatMap(([name, value]) => (typeof value === 'string' ? prefix + name : keysOf(value, `${prefix}${name}.`)))
}

const press = async (name: string | RegExp): Promise<void> => {
    await userEvent.click(screen.getAllByRole('button', { name })[0] as HTMLElement)
    await settle()
}
const write = (label: string, text: string) => userEvent.type(screen.getByLabelText(label), text)
const refusal = (code: string, data: unknown = null): Answer => ({ status: 409, body: { message: '', code, data } })

const suggestion = recorded.suggestion.data as unknown as DeveloperReport
const draft = { ...(suggestion.prepared as PreparedReply), outcome: 'resolved', image_url: 'https://app.test/image' } as const
const FIELDS: Record<ContextField, true> = { page_url: true, browser: true, locale: true, route: true, code: true, frontend_file: true, app_version: true }
const ACTIONS: Record<ActivityAction, Partial<FeedActivity>[]> = {
    created: [{}],
    status_changed: [{ from: 'new', to: 'closed' }, { to: 'closed' }],
    assigned: [{ assignee: 'Omar' }],
    unassigned: [{}],
    priority_changed: [{ to: 'low' }, {}],
    type_changed: [{ to: 'bug' }],
    reporter_confirmed: [{}],
    reporter_reopened: [{}],
    due_changed: [{ to: '2026-06-20' }, {}],
    member_added: [{ assignee: 'Omar' }],
    member_removed: [{ assignee: 'Omar' }],
}
const activities = Object.entries(ACTIONS).flatMap(([action, changes]) =>
    changes.map((change) => ({ kind: 'activity', action, actor: null, from: null, to: null, assignee: null, created_at: null, ...change }) as FeedActivity),
)
const comments = (['reporter', 'developer', 'ai'] as const).map(
    (role) => ({ kind: 'comment', role, name: null, internal: role === 'ai', body: 'Hello', format: 'plain', edited_at: null, editable: false, created_at: null, attachments: [], written_by: null }) as Omit<FeedComment, 'id'>,
)
const picture = { id: 1, name: 'a.png', url: 'https://app.test/a.png', image: true, size: null, key: null, created_at: null }
const everything = {
    context: (Object.keys(FIELDS) as ContextField[]).map((field) => ({ field, value: 'x', href: null })),
    pull_request: 'https://github.com/acme/app/pull/1',
    attachments: [picture, { ...picture, id: 2, name: 'a.pdf', image: false }],
    feed: [...activities, ...comments].map((entry, index) => ({ ...entry, id: index + 1 })),
    prepared: draft,
}

it('asks only for texts that the configuration has, in every state', async () => {
    const server = new Server()
    const again = async () => {
        cleanup()
        visit('/feedback-board/kanban')
        await draw(boardConfig(), { standalone: true })
    }

    // The board, and what it says after a move that is refused.
    server.on('GET board', boardWith(({ id }) => ({ news: { new: id === 1, unread: id === 2 ? 3 : 0 }, status: 'new' }), { by_agent: null }))
    await again()
    server.on('GET board', ok(recorded.board)).on('POST board/moves', refusal('reopened', recorded.board.data), refusal('busy', recorded.board.data))
    await again()
    await drag(10, 'closed')
    await drag(10, 'closed')

    // What loads fail with.
    for (const status of [401, 429, 500]) {
        server.on('GET board', { status, body: {} }, ok(recorded.board))
        await again()
        await press('Try again')
    }

    // A report with everything, and one with nothing.
    server.on('GET board/reports/7', reportWith(recorded.suggestion, everything as Partial<DeveloperReport>))
    await open(7)
    await press('Enlarge a.png')
    await press('Close the preview')
    await press('Hide activity')
    await press('Send')
    await press('Internal note')
    server.on('GET board/reports/10', reportWith(recorded.waiting, { reporter: null, assignee: null, description: null, priority: null, feed: [], context: [] }))
    await again()
    await open(10)

    // A text that its author changes, also when somebody else did or the report was closed.
    const text = { id: 10, title: 'Dark mode', description: '', format: 'plain', edited_at: '2026-06-15T11:00:00+00:00', attachments: [] }
    server
        .on('GET board/reports/10', reportWith(recorded.waiting, { editable: true, edited_at: '2026-06-15T10:00:00+00:00' }))
        .on('POST reports/10/edit', refusal('changed', text), refusal('closed', text))
    await again()
    await open(10)
    await press('Edit')
    await press('Save')
    await press('Save')

    // Images, of which not every one is saved.
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:1', revokeObjectURL: () => undefined }))
    const images = ['1', '2', '3', '4', '5', '6'].map((name) => file(`${name}.png`))
    for (const files of [[file('page.svg', 'image/svg+xml')], [file('huge.png', 'image/png', 9_000_000)], images])
        await userEvent.setup({ applyAccept: false }).upload(screen.getByLabelText('Attach an image'), files)
    await userEvent.click(button('Send'))
    await act(async () => FakeUpload.last.respond(201, { data: { comment_id: 16, report: recorded.waiting.data } }))
    for (let left = 4; left > 0; left--) {
        await settle()
        await act(async () => FakeUpload.last.respond(500, {}))
    }
    await settle()

    // The prepared reply: a draft, an approved one, and what the server refuses.
    const reply = (prepared: Partial<PreparedReply>) => reportWith(recorded.suggestion, { prepared: { ...draft, ...prepared } })
    vi.stubGlobal('confirm', () => true)
    server
        .on('GET board/reports/7', reply({}))
        .on('POST board/reports/7/prepared/approve', reply({ state: 'approved', approved_by: 'Omar' }))
        .on('POST board/reports/7/prepared/send', ...['gone', 'changed', 'approver_gone', 'busy'].map((code) => refusal(code, suggestion)))
    await again()
    await open(7)
    await press('Edit')
    await press('Cancel')
    await press('Approve, send when live')
    await press('Fix is live, send')
    for (let left = 3; left > 0; left--) await press('Send now')
    await press('Discard')

    // The due date, the members, the labels and the tasks.
    server
        .on('GET board/reports/5', ok(recorded.conversation))
        .on('GET board/team', ok({ data: [] }))
        .on('POST board/reports/5/due', { status: 422, body: { message: '', errors: {} } })
        .on('POST board/labels/1', refusal('gone', recorded.board.data.labels))
    vi.stubGlobal('confirm', () => false)
    await again()
    await open(5)
    await press('Edit Due date')
    await press('Save')
    await press('Edit Members')
    await press('Edit Labels')
    await userEvent.click(screen.getByRole('button', { name: 'Edit', description: 'Billing' }))
    await press('Save')
    await press('Delete')
    await press('New label')
    await press('Edit Labels')
    await userEvent.click(within(document.querySelector('.fb-checklists') as HTMLElement).getAllByRole('button', { name: 'Edit' })[0] as HTMLElement)
    await press('Delete')
    await press('Add a checklist')

    // The agents' keys.
    vi.stubGlobal('confirm', () => true)
    server
        .on('GET agent-keys', ok({ data: [] }))
        .on('POST agent-keys', refusal('limit'), refusal('busy'), { status: 201, body: recorded.agentKeysIssued })
        .on('POST agent-keys/4/revoke', ok(recorded.agentKeys))
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: () => Promise.resolve() } })
    await again()
    await press('Connect your agent')
    await write('Key name', 'phone')
    for (let left = 3; left > 0; left--) await press('Create key')
    await press('Copy')
    await press('Revoke')

    const known = new Set(keysOf(strings))
    expect([...asked].filter((key) => !known.has(key))).toEqual([])

    // That it was every state: each key in the sources was asked for, and of these groups all there are. "Replied" stands for a comment, which the feed has.
    const written = Array.from(Object.values(SOURCES).join('\n').matchAll(/'((\w+)(?:\.\w+)+)'/g))
        .filter(([, , group = '']) => group in strings)
        .map(([, key = '']) => key)
    const groups = keysOf(strings).filter((key) => /^(activity\.sentence|agents|kanban|priority|role|status|type)\.(?!replied)/.test(key))
    expect(written.length).toBeGreaterThan(80)
    expect([...written, ...groups].filter((key) => !asked.has(key))).toEqual([])

    // And the configuration has nothing else, except what the other screen says of the same things.
    const others = new Set(keysOf(reportsScreen.strings))
    expect([...known].filter((key) => !asked.has(key) && !others.has(key))).toEqual(['activity.sentence.replied'])
}, 20_000)
