// Builds resources/dist/{button,form,screens,editor}.js from ui. With --check it writes nothing and
// fails when the committed files are not what the sources give.

import { readFile, readdir, writeFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import { gzipSync } from 'node:zlib'
import { build } from 'vite'

const root = fileURLToPath(new URL('..', import.meta.url))
const files = [
    { name: 'button', entry: 'ui/elements/button.ts', limit: 5 },
    { name: 'form', entry: 'ui/elements/form.tsx', limit: 95 },
    { name: 'screens', entry: 'ui/elements/screens.tsx', limit: 150 },
    { name: 'editor', entry: 'ui/editor/index.ts', limit: 95 },
]

// Vite takes the value of the shell otherwise, and the files would hold React's development build.
process.env.NODE_ENV = 'production'

async function bundle({ name, entry }) {
    const { output } = await build({
        root,
        configFile: false,
        envDir: false,
        publicDir: false,
        logLevel: 'warn',
        build: {
            write: false,
            // Spelled out, so that a new Vite does not move it: the browsers of the last three years.
            target: ['chrome111', 'edge111', 'firefox114', 'safari16.4'],
            minify: true,
            modulePreload: false,
            rolldownOptions: {
                input: { [name]: `${root}${entry}` },
                preserveEntrySignatures: 'strict',
                output: { format: 'es', entryFileNames: '[name].js', codeSplitting: false, comments: false },
            },
        },
    })
    if (output.length !== 1) throw new Error(`${name}.js is not complete on its own: ${output.map((part) => part.fileName).join(', ')}`)

    return `${await notice(output[0].moduleIds)}${output[0].code}`
}

/** The licences of the packages inside, each text once. */
async function notice(modules) {
    const folders = new Set(modules.map((id) => /^\0?(.*\/node_modules\/(?:@[^/]+\/)?[^/]+)\//.exec(id)?.[1]).filter(Boolean))
    const licences = new Map()
    for (const folder of [...folders].sort()) {
        const { name, version } = JSON.parse(await readFile(`${folder}/package.json`, 'utf8'))
        const file = (await readdir(folder)).find((entry) => /^licen[cs]e/i.test(entry))
        if (file === undefined) throw new Error(`${name} has no licence file to pass on.`)
        const text = (await readFile(`${folder}/${file}`, 'utf8')).trim()
        licences.set(text, [...(licences.get(text) ?? []), `${name} ${version}`])
    }

    return [...licences].map(([text, packages]) => `/*!\n${packages.join(', ')}\n\n${text}\n*/\n`).join('')
}

const check = process.argv.includes('--check')
const problems = []
const built = []
for (const file of files) {
    const code = await bundle(file)
    const size = gzipSync(code).length / 1024
    console.log(`${file.name}.js ${size.toFixed(1)} KB compressed, at most ${file.limit} KB`)
    if (size > file.limit) problems.push(`${file.name}.js is too large.`)
    built.push({ path: `${root}resources/dist/${file.name}.js`, name: file.name, code })
}

if (check) {
    for (const { path, name, code } of built) {
        const committed = await readFile(path, 'utf8').catch(() => '')
        if (committed !== code) problems.push(`resources/dist/${name}.js is not built from these sources. Run npm run build and commit the result.`)
    }
} else if (problems.length === 0) {
    for (const { path, code } of built) await writeFile(path, code)
}

for (const problem of problems) console.error(problem)
process.exitCode = problems.length === 0 ? 0 : 1
