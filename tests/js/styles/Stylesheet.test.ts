/**
 * @vitest-environment node
 */
import { describe, expect, it } from 'vitest';
import { compile } from 'sass';
import { fileURLToPath } from 'node:url';

describe('app stylesheet', () => {
    it('compiles without errors', () => {
        const entry = fileURLToPath(new URL('../../../resources/scss/app.scss', import.meta.url));

        expect(() => compile(entry)).not.toThrow();
    });
});
