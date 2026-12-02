const UNITS = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

/**
 * Bytes in binary units with at most one decimal, as Sextant's messages
 * write them (Laravel's Number::fileSize): "80 GB", "2.9 GB", "512 MB".
 */
export function formatBytes(bytes: number): string {
    let value = Math.max(0, bytes);
    let unit = 0;

    while (value >= 1024 && unit < UNITS.length - 1) {
        value /= 1024;
        unit++;
    }

    return `${Number(value.toFixed(1))} ${UNITS[unit]}`;
}
