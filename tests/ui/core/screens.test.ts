// @vitest-environment-options {"url": "http://localhost/"}
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as screens from '../../../ui/core/screens'
import type { Api } from '../../../ui/core/screens'
import { answer, failure, fakeFetch, FakeUpload, file } from './fakes'

const api: Api = { url: 'http://localhost/feedback-board/api/v1', query: 'guard=web&locale=ar&user=u1&signature=abc' }
const at = '2026-12-24T09:00:00+00:00'

beforeEach(() => FakeUpload.install())
afterEach(() => vi.unstubAllGlobals())

describe('the endpoints', () => {
    it.each<[string, () => Promise<unknown>, string, unknown]>([
        ['listReports', () => screens.listReports(api), 'GET reports', null],
        ['openReport', () => screens.openReport(api, 5), 'GET reports/5', null],
        ['replyToReport', () => screens.replyToReport(api, 5, { body: 'Hi', file: null }), 'POST reports/5/replies', { body: 'Hi' }],
        ['answerReport', () => screens.answerReport(api, 5, { fixed: false, asked_at: at, note: 'Still broken' }), 'POST reports/5/answer', { fixed: false, asked_at: at, note: 'Still broken' }],
        ['loadBoard', () => screens.loadBoard(api), 'GET board', null],
        ['moveCard', () => screens.moveCard(api, { report: 5, status: 'resolved', shown: 'new' }), 'POST board/moves', { report: 5, status: 'resolved', shown: 'new' }],
        ['openBoardReport', () => screens.openBoardReport(api, 5), 'GET board/reports/5', null],
        ['setStatus', () => screens.setStatus(api, 5, { status: 'closed', shown: 'new' }), 'POST board/reports/5/status', { status: 'closed', shown: 'new' }],
        ['setPriority', () => screens.setPriority(api, 5, null), 'POST board/reports/5/priority', { priority: null }],
        ['setAssignee', () => screens.setAssignee(api, 5, 'me'), 'POST board/reports/5/assignee', { assignee: 'me' }],
        ['postComment', () => screens.postComment(api, 5, { body: 'Note', internal: true, file: null }), 'POST board/reports/5/comments', { body: 'Note', internal: true }],
        ['prepared', () => screens.prepared(api, 5, 'edit', { fingerprint: 'f', body: 'New' }), 'POST board/reports/5/prepared/edit', { fingerprint: 'f', body: 'New' }],
        ['loadTeam', () => screens.loadTeam(api), 'GET board/team', null],
        ['setDueDate', () => screens.setDueDate(api, 5, null), 'POST board/reports/5/due', { due_on: null }],
        ['setMember', () => screens.setMember(api, 5, 'k', false), 'POST board/reports/5/members', { member: 'k', on: false }],
        ['setLabel', () => screens.setLabel(api, 5, 3, true), 'POST board/reports/5/labels', { label: 3, on: true }],
        ['createLabel', () => screens.createLabel(api, { name: 'Speed', color: 'green' }), 'POST board/labels', { name: 'Speed', color: 'green' }],
        ['changeLabel', () => screens.changeLabel(api, 3, { name: 'Fast', color: 'red' }), 'POST board/labels/3', { name: 'Fast', color: 'red' }],
        ['deleteLabel', () => screens.deleteLabel(api, 3), 'POST board/labels/3/delete', {}],
        ['addChecklist', () => screens.addChecklist(api, 5, 'Fix'), 'POST board/reports/5/checklists', { title: 'Fix' }],
        ['renameChecklist', () => screens.renameChecklist(api, 5, 2, 'After'), 'POST board/reports/5/checklists/2', { title: 'After' }],
        ['deleteChecklist', () => screens.deleteChecklist(api, 5, 2), 'POST board/reports/5/checklists/2/delete', {}],
        ['addTask', () => screens.addTask(api, 5, 2, 'Call'), 'POST board/reports/5/checklists/2/tasks', { text: 'Call' }],
        ['changeTask', () => screens.changeTask(api, 5, 4, { done: true }), 'POST board/reports/5/tasks/4', { done: true }],
        ['moveTask', () => screens.moveTask(api, 5, 4, { checklist: 1, above: 3, below: null }), 'POST board/reports/5/tasks/4/move', { checklist: 1, above: 3, below: null }],
        ['deleteTask', () => screens.deleteTask(api, 5, 4), 'POST board/reports/5/tasks/4/delete', {}],
        ['listAgentKeys', () => screens.listAgentKeys(api), 'GET agent-keys', null],
        ['createAgentKey', () => screens.createAgentKey(api, { name: 'Laptop', level: 'notes' }), 'POST agent-keys', { name: 'Laptop', level: 'notes' }],
        ['revokeAgentKey', () => screens.revokeAgentKey(api, 3), 'POST agent-keys/3/revoke', {}],
    ])('%s', async (_name, call, request, body) => {
        const document = { id: 5 }
        const sent = fakeFetch(answer(200, { data: document }))

        await expect(call()).resolves.toEqual(document)

        const [method, path] = request.split(' ')
        expect(sent).toHaveLength(1)
        expect(sent[0]).toMatchObject({ method, url: `${api.url}/${path}?${api.query}`, body })
    })

    it('leaves the question mark out when there is no query', async () => {
        const sent = fakeFetch(answer(200, { data: [] }))
        await screens.listReports({ ...api, query: '' })

        expect(sent[0]?.url).toBe('http://localhost/feedback-board/api/v1/reports')
    })

    it('passes a refusal on with the document it carries', async () => {
        fakeFetch(answer(409, { message: 'Changed', code: 'changed', data: { id: 5 } }))
        const refused = await failure(screens.prepared(api, 5, 'send', { fingerprint: 'old' }))

        expect([refused.code, refused.data]).toEqual(['changed', { id: 5 }])
    })
})

describe('a comment with an image', () => {
    it('goes as a form with its progress', async () => {
        const percents: number[] = []
        const posting = screens.postComment(api, 5, { body: 'Look', internal: false, file: file('shot.png') }, (percent) => percents.push(percent))
        const upload = FakeUpload.last
        upload.progress(3, 4)
        upload.respond(201, { data: { comment_id: 9, report: { id: 5 } } })

        await expect(posting).resolves.toEqual({ comment_id: 9, report: { id: 5 } })
        expect(upload.url).toBe(`${api.url}/board/reports/5/comments?${api.query}`)
        expect([...upload.body.keys()]).toEqual(['body', 'internal', 'file'])
        expect([upload.body.get('body'), upload.body.get('internal'), (upload.body.get('file') as File).name]).toEqual(['Look', '0', 'shot.png'])
        expect(percents).toEqual([75])
    })

    it('says 1 for an internal note', async () => {
        void screens.postComment(api, 5, { body: '', internal: true, file: file('a.png') }).catch(() => undefined)

        expect(FakeUpload.last.body.get('internal')).toBe('1')
    })

    it('is attached to its comment', async () => {
        const attaching = screens.attachToComment(api, 9, file('b.png'), () => undefined)
        FakeUpload.last.respond(201, { data: { id: 1, name: 'b.png' } })

        await expect(attaching).resolves.toEqual({ id: 1, name: 'b.png' })
        expect(FakeUpload.last.url).toBe(`${api.url}/comments/9/attachments?${api.query}`)
        expect(FakeUpload.last.headers).not.toHaveProperty('Idempotency-Key')
    })
})

describe('the idempotency key of a comment', () => {
    it('follows the text, the kind of comment and the first image', async () => {
        const shot = file('shot.png')
        const attempts = [
            { body: 'Hi', internal: false, file: shot },
            { body: 'Hi', internal: false, file: shot },
            { body: 'Hi', internal: true, file: shot },
            { body: 'Hello', internal: false, file: shot },
            { body: 'Hi', internal: false, file: file('shot.png') },
        ]
        for (const attempt of attempts) {
            const posting = screens.postComment(api, 5, attempt).catch(() => undefined)
            FakeUpload.last.onerror?.()
            await posting
        }
        const [first, second, ...others] = FakeUpload.all.map(({ headers }) => headers['Idempotency-Key'])

        expect(first).toMatch(/^[0-9a-f]{32}$/)
        expect(second).toBe(first)
        expect(new Set([first, ...others]).size).toBe(4)
    })

    it('belongs to one report', async () => {
        const sent = fakeFetch('lost')
        for (const id of [5, 6, 5]) await screens.replyToReport(api, id, { body: 'Hi', file: null }).catch(() => undefined)
        const [first, second, third] = sent.map(({ headers }) => headers['Idempotency-Key'])

        expect(second).not.toBe(first)
        expect(third).toBe(first)
    })
})
