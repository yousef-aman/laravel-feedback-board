const IMAGE_EXTENSIONS: Readonly<Record<string, string>> = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/gif': 'gif', 'image/webp': 'webp' }
const GENERIC_NAMES: readonly string[] = ['', 'image.png', 'image.jpg', 'image.jpeg', 'image.gif', 'image.webp']

export function fill(template: string, values: Readonly<Record<string, string | number>>): string {
    return template.replace(/:(\w+)/g, (match, key: string) => (Object.prototype.hasOwnProperty.call(values, key) ? String(values[key]) : match))
}

export function checkFile(file: File, limits: { max_kb: number; extensions: readonly string[] }): 'type' | 'too_large' | null {
    const dot = file.name.lastIndexOf('.')
    const extension = dot === -1 ? '' : file.name.slice(dot + 1).toLowerCase()
    if (extension === '' || !limits.extensions.some((allowed) => allowed.toLowerCase() === extension)) return 'type'

    return file.size > limits.max_kb * 1024 ? 'too_large' : null
}

export function megabytes(kb: number): string {
    return (kb / 1024).toFixed(1).replace(/\.0$/, '')
}

export function humanSize(bytes: number, strings: { size_kb: string; size_mb: string }): string {
    const kb = Math.max(1, Math.round(bytes / 1024))

    return kb < 1024 ? fill(strings.size_kb, { size: kb }) : fill(strings.size_mb, { size: megabytes(kb) })
}

export function isImage(file: File): boolean {
    return Object.prototype.hasOwnProperty.call(IMAGE_EXTENSIONS, file.type)
}

function stamp(now: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0')

    return `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}-${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`
}

export function namePasted(files: readonly File[], now: Date): File[] {
    const used = new Map<string, number>()

    return files.map((file) => {
        const extension = IMAGE_EXTENSIONS[file.type]
        if (extension === undefined || !GENERIC_NAMES.includes(file.name)) return file

        const name = `screenshot-${stamp(now)}.${extension}`
        const count = (used.get(name) ?? 0) + 1
        used.set(name, count)
        if (count === 1) return new File([file], name, { type: file.type })

        const dot = name.lastIndexOf('.')
        return new File([file], `${name.slice(0, dot)}-${count}${name.slice(dot)}`, { type: file.type })
    })
}

export function pastedFiles(data: DataTransfer | null, target: EventTarget | null, now: Date): File[] | null {
    if (data === null) return null

    let files = Array.from(data.files)
    if (files.length === 0) {
        files = Array.from(data.items)
            .filter((item) => item.kind === 'file')
            .map((item) => item.getAsFile())
            .filter((file): file is File => file !== null)
    }
    if (files.length === 0) return null

    // Office and spreadsheet copies carry a picture next to their text: in a text field the text wins.
    const tag = target instanceof Element ? target.tagName : ''
    if ((tag === 'INPUT' || tag === 'TEXTAREA') && data.getData('text/plain') !== '') return null

    return namePasted(files, now)
}
