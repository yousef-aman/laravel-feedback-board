import { createEvent, fireEvent, screen } from '@testing-library/dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Editor, EditorOptions, EditorStrings } from '../../../ui/core/editor'
import { mountEditor } from '../../../ui/editor'
import reportsScreen from '../../contract/reports-screen.json'

const strings = reportsScreen.editor.strings as EditorStrings
let editor: Editor
let text: string

beforeEach(() => {
    Range.prototype.getClientRects = () => [] as unknown as DOMRectList
    Range.prototype.getBoundingClientRect = () => new DOMRect()
    document.elementFromPoint = () => null
})

afterEach(() => {
    vi.unstubAllGlobals()
    editor.destroy()
    document.body.replaceChildren()
})

function draw(options: Partial<EditorOptions> = {}): void {
    text = options.text ?? ''
    const host = document.body.appendChild(document.createElement('form'))
    const made = mountEditor(host, { text, format: 'markdown', dir: 'ltr', strings, imageUrl: () => 'blob:1', onFiles: () => [], onChange: (next) => (text = next), label: 'Details', ...options })
    if (made === null) throw new Error('Not a text of the editor')
    editor = made
}

const area = () => screen.getByRole('textbox', { name: 'Details' })
const button = (name: string) => screen.getByRole<HTMLButtonElement>('button', { name })
const address = () => screen.getByRole<HTMLInputElement>('textbox', { name: 'Address of the link' })
const pressed = (name: string) => button(name).getAttribute('aria-pressed')
const names = () => Array.from(document.querySelectorAll('.fb-editor__bar button')).map((one) => one.getAttribute('aria-label'))

function paste(plain: string, html = '', ...types: string[]): void {
    fireEvent(area(), createEvent.paste(area(), { clipboardData: { getData: (type: string) => ({ 'text/plain': plain, 'text/html': html })[type] ?? '', files: [], items: [], types } }))
}

describe('the buttons', () => {
    it('are a toolbar with one stop for Tab, and arrows between them', () => {
        draw({ pickImages: true })
        expect(screen.getByRole('toolbar', { name: 'Formatting' })).toBeTruthy()
        expect(names()).toEqual(['Bold', 'Italic', 'Heading', 'Numbered list', 'Bulleted list', 'Link', 'Attach an image'])
        const stops = () => Array.from(document.querySelectorAll('.fb-editor__bar [tabindex="0"]')).map((one) => one.getAttribute('aria-label'))
        expect(stops()).toEqual(['Bold'])

        button('Bold').focus()
        for (const [key, name] of [['ArrowRight', 'Italic'], ['ArrowLeft', 'Bold'], ['ArrowLeft', 'Attach an image'], ['ArrowRight', 'Bold'], ['End', 'Attach an image'], ['Home', 'Bold']] as const) {
            fireEvent.keyDown(document.activeElement as Element, { key })
            expect(document.activeElement).toBe(button(name))
            expect(stops()).toEqual([name])
        }
    })

    it('come after the text for Tab, so what is typed after the field before goes into it', () => {
        draw()
        expect(area().compareDocumentPosition(button('Bold')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    })

    it('follow the reading direction', () => {
        draw({ dir: 'rtl' })
        button('Bold').focus()
        fireEvent.keyDown(button('Bold'), { key: 'ArrowLeft' })
        expect(document.activeElement).toBe(button('Italic'))
        expect(screen.queryByRole('button', { name: 'Attach an image' })).toBeNull()
    })

    it('say what is on where the cursor is', () => {
        draw({ text: '1. **One**' })
        expect(['Bold', 'Italic', 'Heading', 'Numbered list', 'Bulleted list'].map(pressed)).toEqual(['true', 'false', 'false', 'true', 'false'])
        fireEvent.click(button('Bulleted list'))
        expect(['Numbered list', 'Bulleted list'].map(pressed)).toEqual(['false', 'true'])
        expect(text).toBe('- **One**')
        expect(document.activeElement).toBe(area())
    })

    it('do not send the form, and take no selection away', () => {
        draw()
        expect(Array.from(document.querySelectorAll('button')).map((one) => one.type)).not.toContain('submit')
        expect(fireEvent.mouseDown(button('Bold'))).toBe(false)
    })

    it('do nothing while the text is locked', () => {
        draw({ text: 'One' })
        editor.lock(true)
        fireEvent.click(button('Heading'))
        expect(text).toBe('One')
        editor.lock(false)
        fireEvent.click(button('Heading'))
        expect(text).toBe('### One')
    })

    it('stand where the screen wants them', () => {
        const bar = document.body.appendChild(document.createElement('div'))
        draw({ bar })
        expect(bar.querySelector('.fb-editor__bar')).not.toBeNull()
        expect(document.querySelectorAll('.fb-editor__bar')).toHaveLength(1)
        editor.destroy()
        expect(bar.childElementCount).toBe(0)
    })
})

describe('a link', () => {
    it('is asked for in a row below the buttons', () => {
        draw({ text: 'See ', format: 'plain' })
        expect(document.querySelector<HTMLElement>('.fb-editor__link')?.hidden).toBe(true)
        fireEvent.click(button('Link'))
        expect(button('Link').getAttribute('aria-expanded')).toBe('true')
        expect(document.activeElement).toBe(address())
        expect(screen.queryByRole('button', { name: 'Remove the link' })).toBeNull()

        address().value = 'a.co/help'
        expect(fireEvent.keyDown(address(), { key: 'Enter' })).toBe(false)
        expect(text).toBe('See https://a.co/help')
        expect(document.activeElement).toBe(area())
        expect(button('Link').getAttribute('aria-expanded')).toBe('false')
    })

    it('can be changed and removed', () => {
        draw({ text: '[here](https://a.co/)' })
        expect(pressed('Link')).toBe('true')
        fireEvent.click(button('Link'))
        expect(address().value).toBe('https://a.co/')
        address().value = 'javascript:alert(1)'
        fireEvent.click(button('Save'))
        expect(address().getAttribute('aria-invalid')).toBe('true')
        expect(text).toBe('[here](https://a.co/)')

        address().value = 'https://b.co/'
        fireEvent.click(button('Save'))
        expect(text).toBe('[here](https://b.co/)')
        fireEvent.click(button('Link'))
        fireEvent.click(button('Remove the link'))
        expect(text).toBe('here')
    })

    it('closes with Escape, which goes no further', () => {
        const outside = vi.fn()
        document.addEventListener('keydown', outside)
        draw()
        fireEvent.click(button('Link'))
        fireEvent.keyDown(address(), { key: 'Escape' })
        expect(document.querySelector<HTMLElement>('.fb-editor__link')?.hidden).toBe(true)
        expect(outside).not.toHaveBeenCalled()
        document.removeEventListener('keydown', outside)
    })
})

describe('what is pasted', () => {
    it('keeps the formats a text can have, and nothing else', () => {
        draw()
        paste('x', '<h2 style="color:red">Steps</h2><ol><li>Open <b>Cart</b></li><li><a href="javascript:x()">Pay</a></li></ol><table><tr><td>Cell</td></tr></table><img src="https://a.co/x.png" alt="remote">')
        expect(text.replace(/\s+$/, '')).toBe('## Steps\n\n1. Open **Cart**\n2. Pay\n\nCell')
    })

    it('gives every row of a table its line', () => {
        draw()
        paste('x', '<table><tbody>\n <tr>\n  <td>Name</td>\n  <td><b>Age</b></td>\n </tr>\n <tr><td><p><span>Ahmed</span></p></td><td>30</td></tr><tr><td></td><td></td></tr></tbody></table><p>After</p>')
        expect(text.trimEnd()).toBe('Name | **Age**\nAhmed | 30\n\nAfter')
    })

    it('keeps the lines of code from an editor as they stand', () => {
        vi.stubGlobal('ClipboardEvent', class extends Event { clipboardData = null })
        draw()
        paste('if (a) {\n    b()\n}', '<div style="font-family:monospace;white-space:pre;"><div>if (a) {</div><div>    b()</div><div>}</div></div>', 'vscode-editor-data')
        expect(text).toBe('if (a) {\n\u00a0\u00a0\u00a0 b()\n}')
    })

    it('is a text with its signs when it is a plain one', () => {
        draw()
        paste('# not a title\n\n**stars**')
        expect(text).toBe('\\# not a title\n\n\\*\\*stars\\*\\*')
    })
})

it('gives every line the direction of its first letter', () => {
    draw({ text: 'Hello\n\nمرحبا Hello\n\n- واحد\n\n123' })
    expect(Array.from(area().children).map((line) => line.getAttribute('dir') ?? line.firstElementChild?.getAttribute('dir') ?? null)).toEqual(['ltr', 'rtl', 'rtl', null])
})

it('takes several lines from a phone\'s keyboard like pasted ones', () => {
    vi.stubGlobal('ClipboardEvent', class extends Event { clipboardData = null })
    draw()
    const event = new InputEvent('beforeinput', { inputType: 'insertText', data: 'One\nTwo', bubbles: true, cancelable: true })
    fireEvent(area(), event)

    expect(event.defaultPrevented).toBe(true)
    expect(text).toBe('One\nTwo')

    const word = new InputEvent('beforeinput', { inputType: 'insertText', data: 'One', bubbles: true, cancelable: true })
    fireEvent(area(), word)
    expect(word.defaultPrevented).toBe(false)
})
