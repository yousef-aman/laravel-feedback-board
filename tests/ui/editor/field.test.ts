import { createEvent, fireEvent, screen } from '@testing-library/dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { EditorStrings } from '../../../ui/core/editor'
import type { OutgoingFile } from '../../../ui/core/written'
import { overField } from '../../../ui/editor'
import type { FieldEditor, FieldOptions } from '../../../ui/editor/field'
import reportsScreen from '../../contract/reports-screen.json'
import { file } from '../core/fakes'

const strings = reportsScreen.editor.strings as EditorStrings
const onShown = vi.fn()
const onChange = vi.fn()
const typed = vi.fn()
const around = vi.fn()
let sent: OutgoingFile[][]
let made: FieldEditor | undefined

beforeEach(() => {
    sent = []
    vi.clearAllMocks()
    URL.createObjectURL = vi.fn((picture: File) => `blob:${picture.name}`) as typeof URL.createObjectURL
    URL.revokeObjectURL = vi.fn()
    Range.prototype.getClientRects = () => [] as unknown as DOMRectList
    Range.prototype.getBoundingClientRect = () => new DOMRect()
    document.elementFromPoint = () => null
})

afterEach(() => {
    made?.destroy()
    document.body.replaceChildren()
})

const field = () => document.querySelector('textarea') as HTMLTextAreaElement
const host = () => document.querySelector('[data-host]') as HTMLElement
const area = () => document.querySelector('.fb-editor__area') as HTMLElement
const images = () => Array.from(host().querySelectorAll('.fb-editor__image img')).map((image) => image.getAttribute('src'))
const turn = (wait = 0) => new Promise((resolve) => setTimeout(resolve, wait))

function page(text = ''): void {
    document.body.innerHTML = `
        <form><label for="body">Your reply <span>*</span></label><textarea id="body" placeholder="Write here"></textarea><div data-host></div></form>`
    field().value = text
    field().addEventListener('input', () => typed(field().value))
    for (const name of ['paste', 'drop']) document.querySelector('form')?.addEventListener(name, around)
}

function over(options: Partial<FieldOptions> = {}): FieldEditor {
    made = overField(field(), host(), { dir: 'ltr', strings, bar: null, format: 'plain', images: {}, onShown, onChange, onFiles: (files) => void sent.push([...files]), ...options })

    return made
}

function paste(text: string, files: File[] = []): Event {
    const event = createEvent.paste(area(), { clipboardData: { getData: (type: string) => (type === 'text/plain' ? text : ''), files, items: [], types: [] } })
    fireEvent(area(), event)

    return event
}

describe('taking the place of the field', () => {
    it('shows its text under its name', () => {
        page('Two *stars*')
        field().setAttribute('aria-describedby', 'hint')
        over()

        expect(onShown.mock.calls).toEqual([[true]])
        expect(area().textContent).toBe('Two *stars*')
        expect(area().getAttribute('aria-label')).toBe('Your reply')
        expect(area().getAttribute('aria-describedby')).toBe('hint')
        expect(typed).not.toHaveBeenCalled()
    })

    it('waits for somebody who writes, and for the press that leaves the field', async () => {
        page()
        field().focus()
        over()
        field().value = 'Written before'
        await turn()
        expect(onShown).not.toHaveBeenCalled()

        fireEvent.pointerDown(document.body)
        field().blur()
        await turn(20)
        expect(onShown).not.toHaveBeenCalled()

        fireEvent.pointerUp(document.body)
        await turn(5)
        expect(onShown.mock.calls).toEqual([[true]])
        expect(area().textContent).toBe('Written before')
    })

    it('stays with somebody who came back to the field', async () => {
        page()
        field().focus()
        over()
        field().blur()
        field().focus()
        await turn(5)
        expect(onShown).not.toHaveBeenCalled()

        field().blur()
        await turn(5)
        expect(onShown.mock.calls).toEqual([[true]])
    })

    it('leaves a text to the field that it could not write back', () => {
        page('| a | b |\n|---|---|\n| 1 | 2 |')
        const editor = over({ format: 'markdown' })

        expect(onShown).not.toHaveBeenCalled()
        expect(host().childElementCount).toBe(0)
        expect(editor.insert([file('one.png')])).toBe(false)
    })

    it('does not stand twice in a page that came back from the history', () => {
        page('One')
        host().innerHTML = '<div class="fb-editor__area">Earlier</div>'
        over()

        expect(host().querySelectorAll('.fb-editor__area')).toHaveLength(1)
        expect(area().textContent).toBe('One')
    })
})

describe('writing', () => {
    it('goes into the field, which tells of it', () => {
        page()
        over()
        paste('Two *stars*')

        expect(field().value).toBe('Two \\*stars\\*')
        expect(typed.mock.calls).toEqual([['Two \\*stars\\*']])
        expect(onChange).toHaveBeenCalledTimes(1)
    })

    it('shows what somebody else put into the field, and not its own words again', () => {
        page()
        const editor = over()
        paste('Mine')
        const mine = area().firstElementChild
        editor.set('Mine', 'markdown')
        expect(area().firstElementChild).toBe(mine)

        editor.set('A **bold** one', 'markdown')
        expect(area().querySelector('strong')?.textContent).toBe('bold')
        editor.set('', 'plain')
        expect(area().textContent).toBe('')
        expect(area().getAttribute('data-placeholder')).toBe('Write here')
        expect(typed).toHaveBeenCalledTimes(1)
    })

    it('gives the field back for a text it could not write back', () => {
        page()
        const editor = over()
        editor.set('| a |\n|---|\n| 1 |', 'markdown')

        expect(onShown.mock.calls).toEqual([[true], [false]])
        expect(host().childElementCount).toBe(0)
    })

    it('follows what the page says about the field', async () => {
        page()
        over()
        field().readOnly = true
        field().setAttribute('aria-invalid', 'true')
        field().setAttribute('aria-describedby', 'why')
        await turn()

        expect(area().getAttribute('contenteditable')).toBe('false')
        expect(area().getAttribute('aria-invalid')).toBe('true')
        expect(area().getAttribute('aria-describedby')).toBe('why')

        field().readOnly = false
        await turn()
        expect(area().getAttribute('contenteditable')).toBe('true')
    })

    it('takes the focus that is meant for the field', () => {
        page()
        over()
        field().focus()
        expect(document.activeElement).toBe(area())

        area().blur()
        fireEvent.click(screen.getByText('Your reply'))
        expect(document.activeElement).toBe(area())
    })
})

describe('files', () => {
    it('are uploaded after the text has them, an image under the key it has there', async () => {
        page()
        over()
        const event = paste('', [file('one.png'), file('log.txt', 'text/plain')])
        const key = /^!\[one\.png\]\(image:([a-z0-9]{16})\)$/.exec(field().value)?.[1]

        expect(key).toBeDefined()
        expect(images()).toEqual(['blob:one.png'])
        expect(sent).toEqual([])
        await turn()
        expect(sent.map((files) => files.map((one) => [one.file.name, one.key]))).toEqual([[['one.png', key], ['log.txt', undefined]]])
        // The form around it takes files too.
        expect(event.defaultPrevented).toBe(true)
        expect(around).not.toHaveBeenCalled()
    })

    it('are left to the page where a text takes none', () => {
        page()
        over({ onFiles: null })
        paste('', [file('one.png')])

        expect(field().value).toBe('')
        expect(images()).toEqual([])
    })

    it('that were chosen around the text go into it, and a refused one leaves it for good', async () => {
        page('Before')
        const editor = over()
        expect(editor.insert([file('one.png'), file('two.png')])).toBe(true)
        await turn()
        expect(images()).toEqual(['blob:one.png', 'blob:two.png'])

        editor.remove(sent[0]?.[0]?.key as string)
        expect(images()).toEqual(['blob:two.png'])
        expect(field().value).not.toContain('one.png')
        expect(field().value).toContain('two.png')

        fireEvent.keyDown(area(), { key: 'z', ctrlKey: true })
        expect(images()).not.toContain('blob:one.png')
    })

    it('are shown from where they are, for a text that has some already', () => {
        page('![old.png](image:aaaabbbb)')
        over({ format: 'markdown', images: { aaaabbbb: '/files/7' } })

        expect(images()).toEqual(['/files/7'])
    })
})

it('leaves nothing behind', async () => {
    page()
    const editor = over()
    paste('', [file('one.png')])
    editor.destroy()

    expect(host().childElementCount).toBe(0)
    expect(onShown).toHaveBeenLastCalledWith(false)
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:one.png')
    field().focus()
    expect(document.activeElement).toBe(field())
})

it('does not come any more once the page has let go of it', async () => {
    page()
    field().focus()
    over().destroy()
    field().blur()
    await turn(5)

    expect(onShown).not.toHaveBeenCalled()
})
