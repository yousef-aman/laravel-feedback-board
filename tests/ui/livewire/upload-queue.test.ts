/// <reference types="vite/client" />
import { expect, it, vi } from 'vitest'
import partial from '../../../resources/views/partials/upload-queue.blade.php?raw'
import { file } from '../core/fakes'

interface Queue { uploading: number; enqueue: (files: File[]) => void }

/** The members as Alpine sees them, with a Livewire that takes the files and answers when it is told to. */
function start() {
    const sent: string[] = []
    let settle: { finish: () => void; cancelled: () => void } | undefined
    const cancelUpload = vi.fn(() => settle?.cancelled())
    const $wire = {
        upload: (_name: string, one: File, finish: () => void, _error: () => void, _progress: () => void, cancelled: () => void) => {
            sent.push(one.name)
            settle = { finish, cancelled }
        },
        cancelUpload,
    }
    const members = partial.slice(partial.indexOf('--}}') + 4)

    return { queue: new Function('$wire', `return { $wire, ${members} }`)($wire) as Queue, sent, cancelUpload, finish: () => settle?.finish() }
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
