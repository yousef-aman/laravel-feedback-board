import { useEffect, useState } from 'react'
import { isImage } from '../core'
import type { IconName } from '../core'
import { Icon } from './Icon'

/** The picture of a chosen file, or an icon for one that cannot be shown. */
export function FilePreview({ file, icon }: { file: File; icon: IconName }) {
    const [preview, setPreview] = useState<string | null>(null)
    const [broken, setBroken] = useState(false)

    useEffect(() => {
        if (!isImage(file)) return undefined
        const url = URL.createObjectURL(file)
        setPreview(url)

        return () => URL.revokeObjectURL(url)
    }, [file])

    return preview !== null && !broken ? <img src={preview} alt="" onError={() => setBroken(true)} /> : <Icon name={icon} />
}
