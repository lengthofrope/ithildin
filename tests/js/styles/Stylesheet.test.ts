/**
 * @vitest-environment node
 */
import { describe, expect, it } from 'vitest';
import { compile } from 'sass';

describe('app stylesheet', () => {
    it('compiles without errors', () => {
        expect(() => compile('resources/scss/app.scss')).not.toThrow();
    });
});
