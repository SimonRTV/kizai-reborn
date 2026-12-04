/**
 * Largest image the server accepts as evidence (`config('media.max_image_pixels')`).
 *
 * Phone cameras commonly shoot slightly more (4032 × 3024 ≈ 12.2 MP), so larger photos are scaled down
 * in the browser before the multipart form is submitted instead of being rejected by the server.
 */
export const maxEvidencePixels = 12_000_000;

/**
 * Whether a condition report needs an evidence photo — the server rule (`ConditionReportService::needsPhoto`).
 *
 * A photo documents a newly reported condition. An unchanged, already recorded condition needs none,
 * and a missing item cannot be photographed: its note is the report (and it needs no location).
 */
export function needsEvidencePhoto(
    reported: string | undefined,
    recorded: string,
): boolean {
    return (
        reported !== undefined &&
        reported !== recorded &&
        reported !== 'missing'
    );
}

const resizableTypes = ['image/jpeg', 'image/png', 'image/webp'];

/**
 * Replace the selected files of an evidence input with copies that fit the server pixel limit.
 *
 * Files that already fit, non-images and browsers without `createImageBitmap`/`DataTransfer` are left untouched
 * (the server validation still applies).
 */
export async function fitEvidencePhotos(
    input: HTMLInputElement,
): Promise<void> {
    const files = Array.from(input.files ?? []);

    if (
        files.length === 0 ||
        typeof DataTransfer === 'undefined' ||
        typeof createImageBitmap === 'undefined'
    ) {
        return;
    }

    const fittedFiles = await Promise.all(files.map(fitEvidencePhoto));

    if (fittedFiles.every((file, index) => file === files[index])) {
        return;
    }

    const transfer = new DataTransfer();
    fittedFiles.forEach((file) => transfer.items.add(file));
    input.files = transfer.files;
}

async function fitEvidencePhoto(file: File): Promise<File> {
    if (!resizableTypes.includes(file.type)) {
        return file;
    }

    let bitmap: ImageBitmap;

    try {
        bitmap = await createImageBitmap(file);
    } catch {
        return file;
    }

    try {
        const pixels = bitmap.width * bitmap.height;

        if (pixels <= maxEvidencePixels) {
            return file;
        }

        const scale = Math.sqrt((maxEvidencePixels * 0.95) / pixels);
        const width = Math.max(1, Math.floor(bitmap.width * scale));
        const height = Math.max(1, Math.floor(bitmap.height * scale));
        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const context = canvas.getContext('2d');

        if (!context) {
            return file;
        }

        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, width, height);
        context.drawImage(bitmap, 0, 0, width, height);

        const blob = await new Promise<Blob | null>((resolve) =>
            canvas.toBlob(resolve, 'image/jpeg', 0.9),
        );

        if (!blob) {
            return file;
        }

        const baseName = file.name.replace(/\.[^.]+$/, '') || 'preuve';

        return new File([blob], `${baseName}.jpg`, {
            type: 'image/jpeg',
            lastModified: file.lastModified,
        });
    } finally {
        bitmap.close();
    }
}
