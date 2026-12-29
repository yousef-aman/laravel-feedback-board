import { checkFile, megabytes } from '../../core'
import { useScreen } from '../ScreenRoot'

/** Which of the chosen images may be added to those there are already, and why the others may not. */
export function useImageCheck(): (chosen: readonly File[], already: number) => { accepted: readonly File[]; problems: readonly string[] } {
    const { config, t } = useScreen()
    const { images } = config

    return (chosen, already) => {
        const accepted: File[] = []
        const problems: string[] = []
        if (images === null) return { accepted, problems }

        let full = false
        for (const file of chosen) {
            const problem = checkFile(file, images)
            if (problem === 'type') problems.push(t('form.file_type_not_allowed', { name: file.name }))
            else if (problem === 'too_large') problems.push(t('form.file_too_large', { name: file.name, size: megabytes(images.max_kb) }))
            else if (already + accepted.length >= images.max_files) full = true
            else accepted.push(file)
        }
        if (full) problems.push(t('form.max_files_reached', { count: images.max_files }))

        return { accepted, problems }
    }
}
