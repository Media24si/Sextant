import { describe, expect, it } from 'vite-plus/test';
import { formatBytes } from '@/lib/bytes';

describe('formatBytes', () => {
    it.each([
        [0, '0 B'],
        [512, '512 B'],
        [1536, '1.5 KB'],
        [80 * 1024 ** 3, '80 GB'],
        [3.14 * 1024 ** 3, '3.1 GB'],
        [8_323_567_616, '7.8 GB'],
        [2 * 1024 ** 4, '2 TB'],
    ])('writes %d bytes as %s', (bytes, expected) => {
        expect(formatBytes(bytes)).toBe(expected);
    });
});
