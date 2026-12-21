import { Buffer } from 'node:buffer';
import { createHash } from 'node:crypto';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect } from '@playwright/test';

const MEBIBYTE = 1024 * 1024;
const PART_BYTES = 5 * MEBIBYTE;
const NAME = 'synthetic-video.mov';

/** Five whole parts and a short one of made-up bytes; `seed` makes another file of the same size. */
function syntheticFile(seed) {
    const bytes = Buffer.alloc(PART_BYTES * 5 + MEBIBYTE);

    for (let index = 0; index < bytes.length; index += 4) {
        bytes.writeUInt32LE(Math.imul(index + seed, 2654435761) >>> 0, index);
    }

    return { name: NAME, mimeType: 'video/quicktime', buffer: bytes };
}

const sha256 = (bytes) => createHash('sha256').update(bytes).digest('hex');

/**
 * Uploads a file in parts through the real page, reloads in the middle of it,
 * and resumes: a different file of the same name is refused with nothing
 * sent, and the same file finishes with no part sent twice.
 */
export async function checkResumedUpload({
    browser,
    headers,
    origin,
    fixture,
    storage,
    screenshot,
}) {
    const context = await browser.newContext({
        viewport: { width: 1440, height: 1080 },
        extraHTTPHeaders: headers,
        reducedMotion: 'reduce',
    });
    const page = await context.newPage();
    const partOf = (url) => Number(new URL(url).searchParams.get('part'));
    const stored = [];
    const writes = [];
    let workers = 0;
    page.on('worker', () => (workers += 1));
    page.on('request', (request) => {
        if (request.method() !== 'GET') {
            writes.push(`${request.method()} ${request.url()}`);
        }
    });
    page.on('response', (response) => {
        if (response.request().method() === 'PUT' && response.ok()) {
            stored.push(partOf(response.url()));
        }
    });

    // Parts 1 and 2 arrive; the others are still on their way when the page goes.
    let interrupting = true;
    await page.route('**/request-files/transfer/part?*', async (route) => {
        if (!interrupting || partOf(route.request().url()) <= 2) {
            await route.continue();
        }
    });
    page.on('dialog', (dialog) => dialog.accept());

    const file = syntheticFile(1);
    await page.goto(origin + fixture.portal_resume);
    await page.getByTestId('choose-files').setInputFiles(file);
    await expect
        .poll(() => [...stored].sort((a, b) => a - b), { timeout: 30000 })
        .toEqual([1, 2]);
    await page.reload();
    interrupting = false;

    const unfinished = page.getByRole('region', { name: 'Unfinished uploads' });
    await expect(unfinished).toContainText(NAME);
    await screenshot(page, 'resume-offered');
    const resumeWith = async (picked) => {
        const chooser = page.waitForEvent('filechooser');
        await page.getByRole('button', { name: `Resume ${NAME}` }).click();
        await (await chooser).setFiles(picked);
    };
    const sentBefore = stored.length;
    writes.length = 0;

    // Another size: refused without asking the server anything.
    await resumeWith({ ...file, buffer: file.buffer.subarray(1) });
    await expect(unfinished).toContainText('Nothing was sent.');
    expect(writes).toEqual([]);

    // The same name and size, other bytes: refused once compared, with nothing sent.
    await resumeWith(syntheticFile(2));
    await expect(unfinished).toContainText('its contents differ', {
        timeout: 30000,
    });
    expect(writes.filter((write) => write.startsWith('PUT'))).toEqual([]);
    expect(writes.some((write) => /\/(parts|complete)\?/.test(write))).toBe(
        false,
    );
    expect(workers, 'The file is read off the main thread.').toBe(1);
    await screenshot(page, 'resume-refused');

    await resumeWith(file);
    await expect(unfinished).toHaveCount(0);
    await expect(
        page.getByRole('main').getByText(NAME, { exact: true }).first(),
    ).toBeVisible({ timeout: 60000 });
    await screenshot(page, 'resume-finished');
    expect(sentBefore).toBe(2);
    expect(
        [...stored].sort((a, b) => a - b),
        'Every part is sent once.',
    ).toEqual([1, 2, 3, 4, 5, 6]);

    // The objects themselves, beside the store's `_staged` and `_meta`.
    const objects = path.join(storage, 'workspaces');
    const finished = readdirSync(objects, { recursive: true })
        .map((name) => path.join(objects, name))
        .filter((name) => statSync(name).isFile())
        .map((name) => sha256(readFileSync(name)));
    expect(finished, 'The finished file is the one picked.').toEqual([
        sha256(file.buffer),
    ]);

    // Nothing is left to offer.
    await page.reload();
    await expect(page.getByRole('main')).toBeVisible();
    await expect(unfinished).toHaveCount(0);
    await context.close();
}
