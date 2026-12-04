import { expect, it } from 'vitest';

it('runs with an IndexedDB implementation', () => {
    expect(indexedDB).toBeDefined();
});
