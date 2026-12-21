import { describe, expect, it, vi } from 'vitest';
import { browserTabLocks } from './tab-locks';

/** The one browser's lock manager, as every tab of it sees it. */
function lockManager(): LockManager {
    const held = new Set<string>(['someone-elses']);

    return {
        request: async (
            name: string,
            _options: LockOptions,
            callback: LockGrantedCallback<unknown>,
        ) => {
            if (held.has(name)) {
                return callback(null);
            }

            held.add(name);

            try {
                return await callback({ name, mode: 'exclusive' });
            } finally {
                held.delete(name);
            }
        },
        query: () =>
            Promise.resolve({
                held: [...held].map((name) => ({ name })),
                pending: [],
            }),
    } as unknown as LockManager;
}

describe('one tab for each upload', () => {
    it('keeps an upload to the tab that took it until it lets go', async () => {
        const manager = lockManager();
        const [here, there] = [
            browserTabLocks(manager)!,
            browserTabLocks(manager)!,
        ];
        const release = await here.acquire('u1');

        expect(release).toBeTypeOf('function');
        expect(await there.acquire('u1')).toBeNull();
        expect(await there.held()).toEqual(new Set(['u1']));

        release!();
        await vi.waitFor(async () =>
            expect(await there.held()).toEqual(new Set()),
        );
        expect(await there.acquire('u1')).toBeTypeOf('function');
    });

    it('goes on without a lock when the browser refuses them, and has none where there are none', async () => {
        const refusing = {
            request: () => Promise.reject(new DOMException('Refused')),
        } as unknown as LockManager;

        expect(await browserTabLocks(refusing)!.acquire('u1')).toBeTypeOf(
            'function',
        );
        expect(browserTabLocks(undefined)).toBeNull();
    });
});
