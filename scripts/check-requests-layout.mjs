#!/usr/bin/env node
/* global process */
// Browser layout pass for client requests: every request screen at 390, 820,
// 1440 and 1920 against deliberately oversized synthetic fixtures. Asserts no
// horizontal document overflow, a one-row navbar, and runs the accessibility
// check on every screenshot. Those screens are read-only: the harness router
// refuses every write but the uploads of one request, on which
// layout/request-resume.mjs interrupts an upload with a reload and resumes it.
import { spawn, spawnSync } from 'node:child_process';
import { generateKeyPairSync, randomBytes } from 'node:crypto';
import {
    existsSync,
    mkdirSync,
    mkdtempSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium, expect } from '@playwright/test';
import { accessibilityFindingsBothThemes } from './layout/a11y.mjs';
import { checkResumedUpload } from './layout/request-resume.mjs';

const accessibilityFailures = [];

async function shoot(page, options) {
    accessibilityFailures.push(
        ...(await accessibilityFindingsBothThemes(
            page,
            path.basename(options.path ?? 'screenshot'),
        )),
    );

    return page.screenshot(options);
}

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

if (existsSync(path.join(root, 'public/hot'))) {
    throw new Error('Stop Vite before running browser checks.');
}

const runtime = mkdtempSync(path.join(tmpdir(), 'svc-requests-layout-'));
const artifacts = path.join(
    root,
    'test-results/requests-layout',
    path.basename(runtime),
);
mkdirSync(artifacts, { recursive: true });
let server;
let browser;
const logs = [];

// Each screen: fixture key, and whether the portal contact views it.
const SCREENS = [
    { key: 'workspace_index', portal: false },
    { key: 'workspace_filtered', portal: false },
    { key: 'client_index', portal: false },
    {
        key: 'operator_show',
        portal: false,
        approve: true,
        assign: true,
        unfinished: true,
    },
    {
        key: 'operator_proposal',
        portal: false,
        proposal: true,
        confirm: 'Withdraw proposal',
    },
    { key: 'operator_declined', portal: false, proposal: true },
    {
        key: 'operator_proposal_page',
        portal: false,
        confirm: 'Withdraw proposal',
    },
    { key: 'operator_declined_page', portal: false },
    { key: 'client_agreements', portal: false },
    { key: 'portal_index', portal: true },
    { key: 'portal_create', portal: true },
    { key: 'portal_show', portal: true, unfinished: true },
    { key: 'portal_proposal', portal: true, proposal: true },
    { key: 'portal_proposal_page', portal: true, confirm: 'Decline proposal' },
    { key: 'portal_declined_page', portal: true },
];

try {
    for (const folder of [
        'framework/views',
        'framework/sessions',
        'framework/cache/data',
        'logs',
        'app/private',
    ]) {
        mkdirSync(path.join(runtime, 'storage', folder), { recursive: true });
    }

    const listener = createServer();
    await new Promise((resolve) => listener.listen(0, '127.0.0.1', resolve));
    const port = listener.address().port;
    await new Promise((resolve) => listener.close(resolve));
    const host = `127.0.0.1:${port}`;
    const origin = `http://${host}`;
    const token = randomBytes(32).toString('hex');
    writeFileSync(
        path.join(runtime, 'harness.json'),
        JSON.stringify({ host, token }),
        { mode: 0o600 },
    );
    writeFileSync(path.join(runtime, '.env'), '');
    writeFileSync(path.join(runtime, 'database.sqlite'), '');
    const oauthKeys = generateKeyPairSync('rsa', {
        modulusLength: 2048,
        publicKeyEncoding: { type: 'spki', format: 'pem' },
        privateKeyEncoding: { type: 'pkcs8', format: 'pem' },
    });
    const env = {
        PATH: process.env.PATH,
        HOME: process.env.HOME,
        APP_ENV: 'testing',
        APP_DEBUG: 'true',
        APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
        APP_URL: origin,
        APP_CONFIG_CACHE: path.join(runtime, 'config.php'),
        DB_CONNECTION: 'sqlite',
        DB_DATABASE: path.join(runtime, 'database.sqlite'),
        SESSION_DRIVER: 'file',
        SESSION_SECURE_COOKIE: 'false',
        CACHE_STORE: 'array',
        MAIL_MAILER: 'array',
        QUEUE_CONNECTION: 'sync',
        PASSPORT_PRIVATE_KEY: oauthKeys.privateKey,
        PASSPORT_PUBLIC_KEY: oauthKeys.publicKey,
        SVC_LAYOUT_RUNTIME: runtime,
        SVC_CLIENT_REQUESTS_ENABLED: 'true',
        SVC_REQUEST_FILES_ENABLED: 'true',
        // The smallest parts there are, so an upload of a few megabytes has several.
        SVC_REQUEST_FILE_SINGLE_PART_MAX_BYTES: '1048576',
        SVC_REQUEST_FILE_PART_BYTES: '5242880',
        SVC_REQUEST_FILES_ROOT: path.join(runtime, 'request-files'),
        AGENT_API_WRITES_ENABLED: 'true',
        AGENT_API_PROPOSAL_WRITES_ENABLED: 'true',
    };
    function run(command, args) {
        const result = spawnSync(command, args, {
            cwd: root,
            env,
            stdio: 'inherit',
        });

        if (result.status !== 0) {
            throw new Error(`${command} failed: ${result.status}`);
        }
    }
    run('php', ['scripts/layout/requests-seed.php']);
    const fixture = JSON.parse(
        readFileSync(path.join(runtime, 'fixture.json'), 'utf8'),
    );

    if (!process.argv.includes('--skip-build')) {
        run('pnpm', ['run', 'build']);
    }

    writeFileSync(
        path.join(runtime, 'router.php'),
        `<?php
$runtime = getenv('SVC_LAYOUT_RUNTIME');
$settings = json_decode(file_get_contents($runtime.'/harness.json'), true);
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || ($_SERVER['HTTP_HOST'] ?? '') !== $settings['host'] || !hash_equals($settings['token'], $_SERVER['HTTP_X_SVC_LAYOUT_TOKEN'] ?? '')) { http_response_code(403); exit; }
$fixture = json_decode(file_get_contents($runtime.'/fixture.json'), true);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uploads = $path === $fixture['resume_uploads'] || str_starts_with($path, $fixture['resume_uploads'].'/');
if ($method !== 'GET' && !($method === 'POST' && $uploads) && !($method === 'PUT' && $path === '/request-files/transfer/part')) { http_response_code(403); exit; }
$root = ${JSON.stringify(root)};
$file = realpath($root.'/public'.parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($file !== false && str_starts_with($file, $root.'/public/build/') && is_file($file)) { return false; }
$app = require $root.'/scripts/layout/bootstrap.php';
Illuminate\\Support\\Facades\\Auth::onceUsingId(str_starts_with($path, '/portal/') || $uploads ? $fixture['portal_user_id'] : $fixture['user_id']);
$app->handleRequest(Illuminate\\Http\\Request::capture());
`,
    );
    server = spawn(
        'php',
        ['-S', host, '-t', 'public', path.join(runtime, 'router.php')],
        { cwd: root, env, stdio: ['ignore', 'pipe', 'pipe'] },
    );
    server.stdout.on('data', (data) => logs.push(data.toString()));
    server.stderr.on('data', (data) => logs.push(data.toString()));
    const headers = { 'X-SVC-Layout-Token': token };
    await expect
        .poll(
            async () => {
                try {
                    return (
                        await fetch(origin + fixture.workspace_index, {
                            headers,
                        })
                    ).status;
                } catch {
                    return 0;
                }
            },
            { timeout: 15000 },
        )
        .toBe(200);
    // PLAYWRIGHT_CHROMIUM_PATH points at a preinstalled browser where the
    // pinned Playwright's own download is absent (cloud sessions).
    browser = await chromium.launch({
        headless: true,
        executablePath: process.env.PLAYWRIGHT_CHROMIUM_PATH || undefined,
    });
    const results = [];

    for (const width of [390, 820, 1440, 1920]) {
        const context = await browser.newContext({
            viewport: { width, height: 1080 },
            extraHTTPHeaders: headers,
            reducedMotion: 'reduce',
        });
        const page = await context.newPage();

        for (const screen of SCREENS) {
            await page.goto(origin + fixture[screen.key]);
            await expect(page.locator('main')).toBeVisible();

            const layout = await page.evaluate(() => ({
                document: document.documentElement.scrollWidth,
                viewport: innerWidth,
                nav:
                    document.querySelector('header')?.getBoundingClientRect()
                        .height ?? 0,
            }));
            expect(
                layout.document,
                `${screen.key} overflow at ${width}`,
            ).toBeLessThanOrEqual(width);
            expect(layout.nav, `${screen.key} navbar at ${width}`).toBe(49);

            await shoot(page, {
                animations: 'disabled',
                path: path.join(artifacts, `${screen.key}-${width}.png`),
                fullPage: true,
            });

            if (screen.proposal) {
                await expect(
                    page.getByText('Valid until', { exact: true }),
                ).toBeVisible();
            }

            // The act a proposal can fall through by asks before it posts.
            if (screen.confirm) {
                await page
                    .getByRole('button', { name: screen.confirm, exact: true })
                    .first()
                    .click();
                const dialog = page.getByRole('dialog');
                await expect(dialog).toBeVisible();
                const reason = dialog.getByRole('textbox');

                if (screen.portal) {
                    await reason.fill('SyntheticUnbrokenReason'.repeat(40));
                }

                await shoot(page, {
                    animations: 'disabled',
                    path: path.join(
                        artifacts,
                        `${screen.key}-confirm-${width}.png`,
                    ),
                });
                await page.keyboard.press('Escape');
                await expect(dialog).toHaveCount(0);
            }

            if (screen.assign) {
                await page
                    .getByRole('button', { name: 'Assign', exact: true })
                    .first()
                    .click();
                const dialog = page.getByRole('dialog');
                await expect(dialog).toBeVisible();
                await shoot(page, {
                    animations: 'disabled',
                    path: path.join(artifacts, `assign-dialog-${width}.png`),
                });
                await page.keyboard.press('Escape');
                await expect(dialog).toHaveCount(0);
            }

            if (screen.approve) {
                await page
                    .getByRole('button', { name: 'Approve', exact: true })
                    .first()
                    .click();
                const dialog = page.getByRole('dialog');
                await expect(dialog).toBeVisible();
                await expect(dialog).toContainText('Where does this work go?');
                await shoot(page, {
                    animations: 'disabled',
                    path: path.join(artifacts, `approve-dialog-${width}.png`),
                });
                await page.keyboard.press('Escape');
                await expect(dialog).toHaveCount(0);
            }

            if (screen.unfinished) {
                await expect(
                    page.getByRole('region', { name: 'Unfinished uploads' }),
                ).toBeVisible();
            }

            results.push({ screen: screen.key, width, ...layout });
        }

        await context.close();
    }

    await checkResumedUpload({
        browser,
        headers,
        origin,
        fixture,
        storage: path.join(runtime, 'request-files'),
        screenshot: (page, name) =>
            shoot(page, {
                animations: 'disabled',
                path: path.join(artifacts, `${name}.png`),
                fullPage: true,
            }),
    });

    if (accessibilityFailures.length > 0) {
        throw new Error(
            `Accessibility findings:\n${accessibilityFailures.join('\n')}`,
        );
    }

    writeFileSync(
        path.join(artifacts, 'results.json'),
        JSON.stringify(results, null, 2),
    );
    process.stdout.write(
        `Requests browser checks passed. Screenshots: ${artifacts}\n`,
    );
} catch (error) {
    writeFileSync(path.join(artifacts, 'server.log'), logs.join(''));

    throw error;
} finally {
    await browser?.close();
    server?.kill();
    rmSync(runtime, { recursive: true, force: true });
}
