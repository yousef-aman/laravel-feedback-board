import { act, cleanup, createEvent, fireEvent, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { StrictMode, useState } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ReportApiError } from '../../../../ui/core/client'
import { BLANK } from '../../../../ui/core/written'
import type { Written } from '../../../../ui/core/written'
import { Composer } from '../../../../ui/react/parts/Composer'
import type { ComposerProps } from '../../../../ui/react/parts/Composer'
import { errorTexts, file, InScreen, reportsScreenConfig } from '../helpers'

type OnSend = ComposerProps['onSend']

let answer: (error: string | null) => void
let refuse: (error: unknown) => void
const onSend = vi.fn<OnSend>()
const texts: string[] = []

beforeEach(() => {
    texts.length = 0
    onSend.mockReset()
    onSend.mockImplementation(
        () =>
            new Promise((resolve, reject) => {
                answer = resolve
                refuse = reject
            }),
    )
    URL.createObjectURL = vi.fn((picture: File) => `blob:${picture.name}`) as typeof URL.createObjectURL
    URL.revokeObjectURL = vi.fn()
})

afterEach(cleanup)

function Harness({ config = reportsScreenConfig(), start = '', shown = true, ...props }: Partial<ComposerProps> & { config?: ReturnType<typeof reportsScreenConfig>; start?: string; shown?: boolean }) {
    const [written, setWritten] = useState<Written>({ ...BLANK, text: start })

    return (
        <InScreen config={config}>
            {shown && (
                <Composer
                    variant="reporter"
                    label="Your reply"
                    placeholder="Write here"
                    written={written}
                    onWritten={(next) => {
                        texts.push(next.text)
                        setWritten(next)
                    }}
                    onSend={onSend}
                    {...props}
                />
            )}
        </InScreen>
    )
}

const area = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Your reply' })
const sendButton = () => screen.getByRole<HTMLButtonElement>('button', { name: 'Send' })
const form = () => area().closest('form') as HTMLFormElement
const pictures = () => Array.from(document.querySelectorAll('.fb-pending__item img')).map((image) => image.getAttribute('src'))
const type = (text: string) => fireEvent.change(area(), { target: { value: text } })
const choose = (...files: File[]) => fireEvent.change(screen.getByLabelText('Attach an image'), { target: { files } })
const settled = (act_: () => void) =>
    act(async () => {
        act_()
        await Promise.resolve()
    })

describe('sending', () => {
    it('gives the text and the images, then starts empty', async () => {
        render(<Harness />)
        type('Look at this')
        const chosen = [file('a.png'), file('b.png')]
        choose(...chosen)
        expect(pictures()).toEqual(['blob:a.png', 'blob:b.png'])

        fireEvent.click(sendButton())
        expect(onSend.mock.calls[0]?.slice(0, 2)).toEqual([{ ...BLANK, text: 'Look at this' }, chosen.map((image) => ({ file: image }))])
        await settled(() => answer(null))
        expect(area().value).toBe('')
        expect(pictures()).toEqual([])
        expect(errorTexts()).toEqual([])
        expect(sendButton().disabled).toBe(false)
    })

    it('leaves a text that the screen put in while it was sending', async () => {
        const { rerender } = render(<Harness written={{ ...BLANK, text: 'Look at this' }} />)
        fireEvent.click(sendButton())
        rerender(<Harness written={{ ...BLANK, text: 'Another text' }} />)
        await settled(() => answer(null))

        expect(onSend.mock.calls[0]?.[0].text).toBe('Look at this')
        expect(texts).toEqual([])
    })

    it('shows how far the images are, and only with images', async () => {
        render(<Harness start="Only words" />)
        fireEvent.click(sendButton())
        expect(document.querySelector('p.fb-hint')).toBeNull()
        await settled(() => answer('No'))

        choose(file('a.png'))
        fireEvent.click(sendButton())
        expect(document.querySelector('p.fb-hint')?.textContent).toBe('Uploading… 0%')
        act(() => onSend.mock.lastCall?.[2](40))
        expect(document.querySelector('p.fb-hint')?.textContent).toBe('Uploading… 40%')
        await settled(() => answer(null))
        expect(document.querySelector('p.fb-hint')).toBeNull()
    })

    it('waits for what an earlier opening is still sending', () => {
        const { rerender } = render(<Harness start="On its way" locked />)
        expect(area().readOnly).toBe(true)
        expect(sendButton().disabled).toBe(true)
        expect(document.querySelector('p.fb-hint')?.textContent).toBe('Uploading… ')
        choose(file('a.png'))
        fireEvent.submit(form())
        expect(pictures()).toEqual([])
        expect(onSend).not.toHaveBeenCalled()

        rerender(<Harness start="On its way" />)
        expect(area().readOnly).toBe(false)
        expect(document.querySelector('p.fb-hint')).toBeNull()
        fireEvent.submit(form())
        expect(onSend).toHaveBeenCalledTimes(1)
    })

    it.each([
        ['a text from the screen', () => answer('This report changed.'), 'This report changed.'],
        ['a lost connection', () => refuse(new ReportApiError('Lost', 0)), 'This was not saved. Try again.'],
        ['an ended session', () => refuse(new ReportApiError('Unauthenticated', 401)), 'Your session has expired. Reload the page and try again.'],
        ['a refused field', () => refuse(new ReportApiError('Invalid', 422, { body: ['The reply is too long.'] })), 'The reply is too long.'],
    ])('keeps everything after %s', async (_what, fail, text) => {
        render(<Harness start="Kept" />)
        choose(file('a.png'))
        fireEvent.click(sendButton())
        await settled(fail)

        expect(screen.getByRole('alert').textContent).toBe(text)
        expect(area().value).toBe('Kept')
        expect(pictures()).toEqual(['blob:a.png'])

        fireEvent.click(sendButton())
        expect(onSend).toHaveBeenCalledTimes(2)
        expect(onSend.mock.calls[1]?.slice(0, 2)).toEqual(onSend.mock.calls[0]?.slice(0, 2))
        expect(errorTexts()).toEqual([])
    })

    it('never sends twice', async () => {
        render(
            <StrictMode>
                <Harness start="Once" />
            </StrictMode>,
        )
        act(() => {
            for (let i = 0; i < 3; i++) form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
        })
        expect(fireEvent.submit(form())).toBe(false)
        expect(onSend).toHaveBeenCalledTimes(1)
        expect(sendButton().disabled).toBe(true)
        expect(area().readOnly).toBe(true)

        await settled(() => answer(null))
        type('Another one')
        fireEvent.submit(form())
        expect(onSend).toHaveBeenCalledTimes(2)
    })

    it('needs a word or an image', () => {
        render(<Harness start={' \n '} />)
        fireEvent.submit(form())
        expect(screen.getByRole('alert').textContent).toBe('Write a reply or attach an image.')
        expect(onSend).not.toHaveBeenCalled()

        choose(file('a.png'))
        fireEvent.submit(form())
        expect(onSend).toHaveBeenCalledTimes(1)
    })

    it("leaves the screen's text alone when it is gone before the answer", async () => {
        const { rerender } = render(<Harness start="Sent" />)
        fireEvent.submit(form())
        rerender(<Harness shown={false} />)
        await settled(() => answer(null))
        expect(texts).toEqual([])
    })

    it('shows what the screen has to say about a sent comment', () => {
        render(<Harness notice="Some images could not be saved." />)
        expect(errorTexts()).toEqual(['Some images could not be saved.'])
    })
})

describe('images', () => {
    it('refuses by type, size and count, with the texts of the form', () => {
        render(<Harness />)
        choose(file('a.pdf', 'application/pdf'), file('big.png', 'image/png', 1024 * 1024 + 1), file('1.png'), file('2.png'))
        expect(errorTexts()).toEqual(['a.pdf is not an allowed file type.', 'big.png is larger than 1 MB.'])
        expect(pictures()).toHaveLength(2)

        choose(file('3.png'), file('4.png'), file('5.png'), file('6.png'))
        expect(errorTexts()).toEqual(['You can attach up to 5 files.'])
        expect(pictures()).toEqual(['blob:1.png', 'blob:2.png', 'blob:3.png', 'blob:4.png', 'blob:5.png'])
    })

    it('removes one, and lets the same file be chosen again', async () => {
        render(<Harness />)
        await userEvent.upload(screen.getByLabelText('Attach an image'), [file('a.png'), file('b.png')])
        fireEvent.click(screen.getAllByRole('button', { name: 'Remove the image' })[0] as HTMLElement)
        expect(pictures()).toEqual(['blob:b.png'])
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:a.png')
        expect(screen.getByLabelText<HTMLInputElement>('Attach an image').value).toBe('')
    })

    it('takes a pasted screenshot, but leaves pasted text to the browser', () => {
        render(<Harness />)
        const paste = (files: File[], text: string) => {
            const event = createEvent.paste(area(), { clipboardData: { files, items: [], getData: () => text } })
            fireEvent(area(), event)

            return event.defaultPrevented
        }
        expect(paste([file('image.png')], 'cells')).toBe(false)
        expect(pictures()).toEqual([])
        expect(paste([file('image.png')], '')).toBe(true)
        expect(pictures()[0]).toMatch(/^blob:screenshot-\d{8}-\d{6}\.png$/)
    })

    it('takes dropped images', () => {
        render(<Harness />)
        expect(fireEvent.dragEnter(form())).toBe(false)
        expect(fireEvent.dragOver(form())).toBe(false)
        expect(fireEvent.drop(form(), { dataTransfer: { files: [file('a.png')] } })).toBe(false)
        expect(pictures()).toEqual(['blob:a.png'])
    })

    it('takes none while it sends', () => {
        render(<Harness start="On its way" />)
        choose(file('a.png'))
        fireEvent.submit(form())
        choose(file('b.png'))
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Remove the image' }).disabled).toBe(true)
        expect(pictures()).toEqual(['blob:a.png'])
    })

    it('offers nothing of it when images are off', () => {
        render(<Harness config={reportsScreenConfig({ images: null })} start="Words" />)
        expect(screen.queryByLabelText('Attach an image')).toBeNull()
        expect(fireEvent.dragEnter(form())).toBe(true)
        expect(fireEvent.dragOver(form())).toBe(true)
        fireEvent.drop(form(), { dataTransfer: { files: [file('a.png')] } })
        expect(fireEvent.paste(area(), { clipboardData: { files: [file('a.png')], items: [], getData: () => '' } })).toBe(true)
        expect(pictures()).toEqual([])

        fireEvent.submit(form())
        expect(onSend.mock.calls[0]?.[1]).toEqual([])
    })
})

describe('the two kinds', () => {
    /** The order of what is in the form, by class or tag. */
    const outline = (parent: Element): string[] => Array.from(parent.children).map((child) => child.getAttribute('class') ?? child.tagName.toLowerCase())

    it('draws the row of a reporter', () => {
        render(<Harness start="Hi" />)
        expect(outline(form())).toEqual(['fb-reply__row'])
        choose(file('a.png'))
        expect(form().className).toBe('fb-sheet__foot fb-reply')
        expect(outline(form())).toEqual(['fb-pending', 'fb-reply__row'])
        expect(outline(form().querySelector('.fb-reply__row') as Element)).toEqual([
            'fb-icon-btn fb-reply__attach',
            'fb-textarea fb-reply__input',
            'fb-btn fb-btn--primary',
        ])
        expect(area().rows).toBe(2)
        expect(area().dir).toBe('auto')
        expect(area().placeholder).toBe('Write here')
        expect(sendButton().querySelector('svg')).not.toBeNull()
    })

    it('draws the box of a developer, with what the screen puts in it', () => {
        render(<Harness variant="developer" className="fb-dev-composer--internal" controls={<div className="controls" />} hint={<span className="hint" />} />)
        choose(file('a.png'))
        expect(form().className).toBe('fb-dev-composer fb-dev-composer--internal')
        expect(outline(form())).toEqual(['controls', 'fb-textarea', 'fb-pending', 'fb-dev-composer__row'])
        expect(outline(form().querySelector('.fb-dev-composer__row') as Element)).toEqual(['fb-icon-btn fb-reply__attach', 'hint', 'fb-btn fb-btn--primary fb-btn--sm'])
        expect(area().rows).toBe(3)
        expect(sendButton().querySelector('svg')).toBeNull()
    })

    it("lets only the reporter's text area grow and shrink with the text", async () => {
        // In a browser too it is never less than the height that is set.
        const height = vi.spyOn(HTMLTextAreaElement.prototype, 'scrollHeight', 'get').mockImplementation(function (this: HTMLTextAreaElement) {
            return Math.max(this.value.split('\n').length * 30, Number.parseInt(this.style.height) || 0)
        })
        const { unmount } = render(<Harness />)
        expect(area().style.height).toBe('')
        type('One\nTwo\nThree\nFour')
        expect(area().style.height).toBe('120px')
        type('One\nTwo')
        expect(area().style.height).toBe('60px')
        fireEvent.submit(form())
        await settled(() => answer(null))
        expect(area().style.height).toBe('')

        unmount()
        render(<Harness variant="developer" start={'One\nTwo'} />)
        expect(area().style.height).toBe('')
        height.mockRestore()
    })
})
