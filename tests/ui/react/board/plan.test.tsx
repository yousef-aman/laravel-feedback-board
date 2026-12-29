// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Checklist, DeveloperReport, Person } from '../../../../ui/core/contract'
import type { Answer } from './helpers'
import { alerts, boardConfig, boardWith, button, card, columns, dragData, draw, ok, open, recorded, reportWith, Server, settle, visit } from './helpers'

const omar: Person = { key: 'omar', name: 'Omar Zahrani' }
const dana: Person = { key: 'dana', name: 'Dana Reed' }
const five = (change: Partial<DeveloperReport>): Answer => reportWith(recorded.conversation, { members: [omar], ...change })
const lists = recorded.conversation.data.checklists as readonly Checklist[]
const GONE = 'Somebody else has changed this in the meantime. This is how it stands now.'

let server: Server

beforeEach(() => {
    visit('/feedback-board/kanban')
    localStorage.clear()
    server = new Server().on('GET board/reports/5', five({})).on('GET board/team', ok({ data: [dana, omar] }))
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
})

const texts = (selector: string, within_: ParentNode = document) => Array.from(within_.querySelectorAll(selector)).map((element) => element.textContent)
/** What was asked after the board and the report. */
const since = (requests = 2) => server.asked.slice(requests)
const press = async (name: string, within_?: HTMLElement) => {
    await userEvent.click(button(name, within_))
    await settle()
}
const check = async (name: string) => {
    await userEvent.click(screen.getByRole('checkbox', { name }))
    await settle()
}
const isOn = (name: string) => screen.getByRole<HTMLInputElement>('checkbox', { name }).checked
const shown = () => Array.from(document.querySelectorAll('.fb-checklists .fb-section')).map((list) => texts('.fb-check', list))
const row = (id: number) => document.querySelector<HTMLElement>(`[data-task="${id}"]`) as HTMLElement
const row_ = (id: number, name: string) => button(name, row(id))
const section = (id: number) => document.querySelector<HTMLElement>(`[data-checklist="${id}"]`) as HTMLElement

describe('a card', () => {
    it('has its labels, the day, what is done and who is on it', async () => {
        await draw()

        expect(Array.from(card(5).querySelectorAll('.fb-tag')).map((tag) => [tag.textContent, tag.className, tag.getAttribute('dir')])).toEqual([
            ['Billing', 'fb-tag fb-tag--red', 'auto'],
            ['الفواتير والطباعة', 'fb-tag fb-tag--blue', 'auto'],
        ])
        expect(card(5).querySelector('.fb-due')?.className).toBe('fb-due fb-due--late')
        expect(card(5).querySelector('.fb-due')?.textContent).toBe('Overdue: Jun 14, 2026')
        expect(card(7).querySelector('.fb-due')?.className).toBe('fb-due')
        expect(card(7).querySelector('.fb-due')?.textContent).toBe('Due date: Jun 20, 2026')
        expect(card(10).querySelector('.fb-tags, .fb-due')).toBeNull()
    })

    it('is not late once the work has ended, nor on the day itself', async () => {
        server.on('GET board', boardWith(({ id }) => ({ due_on: id === 5 ? '2026-06-15' : '2026-06-02', status: id === 5 ? 'new' : 'resolved' })))
        await draw()

        expect(document.querySelectorAll('.fb-due')).toHaveLength(10)
        expect(document.querySelector('.fb-due--late')).toBeNull()
    })

    it('says when everything is done', async () => {
        server.on('GET board', boardWith(({ id }) => ({ tasks: { done: id === 5 ? 3 : 4, total: 4 } })))
        await draw()

        expect(within(card(5)).getByText('3 of 4 done').parentElement?.className).toBe('fb-card__stat')
        expect(within(card(7)).getByText('4 of 4 done').parentElement?.className).toBe('fb-card__stat fb-card__stat--done')
    })

    it('shows three members, and how many more there are', async () => {
        server.on('GET board', boardWith(() => ({ reporter: null, assignee: 'Omar', members: ['Ann', 'Omar', 'Ben', 'Cem', 'Dee', 'Eve'] })))
        await draw()
        const people = card(5).querySelector('.fb-card__people') as HTMLElement

        expect(texts('.fb-avatar, .fb-card__more', people)).toEqual(['O', 'A', 'B', 'C', '+2'])
        expect(texts('.fb-sr-only', people)).toEqual(['Assignee: Omar', 'Members: Ann, Ben, Cem, Dee, Eve'])
    })
})

describe('the label filter', () => {
    const filter = () => screen.getByLabelText<HTMLSelectElement>('Filter by label')

    it('shows the cards of one label, counts them by type, and is kept in the address', async () => {
        await draw()
        expect(texts('option', filter())).toEqual(['All labels', 'Billing', 'الفواتير والطباعة', 'Phones & tablets'])

        await userEvent.selectOptions(filter(), '2')
        expect(columns()).toEqual({ in_review: [7], in_progress: [5], declined: [2] })
        expect(window.location.search).toBe('?label=2')
        expect(texts('.fb-filter .fb-count')[0]).toBe('3')

        await userEvent.click(button('Bug 1'))
        expect(columns()).toEqual({ in_progress: [5] })
        expect(window.location.search).toBe('?label=2&type=bug')

        await userEvent.selectOptions(filter(), '')
        expect(window.location.search).toBe('?type=bug')
    })

    it.each([
        ['2', '2', 3],
        ['9', '', 10],
        ['x', '', 10],
    ])('opens with the label of the address (%s)', async (asked, value, cards) => {
        visit(`/feedback-board/kanban?label=${asked}`)
        await draw()

        expect(filter().value).toBe(value)
        expect(document.querySelectorAll('.fb-card')).toHaveLength(cards)
    })

    it('is not there before the first label', async () => {
        server.on('GET board', ok({ data: { ...recorded.board.data, labels: [] } }))
        await draw()

        expect(screen.queryByLabelText('Filter by label')).toBeNull()
    })
})

it.each([false, undefined])('shows nothing of this where the server does not store it (planning: %s)', async (planning) => {
    await draw(boardConfig({ planning }))
    const dialog = await open(5)

    expect(texts('.fb-prop__label', dialog)).toEqual(['Priority', 'Assignee', 'Reporter'])
    expect(dialog.querySelector('.fb-checklists')).toBeNull()
})

describe('the due date', () => {
    const field = () => screen.getByLabelText<HTMLInputElement>('Due date', { selector: 'input' })

    it('is changed in place, and the focus comes back', async () => {
        server.on('POST board/reports/5/due', five({ due_on: '2026-07-01' }))
        await draw()
        await open(5)
        expect(button('Edit Due date').getAttribute('aria-expanded')).toBe('false')
        await press('Edit Due date')
        expect(button('Edit Due date').getAttribute('aria-expanded')).toBe('true')
        expect(document.activeElement).toBe(field())
        expect([field().value, field().type, field().min]).toEqual(['2026-06-14', 'date', '2000-01-01'])

        fireEvent.change(field(), { target: { value: '2026-07-01' } })
        await press('Save')
        expect(since()).toEqual(['POST board/reports/5/due {"due_on":"2026-07-01"}'])
        expect(document.querySelector('.fb-plan')).toBeNull()
        expect(document.activeElement).toBe(button('Edit Due date'))
        expect(texts('.fb-detail .fb-due')).toEqual(['Due date: Jul 1, 2026'])
        expect(card(5).querySelector('.fb-due')?.textContent).toBe('Due date: Jul 1, 2026')
    })

    it('is taken away', async () => {
        server.on('POST board/reports/5/due', five({ due_on: null }))
        await draw()
        await open(5)
        await press('Edit Due date')
        await press('Remove the date')

        expect(since()).toEqual(['POST board/reports/5/due {"due_on":null}'])
        expect(document.querySelector('.fb-due')?.closest('.fb-card')).not.toBe(card(5))
        await press('Edit Due date')
        expect(screen.queryByRole('button', { name: 'Remove the date' })).toBeNull()
    })

    it('stays open when it was not saved', async () => {
        server.on('POST board/reports/5/due', { status: 422, body: { message: '', errors: { due_on: ['Not a day.'] } } })
        await draw()
        await open(5)
        await press('Edit Due date')
        await press('Save')

        expect(alerts()).toEqual(['Not a day.'])
        expect(field().value).toBe('2026-06-14')
        await press('Cancel')
        expect(document.activeElement).toBe(button('Edit Due date'))
    })

    it('is left with Escape, which keeps the report open', async () => {
        await draw()
        await open(5)
        await press('Edit Due date')
        await userEvent.keyboard('{Escape}')
        expect(document.querySelector('.fb-plan')).toBeNull()
        expect(document.activeElement).toBe(button('Edit Due date'))

        await userEvent.keyboard('{Escape}')
        expect(screen.queryByRole('dialog')).toBeNull()
    })
})

describe('the members', () => {
    it('are asked for when they are needed, and put on and taken off', async () => {
        server.on('POST board/reports/5/members', five({ members: [omar, dana] }), five({ members: [dana] }))
        await draw()
        await open(5)
        expect(texts('.fb-member')).toEqual(['OOmar Zahrani'])
        await press('Edit Members')
        expect(since()).toEqual(['GET board/team'])
        expect(document.activeElement).toBe(screen.getByRole('checkbox', { name: 'Dana Reed' }))
        expect([isOn('Dana Reed'), isOn('Omar Zahrani')]).toEqual([false, true])

        await check('Dana Reed')
        await check('Omar Zahrani')
        expect(since(3)).toEqual(['POST board/reports/5/members {"member":"dana","on":true}', 'POST board/reports/5/members {"member":"omar","on":false}'])
        expect(texts('.fb-member')).toEqual(['DDana Reed'])

        await press('Close', screen.getByRole('group', { name: 'Members' }))
        expect(document.activeElement).toBe(button('Edit Members'))
    })

    it('shows the change before the answer, and takes it back when it is refused', async () => {
        server.hold('POST board/reports/5/members')
        await draw()
        await open(5)
        await press('Edit Members')
        await check('Dana Reed')
        expect(isOn('Dana Reed')).toBe(true)

        await server.give('POST board/reports/5/members', { status: 409, body: { message: GONE, code: 'gone', data: { ...recorded.conversation.data, members: [omar] } } })
        expect(isOn('Dana Reed')).toBe(false)
        expect(alerts()).toEqual([GONE])
    })

    it('has one who left the team, to take them off', async () => {
        server.on('GET board/team', ok({ data: [dana] }))
        await draw()
        await open(5)
        await press('Edit Members')

        expect(texts('.fb-choices bdi')).toEqual(['Omar Zahrani', 'Dana Reed'])
        expect(screen.getByText('Other developers appear here once they have opened the board.')).toBeTruthy()
    })

    it('can be asked for again', async () => {
        server.on('GET board/team', 'lost', ok({ data: [dana, omar] }))
        await draw()
        await open(5)
        await press('Edit Members')
        await press('Try again')

        expect(texts('.fb-choices bdi')).toEqual(['Dana Reed', 'Omar Zahrani'])
        expect(screen.queryByText('Other developers appear here once they have opened the board.')).toBeNull()
    })
})

describe('the labels', () => {
    const dialog = () => screen.getByRole('dialog')

    it('are put on and taken off', async () => {
        server.on('POST board/reports/5/labels', five({ labels: [1, 2, 3] }), five({ labels: [2, 3] }))
        await draw()
        await open(5)
        expect(texts('.fb-props .fb-tag', dialog())).toEqual(['Billing', 'الفواتير والطباعة'])
        await press('Edit Labels')
        expect(document.activeElement).toBe(screen.getByRole('checkbox', { name: 'Billing' }))

        await check('Phones & tablets')
        await check('Billing')
        expect(since()).toEqual(['POST board/reports/5/labels {"label":3,"on":true}', 'POST board/reports/5/labels {"label":1,"on":false}'])
        expect(texts('.fb-tag', card(5))).toEqual(['الفواتير والطباعة', 'Phones & tablets'])
    })

    it('are made, and put on the report that is open', async () => {
        server.on('POST board/labels', { status: 201, body: recorded.labelCreated }).on('POST board/reports/5/labels', five({ labels: [1, 2, 4] }))
        await draw()
        await open(5)
        await press('Edit Labels')
        await press('New label')
        expect(document.activeElement).toBe(screen.getByLabelText('Name'))
        await userEvent.type(screen.getByLabelText('Name'), 'Speed')
        await userEvent.click(screen.getByRole('radio', { name: 'Green' }))
        await press('Save')

        expect(since()).toEqual(['POST board/labels {"name":"Speed","color":"green"}', 'POST board/reports/5/labels {"label":4,"on":true}'])
        expect(isOn('Speed')).toBe(true)
        expect(texts('.fb-tag', card(5))).toEqual(['Billing', 'الفواتير والطباعة', 'Speed'])
        expect(document.activeElement).toBe(button('New label'))
    })

    it('starts with the form when the board has none', async () => {
        server.on('GET board', ok({ data: { ...recorded.board.data, labels: [] } }))
        await draw()
        await open(5)
        await press('Edit Labels')

        expect(document.activeElement).toBe(screen.getByLabelText('Name'))
        expect(screen.getAllByRole('radio').map((one) => (one as HTMLInputElement).value)).toEqual(['gray', 'red', 'orange', 'yellow', 'green', 'blue', 'purple', 'pink'])
    })

    it('are renamed, on every card', async () => {
        server.on('POST board/labels/1', ok(recorded.labelChanged))
        await draw()
        await open(5)
        await press('Edit Labels')
        await userEvent.click(screen.getAllByRole('button', { name: 'Edit', description: 'Billing' })[0] as HTMLElement)
        expect(screen.getByLabelText<HTMLInputElement>('Name').value).toBe('Billing')
        expect(screen.getByRole<HTMLInputElement>('radio', { name: 'Red' }).checked).toBe(true)
        await userEvent.clear(screen.getByLabelText('Name'))
        await userEvent.type(screen.getByLabelText('Name'), 'Money')
        await press('Save')

        expect(since()).toEqual(['POST board/labels/1 {"name":"Money","color":"red"}'])
        expect(texts('.fb-tag', card(5))[0]).toBe('Checkout')
        expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Edit', description: 'Checkout' }))
    })

    it('are deleted everywhere, after a question', async () => {
        const confirm = vi.fn(() => false)
        vi.stubGlobal('confirm', confirm)
        server.on('POST board/labels/2/delete', ok({ data: recorded.board.data.labels.filter(({ id }) => id !== 2) }))
        await draw()
        await open(5)
        await press('Edit Labels')
        await userEvent.click(screen.getByRole('button', { name: 'Edit', description: 'الفواتير والطباعة' }))
        await press('Delete')
        expect(confirm).toHaveBeenCalledWith('Delete this label? It is removed from every report.')
        expect(since()).toEqual([])

        confirm.mockReturnValue(true)
        await press('Delete')
        expect(since()).toEqual(['POST board/labels/2/delete {}'])
        expect(texts('.fb-tag', card(5))).toEqual(['Billing'])
        expect(texts('.fb-tag', card(2))).toEqual([])
        expect(document.activeElement).toBe(button('New label'))
    })

    it('are put on the report they were made for, also when another one is open by then', async () => {
        server.on('POST board/labels', { status: 201, body: recorded.labelCreated }).hold('POST board/labels').on('POST board/reports/5/labels', five({ labels: [1, 2, 4] }))
        await draw()
        await open(5)
        await press('Edit Labels')
        await press('New label')
        await userEvent.type(screen.getByLabelText('Name'), 'Speed')
        await press('Save')
        await userEvent.keyboard('{Escape}{Escape}{Escape}')
        expect(screen.queryByRole('dialog')).toBeNull()
        const other = recorded.board.data.reports.find(({ id }) => id === 7)
        fireEvent.click(card(7))
        await server.give('POST board/labels')
        await settle()

        expect(server.asked[server.asked.length - 1]).toBe('POST board/reports/5/labels {"label":4,"on":true}')
        expect(screen.getByRole('dialog').querySelector('h2')?.textContent).toBe(other?.title)
    })

    it('says that somebody deleted it, and shows those there are', async () => {
        server.on('POST board/labels/1', { status: 409, body: { message: GONE, code: 'gone', data: recorded.board.data.labels.slice(1) } })
        await draw()
        await open(5)
        await press('Edit Labels')
        await userEvent.click(screen.getByRole('button', { name: 'Edit', description: 'Billing' }))
        await press('Save')

        expect(alerts()).toEqual([GONE])
        expect(texts('.fb-choices .fb-tag')).toEqual(['الفواتير والطباعة', 'Phones & tablets'])
    })

    it('leaves the form with Escape, then the list, then the report', async () => {
        await draw()
        await open(5)
        await press('Edit Labels')
        await press('New label')
        await userEvent.keyboard('{Escape}')
        expect(document.activeElement).toBe(button('New label'))
        await userEvent.keyboard('{Escape}')
        expect(document.activeElement).toBe(button('Edit Labels'))
        await userEvent.keyboard('{Escape}')
        expect(screen.queryByRole('dialog')).toBeNull()
    })
})

describe('the checklists', () => {
    it('show what is done', async () => {
        await draw()
        const dialog = await open(5)

        expect(texts('.fb-checklists h3', dialog)).toEqual(['Fix', 'بعد النشر'])
        expect(shown()).toEqual([['Find where delivery is added', 'Count it once', 'Test with <b>pick-up</b>'], ['إخبار المحاسب']])
        expect(within(dialog).getByText('2 of 3 done')).toBeTruthy()
        expect(Array.from(dialog.querySelectorAll('progress')).map(({ value, max }) => [value, max])).toEqual([[2, 3], [0, 1]])
        expect(row(1).querySelector('.fb-task__done')?.textContent).toBe('Count it once')
    })

    it('ticks a task at once', async () => {
        server.hold('POST board/reports/5/tasks/3').on('POST board/reports/5/tasks/3', five({ checklists: lists.map((list) => ({ ...list, tasks: list.tasks.map((task) => ({ ...task, done: true })) })) }))
        await draw()
        await open(5)
        await check('Test with <b>pick-up</b>')
        expect(isOn('Test with <b>pick-up</b>')).toBe(true)
        expect(screen.getByText('3 of 3 done')).toBeTruthy()
        expect(within(card(5)).getByText('2 of 4 done')).toBeTruthy()

        await server.give('POST board/reports/5/tasks/3')
        expect(since()).toEqual(['POST board/reports/5/tasks/3 {"done":true}'])
        expect(within(card(5)).getByText('4 of 4 done')).toBeTruthy()
    })

    it('takes one task after the other', async () => {
        const [fix, after] = lists as [Checklist, Checklist]
        server.on('POST board/reports/5/checklists/2/tasks', { status: 201, body: five({ checklists: [fix, { ...after, tasks: [...after.tasks, { id: 9, text: 'Call', done: false }] }] }).body })
        await draw()
        await open(5)
        const field = within(section(2)).getByLabelText<HTMLInputElement>('Task')
        await userEvent.type(field, 'Call{Enter}')
        await settle()

        expect(since()).toEqual(['POST board/reports/5/checklists/2/tasks {"text":"Call"}'])
        expect(shown()[1]).toEqual(['إخبار المحاسب', 'Call'])
        expect(field.value).toBe('')
        expect(document.activeElement).toBe(field)
        await userEvent.type(field, '  {Enter}')
        expect(since()).toHaveLength(1)
    })

    it('keeps a task that was not saved in its field', async () => {
        server.on('POST board/reports/5/checklists/2/tasks', 'lost')
        await draw()
        await open(5)
        const field = within(section(2)).getByLabelText<HTMLInputElement>('Task')
        await userEvent.type(field, 'Call{Enter}')
        await settle()

        expect(field.value).toBe('Call')
        expect(alerts()).toEqual(['This was not saved. Try again.'])
    })

    it('changes and deletes a task', async () => {
        const [fix, after] = lists as [Checklist, Checklist]
        const without = five({ checklists: [{ ...fix, tasks: fix.tasks.slice(0, 2) }, after] })
        server.on('POST board/reports/5/tasks/3', five({})).on('POST board/reports/5/tasks/3/delete', without)
        await draw()
        await open(5)
        await userEvent.click(row_(3, 'Edit'))
        const field = within(section(1)).getAllByLabelText<HTMLInputElement>('Task')[0] as HTMLInputElement
        expect(document.activeElement).toBe(field)
        expect(field.selectionStart).toBe(field.value.length)
        await userEvent.type(field, '!')
        await press('Save')
        expect(since()).toEqual(['POST board/reports/5/tasks/3 {"text":"Test with <b>pick-up</b>!"}'])
        expect(document.activeElement).toBe(row_(3, 'Edit'))

        await userEvent.click(row_(3, 'Edit'))
        await press('Delete')
        expect(since(3)).toEqual(['POST board/reports/5/tasks/3/delete {}'])
        expect(shown()[0]).toHaveLength(2)
        expect(document.activeElement).toBe(row_(1, 'Edit'))
    })

    it('goes on from the next task when one is deleted, and from the checklist after its last', async () => {
        const [fix, after] = lists as [Checklist, Checklist]
        server.on('POST board/reports/5/tasks/2/delete', five({ checklists: [{ ...fix, tasks: fix.tasks.slice(1) }, after] })).on('POST board/reports/5/tasks/4/delete', 'lost')
        await draw()
        await open(5)
        await userEvent.click(row_(2, 'Edit'))
        await press('Delete')
        expect(document.activeElement).toBe(row_(1, 'Edit'))

        await userEvent.click(row_(4, 'Edit'))
        await press('Delete')
        expect(alerts()).toEqual(['This was not saved. Try again.'])
        expect(document.activeElement).toBe(row_(4, 'Delete'))
        server.on('POST board/reports/5/tasks/4/delete', five({ checklists: [fix, { ...after, tasks: [] }] }))
        await press('Delete')
        expect(document.activeElement).toBe(button('Edit', section(2)))
    })

    it('are added, renamed and deleted', async () => {
        const [fix, after] = lists as [Checklist, Checklist]
        const more = [fix, after, { id: 7, title: 'Checklist', tasks: [] }]
        const confirm = vi.fn(() => true)
        vi.stubGlobal('confirm', confirm)
        server
            .on('POST board/reports/5/checklists', { status: 201, body: five({ checklists: more }).body })
            .on('POST board/reports/5/checklists/7', five({ checklists: [fix, after, { id: 7, title: 'Later', tasks: [] }] }))
            .on('POST board/reports/5/checklists/7/delete', five({}))
        await draw()
        await open(5)
        await press('Add a checklist')
        expect(screen.getByLabelText<HTMLInputElement>('Title').value).toBe('Checklist')
        await press('Save')
        expect(document.activeElement).toBe(button('Add a checklist'))
        expect(section(7).querySelector('progress')).toBeNull()

        await userEvent.click(button('Edit', section(7)))
        await userEvent.clear(screen.getByLabelText('Title'))
        await userEvent.type(screen.getByLabelText('Title'), 'Later')
        await press('Save')
        expect(section(7).querySelector('h3')?.textContent).toBe('Later')

        await userEvent.click(button('Edit', section(7)))
        await press('Delete')
        expect(confirm).toHaveBeenCalledWith('Delete this checklist and its tasks?')
        expect(section(7)).toBeNull()
        expect(document.activeElement).toBe(button('Add a checklist'))
        expect(since()).toEqual([
            'POST board/reports/5/checklists {"title":"Checklist"}',
            'POST board/reports/5/checklists/7 {"title":"Later"}',
            'POST board/reports/5/checklists/7/delete {}',
        ])
    })
})

describe('the order of the tasks', () => {
    const MOVE = 'POST board/reports/5/tasks/'
    const ids = () => Array.from(document.querySelectorAll('[data-checklist]')).map((list) => Array.from(list.querySelectorAll('[data-task]')).map((task) => Number((task as HTMLElement).dataset['task'])))
    const press_ = async (key: string) => {
        fireEvent.keyDown(document.activeElement as Element, { key, altKey: true })
        await waitFor(() => expect(document.activeElement?.className).toBe('fb-task__grip'))
    }

    beforeEach(() => {
        for (const id of [1, 2, 3, 4]) server.hold(`${MOVE}${id}/move`)
    })

    it('is changed with Alt and an arrow, from one checklist into the next', async () => {
        await draw()
        await open(5)
        const grip = 'Move the task: drag it, or press Alt with the up or down arrow'
        row_(1, grip).focus()
        await press_('ArrowDown')
        expect(ids()).toEqual([[2, 3, 1], [4]])
        await press_('ArrowDown')
        expect(ids()).toEqual([[2, 3], [1, 4]])
        expect(document.activeElement).toBe(row_(1, grip))
        await press_('ArrowUp')
        expect(ids()).toEqual([[2, 3, 1], [4]])

        await settle()
        expect(since()).toEqual([`${MOVE}1/move {"checklist":1,"above":3,"below":null}`])
        await server.give(`${MOVE}1/move`, five({ checklists: lists }))
        expect(since()[1]).toBe(`${MOVE}1/move {"checklist":2,"above":null,"below":4}`)
    })

    it('ends at the first and the last task', async () => {
        await draw()
        await open(5)
        fireEvent.keyDown(row_(2, 'Edit'), { key: 'ArrowUp', altKey: true })
        fireEvent.keyDown(row_(4, 'Edit'), { key: 'ArrowDown', altKey: true })
        fireEvent.keyDown(row_(1, 'Edit'), { key: 'ArrowDown' })
        await settle()

        expect(since()).toEqual([])
    })

    /** Every row is 100 high; the tests' browser knows no layout. */
    function layOut(): void {
        vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
            const rows = Array.from(this.parentElement?.children ?? []).filter((one) => !one.classList.contains('fb-task--away'))

            return this.matches('[data-task]') ? new DOMRect(0, 100 * rows.indexOf(this), 100, 100) : new DOMRect(0, 0, 500, 500)
        })
    }

    function at(name: 'dragOver' | 'drop' | 'dragLeave' | 'dragEnter', element: HTMLElement, data: ReturnType<typeof dragData>, y: number): boolean {
        const event = new Event(name.toLowerCase(), { bubbles: true, cancelable: true })
        Object.defineProperties(event, { dataTransfer: { value: data }, clientX: { value: 10 }, clientY: { value: y } })

        return !fireEvent(element, event)
    }

    it('is changed by dragging, with a gap where the task would land', async () => {
        layOut()
        await draw()
        await open(5)
        const data = dragData()
        fireEvent.dragStart(row(4), { dataTransfer: data })
        expect(at('dragOver', section(1), data, 120)).toBe(true)
        expect(Array.from(section(1).querySelector('.fb-tasks')?.children ?? []).map((one) => one.className)).toEqual(['fb-task', 'fb-task-gap', 'fb-task', 'fb-task'])
        expect(row(4).className).toBe('fb-task fb-task--away')

        at('dragLeave', section(1), data, 900)
        expect(document.querySelector('.fb-task-gap')).toBeNull()

        expect(at('drop', section(1), data, 120)).toBe(true)
        await settle()
        expect(ids()).toEqual([[2, 4, 1, 3], []])
        expect(since()).toEqual([`${MOVE}4/move {"checklist":1,"above":2,"below":1}`])
        await server.give(`${MOVE}4/move`, { status: 409, body: { message: GONE, code: 'gone', data: recorded.conversation.data } })
        expect(ids()).toEqual([[2, 1, 3], [4]])
        expect(alerts()).toEqual([GONE])
    })

    it('leaves a task alone while its text is changed, and still counts it', async () => {
        layOut()
        await draw()
        await open(5)
        await userEvent.click(row_(1, 'Edit'))
        const field = within(row(1)).getByLabelText('Task')
        fireEvent.keyDown(field, { key: 'ArrowDown', altKey: true })
        const text = dragData()
        fireEvent.dragStart(field, { dataTransfer: text })
        expect(text.types).toEqual([])
        expect(since()).toEqual([])

        const data = dragData()
        fireEvent.dragStart(row(4), { dataTransfer: data })
        at('drop', section(1), data, 210)
        await settle()
        expect(since()).toEqual([`${MOVE}4/move {"checklist":1,"above":1,"below":3}`])
    })

    it('does nothing where the task already is, or with anything else that is dragged', async () => {
        layOut()
        await draw()
        await open(5)
        const data = dragData()
        fireEvent.dragStart(row(2), { dataTransfer: data })
        at('drop', section(1), data, 10)
        expect(at('dragOver', section(1), dragData({ Files: '' }), 10)).toBe(false)
        expect(at('drop', section(1), dragData({ Files: '' }), 10)).toBe(false)
        await settle()

        expect(since()).toEqual([])
    })
})
