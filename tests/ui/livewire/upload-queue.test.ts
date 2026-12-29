/// <reference types="vite/client" />
import { expect, it, vi } from 'vitest'
import partial from '../../../resources/views/partials/upload-queue.blade.php?raw'
import { file } from '../core/fakes'

interface Text { insert: (files: File[]) => boolean; remove: (key: string) => void }
interface Queue { uploading: number; text: Text | null; add: (files: File[]) => void; enqueue: (files: File[], keys?: string[]) => void }

/** The members as Alpine sees them, with a Livewire that takes the files and answers when it is told to. */
function start() {
    const sent: string[] = []
    const told: unknown[][] = []
    let settle: { finish: () => void; cancelled: () => void } | undefined
    const cancelUpload = vi.fn(() => settle?.cancelled())
    const $wire = {
        fileKeys: [] as (string | null)[],
        $set: (...said: unknown[]) => told.push([...said, sent.length]),
        upload: (_name: string, one: File, finish: () => void, _error: () => void, _progress: () => void, cancelled: () => void) => {
            sent.push(one.name)
            settle = { finish, cancelled }
        },
        cancelUpload,
    }
    const members = partial.slice(partial.indexOf('--}}') + 4)

    return { queue: new Function('$wire', `return { $wire, ${members} }`)($wire) as Queue, $wire, sent, told, cancelUpload, finish: () => settle?.finish() }
}

const settled = () => new Promise((resolve) => setTimeout(resolve))
const ended = (places: unknown[]) => window.dispatchEvent(new CustomEvent('feedback-session-ended', { detail: places }))

it('sends one file after the other', async () => {
    const { queue, sent, finish } = start()
    queue.enqueue([file('a.png'), file('b.png')])
    expect([queue.uploading, sent]).toEqual([2, ['a.png']])

    finish()
    await settled()
    expect([queue.uploading, sent]).toEqual([1, ['a.png', 'b.png']])

    finish()
    await settled()
    expect(queue.uploading).toBe(0)
})

it('tells the server which files were chosen together, before each of them and with no request of its own', async () => {
    const { queue, told, finish } = start()
    queue.enqueue([file('a.png'), file('b.png')])
    queue.enqueue([file('c.png')])
    for (let left = 3; left > 0; left--) {
        finish()
        await settled()
    }

    expect(told.filter(([name]) => name === 'samePick')).toEqual([
        ['samePick', false, false, 0],
        ['samePick', true, false, 1],
        ['samePick', false, false, 2],
    ])
})

it('tells the key of an image that stands in the text, and takes a refused one out of it', async () => {
    const { queue, $wire, told, finish } = start()
    const remove = vi.fn()
    queue.text = { insert: () => true, remove }
    queue.enqueue([file('a.png'), file('b.png'), file('c.txt', 'text/plain')], ['aaaaaaaa', 'bbbbbbbb'])

    $wire.fileKeys = ['aaaaaaaa']
    finish()
    await settled()
    expect(remove).not.toHaveBeenCalled()

    finish()
    await settled()
    expect(remove.mock.calls).toEqual([['bbbbbbbb']])

    finish()
    await settled()
    expect(remove).toHaveBeenCalledTimes(1)
    expect(told.filter(([name]) => name === 'fileKey')).toEqual([
        ['fileKey', 'aaaaaaaa', false, 0],
        ['fileKey', 'bbbbbbbb', false, 1],
        ['fileKey', null, false, 2],
    ])
})

it('puts chosen images into a text that takes them, and any other file beside it', () => {
    const { queue, sent } = start()
    const insert = vi.fn(() => true)
    const [image, log] = [file('a.png'), file('b.txt', 'text/plain')]

    queue.text = { insert, remove: () => undefined }
    queue.add([image, log])
    expect(insert.mock.calls).toEqual([[[image]]])
    // The text sends its images itself.
    expect([queue.uploading, sent]).toEqual([1, ['b.txt']])
})

it('puts images beside a text that takes none, and beside a plain field', () => {
    for (const text of [null, { insert: () => false, remove: () => undefined }]) {
        const { queue, sent } = start()
        queue.text = text
        queue.add([file('a.png')])
        expect([queue.uploading, sent]).toEqual([1, ['a.png']])
    }
})

it('lets go of a file that Livewire never answers for, because the session ended', async () => {
    const { queue, sent, cancelUpload } = start()
    queue.enqueue([file('a.png')])

    ended([])
    await settled()
    expect(queue.uploading).toBe(1)

    ended([document.createElement('template')])
    await settled()
    expect([queue.uploading, sent]).toEqual([0, ['a.png']])

    ended([document.createElement('template')])
    expect(cancelUpload).toHaveBeenCalledTimes(1)
})
