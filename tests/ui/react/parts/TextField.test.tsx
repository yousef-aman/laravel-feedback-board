import { act, cleanup, createEvent, fireEvent, render, screen } from '@testing-library/react'
import { createRef, useState } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { EditorConfig } from '../../../../ui/core/editor'
import type { Attachment } from '../../../../ui/core/contract'
import { BLANK, imagesIn } from '../../../../ui/core/written'
import type { Written } from '../../../../ui/core/written'
import { mountEditor } from '../../../../ui/editor'
import { TextField } from '../../../../ui/react/parts/TextField'
import type { TextFieldHandle } from '../../../../ui/react/parts/TextField'
import reportsScreen from '../../../contract/reports-screen.json'
import { file } from '../helpers'

// The loader takes an address; this one gives the editor of the sources.
const EDITOR = 'data:text/javascript,export const mountEditor = globalThis.mountEditor//'
const { strings } = reportsScreen.editor as EditorConfig
let written: Written
let count = 0

beforeEach(() => {
    written = BLANK
    vi.stubGlobal('mountEditor', mountEditor)
    URL.createObjectURL = vi.fn((picture: File) => `blob:${picture.name}`) as typeof URL.createObjectURL
    URL.revokeObjectURL = vi.fn()
    // The browser of the tests draws nothing, so it has no places.
    Range.prototype.getClientRects = () => [] as unknown as DOMRectList
    Range.prototype.getBoundingClientRect = () => new DOMRect()
    document.elementFromPoint = () => null
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

type Props = Partial<Parameters<typeof TextField>[0]>

function Field({ start = BLANK, ...props }: Props & { start?: Written }) {
    const [value, setValue] = useState(start)
    written = props.value ?? value

    return <TextField editor={{ url: EDITOR, strings }} dir="ltr" value={value} onChange={setValue} onFiles={(files) => files} label="Details" placeholder="Write here" {...props} />
}

/** Every test loads the editor as if it was the first one. */
const fresh = (): EditorConfig => ({ url: `${EDITOR}${++count}`, strings })
const plain = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Details' })
const rich = () => document.querySelector<HTMLElement>('.fb-editor__area') as HTMLElement
const appeared = () => vi.waitFor(() => expect(rich()).not.toBeNull())
const button = (name: string) => screen.getByRole<HTMLButtonElement>('button', { name })
const images = () => Array.from(document.querySelectorAll('.fb-editor__image img')).map((image) => image.getAttribute('src'))

function paste(text: string, files: File[] = []): boolean {
    const event = createEvent.paste(rich(), { clipboardData: { getData: (type: string) => (type === 'text/plain' ? text : ''), files, items: [], types: [] } })

    return !fireEvent(rich(), event)
}

async function draw(props: Props & { start?: Written } = {}): Promise<ReturnType<typeof render>> {
    const drawn = render(<Field {...props} />)
    await appeared()

    return drawn
}

it('has the typed text before anything else can be pressed', async () => {
    await draw()
    // As in a browser: the letters come into the page first, and outside React's events.
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', false)
    rich().querySelector('p')?.append('Typed fast')
    await Promise.resolve()

    expect(written.text).toBe('Typed fast')
})

describe('loading the editor', () => {
    it('is a plain field until it is there', async () => {
        render(<Field editor={fresh()} />)
        expect(plain().tagName).toBe('TEXTAREA')
        await appeared()

        expect(document.querySelector('textarea')).toBeNull()
        expect(rich().getAttribute('aria-label')).toBe('Details')
        expect(rich().getAttribute('data-placeholder')).toBe('Write here')
    })

    it('waits until somebody who writes has left the field', async () => {
        const editor = fresh()
        render(<Field editor={editor} />)
        plain().focus()
        fireEvent.change(plain(), { target: { value: 'Two *stars*' } })
        await act(async () => new Promise((resolve) => setTimeout(resolve, 300)))
        expect(rich()).toBeNull()

        act(() => plain().blur())
        await appeared()
        expect(rich().textContent).toBe('Two *stars*')
        expect(written).toEqual({ ...BLANK, text: 'Two *stars*' })
    })

    it('waits for the end of the press that left the field, or a button would move away under it', async () => {
        render(<Field editor={fresh()} />)
        plain().focus()
        await act(async () => new Promise((resolve) => setTimeout(resolve, 300)))

        fireEvent.pointerDown(document.body)
        act(() => plain().blur())
        await act(async () => new Promise((resolve) => setTimeout(resolve, 50)))
        expect(rich()).toBeNull()

        fireEvent.pointerUp(document.body)
        expect(rich()).toBeNull()
        await appeared()
    })

    it('stays plain without an editor, and when it cannot be loaded', async () => {
        const { unmount } = render(<Field editor={null} />)
        expect(plain().tagName).toBe('TEXTAREA')
        unmount()

        render(<Field editor={{ url: 'data:text/javascript,throw new Error()', strings }} />)
        await act(async () => new Promise((resolve) => setTimeout(resolve, 300)))
        expect(plain().tagName).toBe('TEXTAREA')
        expect(plain().readOnly).toBe(false)
    })

    it('lets nobody change a formatted text in the plain field before', async () => {
        render(<Field editor={fresh()} start={{ ...BLANK, text: '**Bold**', format: 'markdown' }} />)
        expect(plain().readOnly).toBe(true)
        await appeared()
        expect(rich().querySelector('strong')?.textContent).toBe('Bold')
    })
})

describe('writing', () => {
    it('gives markdown, and a plain text only as long as nothing was changed', async () => {
        await draw({ start: { ...BLANK, text: 'First\nSecond' } })
        expect(written.format).toBe('plain')
        paste(' _third_')

        expect(written.format).toBe('markdown')
        expect(written.text).toBe('First\nSecond \\_third\\_')
    })

    it('shows a text that comes from elsewhere', async () => {
        const { rerender } = await draw({ value: { ...BLANK, text: 'One' } })
        rerender(<Field value={{ ...BLANK, text: 'Two **bold**', format: 'markdown' }} />)
        expect(rich().querySelector('strong')?.textContent).toBe('bold')
        rerender(<Field value={BLANK} />)
        expect(rich().textContent).toBe('')
    })

    it('tells what is wrong with it, and is locked while it is sent', async () => {
        const { rerender } = await draw()
        rerender(<Field readOnly invalid describedBy="why" />)

        expect(rich().getAttribute('aria-invalid')).toBe('true')
        expect(rich().getAttribute('aria-describedby')).toBe('why')
        expect(rich().getAttribute('contenteditable')).toBe('false')
        expect(button('Bold').disabled).toBe(true)
    })
})

describe('images', () => {
    it('stand in the text, and go with it by their keys', async () => {
        await draw()
        paste('Before')
        paste('', [file('one.png')])
        paste('After')

        const [image] = written.images
        expect(written.text).toBe(`Before\n\n![one.png](image:${image?.key})\n\nAfter`)
        expect(image?.key).toMatch(/^[a-z0-9]{16}$/)
        expect(images()).toEqual(['blob:one.png'])
        expect(imagesIn(written).map((one) => one.file.name)).toEqual(['one.png'])
    })

    it('go when they are removed, and their addresses with the field', async () => {
        const { unmount } = await draw()
        paste('', [file('one.png'), file('two.png')])
        fireEvent.click(screen.getAllByRole('button', { name: 'Remove the image' })[0] as HTMLElement)

        expect(images()).toEqual(['blob:two.png'])
        expect(imagesIn(written).map((one) => one.file.name)).toEqual(['two.png'])
        unmount()
        expect(vi.mocked(URL.revokeObjectURL).mock.calls.flat().sort()).toEqual(['blob:one.png', 'blob:two.png'])
    })

    it('come from the server when they are there', async () => {
        const saved: Attachment = { id: 1, name: 'cart.png', url: '/files/1', image: true, size: 1, key: 'cartpicture', created_at: null }
        await draw({ files: [saved], start: { ...BLANK, text: '![cart](image:cartpicture)\n\n![gone](image:gonepicture)', format: 'markdown' } })

        expect(images()).toEqual(['/files/1'])
        expect(Array.from(rich().querySelectorAll('.fb-editor__image')).map((figure) => figure.textContent)).toEqual(['', 'gone'])
    })

    it('are only those the screen takes', async () => {
        const onFiles = vi.fn((files: readonly File[]) => files.slice(0, 1))
        await draw({ onFiles })
        paste('', [file('one.png'), file('two.png')])

        expect(onFiles.mock.calls[0]?.[0].map((one) => one.name)).toEqual(['one.png', 'two.png'])
        expect(images()).toEqual(['blob:one.png'])
    })

    it('are put in from outside, which a plain field refuses', async () => {
        const control = createRef<TextFieldHandle>()
        const { unmount } = await draw({ control })
        act(() => expect(control.current?.insert([file('one.png')])).toBe(true))
        expect(images()).toEqual(['blob:one.png'])
        unmount()

        render(<Field editor={null} control={control} />)
        expect(control.current?.insert([file('one.png')])).toBe(false)
    })
})
