#!/usr/bin/env node
/* global process */

import { Buffer } from 'node:buffer';
import { spawn, spawnSync } from 'node:child_process';
import { generateKeyPairSync, randomBytes, randomUUID } from 'node:crypto';
import {
    existsSync,
    mkdirSync,
    mkdtempSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import { request } from 'node:http';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import AxeBuilder from '@axe-core/playwright';
import { chromium, expect } from '@playwright/test';
import { uiConsistencyRisks } from '../resources/js/test/ui-consistency.ts';
import { axeScan } from './layout/a11y.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

if (existsSync(path.join(root, 'public', 'hot'))) {
    throw new Error(
        'Stop the Vite dev server and remove its stale public/hot marker before running the layout harness.',
    );
}

const runtime = mkdtempSync(path.join(tmpdir(), 'svc-layout-'));
const artifacts = path.join(
    root,
    'test-results',
    'layout',
    path.basename(runtime),
);
// `--widths=390,1440` narrows a local iteration to some of the required widths.
// CI and every claim of "verified" run all four.
const widthsArgument = process.argv.find((argument) =>
    argument.startsWith('--widths='),
);
const widths = widthsArgument
    ? widthsArgument.slice('--widths='.length).split(',').map(Number)
    : [390, 820, 1440, 1920];
// Every screen is gated: a token violation or any axe finding, at any impact,
// in either theme, fails the run (see capture()). There is no reporting-only
// state to leave; a new screen is held to the same rules from its first capture.
const clientsOnly = process.argv.includes('--clients');
const resourceChromeOnly = process.argv.includes('--resource-chrome');
const portalOnly = process.argv.includes('--portal-access') || clientsOnly;
const correctionOnly = process.argv.includes('--invoice-correction');
const invoiceActionsOnly = process.argv.includes('--invoice-actions');
const invoiceSendOnly = process.argv.includes('--invoice-send');
const invoiceHistoryOnly = process.argv.includes('--invoice-history');
const invoiceRecoveryOnly =
    process.argv.includes('--invoice-recovery') || invoiceHistoryOnly;
const squareOnly = process.argv.includes('--square');
const remindersOnly = process.argv.includes('--reminders');
const disputesOnly = process.argv.includes('--disputes');
const timeOnly = process.argv.includes('--time');
const engagementOnly = process.argv.includes('--engagement');
const backlogOnly = process.argv.includes('--deferred-backlog');
const historyOnly = process.argv.includes('--history');
const taskLookupsOnly = process.argv.includes('--task-lookups');
const tasksOnly = process.argv.includes('--tasks') || taskLookupsOnly;
const receiptsOnly = process.argv.includes('--receipts');
const schedulesOnly = process.argv.includes('--expense-schedules');
const expensesOnly = process.argv.includes('--expenses');
const projectsOnly = process.argv.includes('--projects');
const workspacesOnly = process.argv.includes('--workspaces');
const credentialsOnly = process.argv.includes('--credentials');
const paymentsOnly = process.argv.includes('--payments');
const revenueOnly = process.argv.includes('--revenue');
const workPortalOnly = process.argv.includes('--work-portal');
const invoiceDocumentOnly = process.argv.includes('--invoice-document');
const sharedProjectsOnly = process.argv.includes('--shared-projects');
const reviewersOnly = process.argv.includes('--reviewers');
const packagesOnly = process.argv.includes('--packages');
const lightOnly = process.argv.includes('--light-workspace');
const autopayOnly = process.argv.includes('--autopay');
const paletteOnly = process.argv.includes('--palette');
const revenueScreens = new Set([
    'dashboard',
    'workspace_clients',
    'client_overview',
]);
const skipBuild = process.argv.includes('--skip-build');
const results = [];
const failures = [];
const serverLog = [];
let server;
let browser;

for (const signal of ['SIGINT', 'SIGTERM']) {
    process.once(signal, async () => {
        server?.kill();
        await browser?.close();
        rmSync(runtime, { recursive: true, force: true });
        process.exit(signal === 'SIGINT' ? 130 : 143);
    });
}

function run(command, args, env) {
    const result = spawnSync(command, args, {
        cwd: root,
        env,
        stdio: 'inherit',
    });

    if (result.status !== 0) {
        throw new Error(
            `${command} failed (${result.status ?? result.error?.message}).`,
        );
    }
}

async function portOnLoopback() {
    const listener = createServer();
    await new Promise((resolve, reject) =>
        listener.once('error', reject).listen(0, '127.0.0.1', resolve),
    );
    const port = listener.address().port;
    await new Promise((resolve) => listener.close(resolve));

    return port;
}

try {
    mkdirSync(artifacts, { recursive: true });

    for (const directory of [
        'framework/views',
        'framework/sessions',
        'framework/cache/data',
        'logs',
    ]) {
        mkdirSync(path.join(runtime, 'storage', directory), {
            recursive: true,
        });
    }

    const port = await portOnLoopback();
    const host = `127.0.0.1:${port}`;
    const origin = `http://${host}`;
    const token = randomBytes(32).toString('hex');
    const headers = { 'X-SVC-Layout-Token': token };
    writeFileSync(
        path.join(runtime, 'harness.json'),
        JSON.stringify({ host, token }),
        { mode: 0o600 },
    );
    writeFileSync(path.join(runtime, 'database.sqlite'), '', { mode: 0o600 });
    writeFileSync(path.join(runtime, '.env'), '');

    // /up fails unless Passport can load its signing keys, and OAuth issuance is
    // on by default. An ephemeral pair passed in env leaves key files untouched.
    const oauthKeys = generateKeyPairSync('rsa', {
        modulusLength: 2048,
        publicKeyEncoding: { type: 'spki', format: 'pem' },
        privateKeyEncoding: { type: 'pkcs8', format: 'pem' },
    });

    // Do not inherit application credentials, DB URLs, or runtime overrides.
    // HOME/PATH are only for locating installed PHP, pnpm and build tooling.
    const env = {
        PATH: process.env.PATH,
        HOME: process.env.HOME,
        TMPDIR: runtime,
        APP_ENV: 'testing',
        APP_DEBUG: 'true',
        APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
        APP_URL: origin,
        APP_CONFIG_CACHE: path.join(runtime, 'config.php'),
        DB_CONNECTION: 'sqlite',
        DB_DATABASE: path.join(runtime, 'database.sqlite'),
        SESSION_DRIVER: 'file',
        SESSION_SECURE_COOKIE: 'false',
        // The harness runs the enforcing policy: a script or connection the nonce policy would
        // block shows up as a console message, which capture() turns into a failure.
        SVC_CSP_MODE: 'enforce',
        CACHE_STORE: 'array',
        MAIL_MAILER: 'array',
        QUEUE_CONNECTION: 'sync',
        PASSPORT_PRIVATE_KEY: oauthKeys.privateKey,
        PASSPORT_PUBLIC_KEY: oauthKeys.publicKey,
        SVC_LAYOUT_RUNTIME: runtime,
        // Shows the seeded portal invitations on client settings; nothing here asks a provider.
        SVC_PORTAL_INVITATIONS_ENABLED: 'true',
        // Links the seeded "Reconciled in finance" badge; never requested.
        SVC_FINANCE_TRANSACTION_URL:
            'https://finance.example.test/transactions/{transaction_uuid}',
        SVC_LAYOUT_PORTAL_PAGES: portalOnly ? '1' : '0',
        SVC_LAYOUT_ENGAGEMENT: engagementOnly ? '1' : '0',
        SVC_LAYOUT_DEFERRED_BACKLOG: backlogOnly ? '1' : '0',
        SVC_LAYOUT_TASKS: tasksOnly ? '1' : '0',
        SVC_LAYOUT_TASK_LOOKUPS: taskLookupsOnly ? '1' : '0',
        TASK_PLANNING_DETAILS_ENABLED: taskLookupsOnly ? 'true' : 'false',
        SVC_LAYOUT_PROJECTS: projectsOnly ? '1' : '0',
        SVC_LAYOUT_WORKSPACES: workspacesOnly ? '1' : '0',
        SVC_LAYOUT_PAYMENTS: paymentsOnly ? '1' : '0',
        SVC_LAYOUT_CREDENTIALS: credentialsOnly ? '1' : '0',
        SVC_LAYOUT_DISPUTES: disputesOnly ? '1' : '0',
        SVC_LAYOUT_CLIENTS: clientsOnly ? '1' : '0',
        SVC_LAYOUT_RECEIPTS: receiptsOnly ? '1' : '0',
        SVC_LAYOUT_REVENUE: revenueOnly ? '1' : '0',
        SVC_LAYOUT_WORK_PORTAL: workPortalOnly ? '1' : '0',
        SVC_LAYOUT_SHARED_PROJECTS: sharedProjectsOnly ? '1' : '0',
        SVC_LAYOUT_REVIEWERS: reviewersOnly ? '1' : '0',
        SVC_LAYOUT_PACKAGES: packagesOnly ? '1' : '0',
        // Registers the package routes; every other mode leaves the feature off.
        SVC_SERVICE_PACKAGES_ENABLED: packagesOnly ? 'true' : 'false',
        SVC_LAYOUT_LIGHT: lightOnly ? '1' : '0',
        SVC_LAYOUT_AUTOPAY: autopayOnly ? '1' : '0',
        SVC_LAYOUT_PALETTE: paletteOnly ? '1' : '0',
        SVC_LAYOUT_INVOICE_DOCUMENT: invoiceDocumentOnly ? '1' : '0',
        // The portal offers card payment only where the deployment can confirm one.
        STRIPE_PUBLISHABLE_KEY: invoiceDocumentOnly
            ? 'pk_test_layout_synthetic'
            : '',
    };
    run('php', ['scripts/layout/seed.php'], env);
    const fixture = JSON.parse(
        readFileSync(path.join(runtime, 'fixture.json'), 'utf8'),
    );

    if (skipBuild) {
        if (!existsSync(path.join(root, 'public', 'build', 'manifest.json'))) {
            throw new Error(
                '--skip-build requires assets from a successful build of this checkout.',
            );
        }
    } else {
        run('pnpm', ['run', 'build'], env);
    }

    server = spawn(
        'php',
        ['-S', host, '-t', 'public', 'scripts/layout/router.php'],
        {
            cwd: root,
            env,
            stdio: ['ignore', 'pipe', 'pipe'],
        },
    );
    server.stdout.on('data', (data) => serverLog.push(data.toString()));
    server.stderr.on('data', (data) => serverLog.push(data.toString()));
    server.on('error', (error) => serverLog.push(error.message));
    await expect
        .poll(
            async () => {
                try {
                    return (await fetch(`${origin}/up`, { headers })).status;
                } catch {
                    return 0;
                }
            },
            { timeout: 15000 },
        )
        .toBe(200);

    // These refusals exercise the real router before any browser authentication.
    expect((await fetch(`${origin}/up`)).status).toBe(403);
    expect(
        (
            await fetch(`${origin}/up`, {
                headers: { 'X-SVC-Layout-Token': 'wrong' },
            })
        ).status,
    ).toBe(403);
    expect(
        (await fetch(`${origin}/up`, { method: 'POST', headers })).status,
    ).toBe(403);

    for (const method of ['PATCH', 'DELETE']) {
        expect(
            (
                await fetch(origin + fixture.expense_schedule_store, {
                    method,
                    headers,
                })
            ).status,
        ).toBe(403);
    }

    expect(
        (
            await fetch(
                `${origin}/workspaces/00000000-0000-0000-0000-000000000000/expense-schedules/00000000-0000-0000-0000-000000000000/generate`,
                { method: 'POST', headers },
            )
        ).status,
    ).toBe(403);
    // fetch normalizes Host back to the URL, so use a raw HTTP request here.
    const wrongHostStatus = await new Promise((resolve, reject) => {
        request(
            `${origin}/up`,
            { headers: { ...headers, Host: 'example.test' } },
            (response) => {
                response.resume();
                resolve(response.statusCode);
            },
        )
            .on('error', reject)
            .end();
    });
    expect(wrongHostStatus).toBe(403);

    browser = await chromium.launch({ headless: true });
    // Reduced motion: popups and dialogs fade in, and axe measures contrast on
    // whatever is on screen at that instant - a half-faded dialog or a colour
    // mid-transition after the theme switch reads as a contrast failure that
    // no reader sees. It also exercises the app's reduced-motion rules.
    const context = await browser.newContext({
        extraHTTPHeaders: headers,
        reducedMotion: 'reduce',
    });
    await context.route('**/*', (route) => {
        return new URL(route.request().url()).origin === origin
            ? route.continue()
            : route.abort();
    });
    const page = await context.newPage();

    if (process.env.SVC_LAYOUT_PROFILE) {
        profileHarness(page);
    }

    // A stand-in for Stripe.js, which the sandbox cannot load: the saved
    // payment method form mounts a long unbroken placeholder, and confirming
    // it is refused with a long unbroken reason (#642).
    if (autopayOnly) {
        await page.addInitScript(() => {
            window.Stripe = () => ({
                elements: () => ({
                    create: () => ({
                        mount: (target) => {
                            target.textContent = `Stripe form placeholder ${'SyntheticStripeFieldWithoutBreaks'.repeat(6)}`;
                        },
                        destroy: () => {},
                    }),
                }),
                confirmPayment: () => Promise.resolve({}),
                confirmSetup: () =>
                    Promise.resolve({
                        error: {
                            message: `Your card was declined: ${'SyntheticDeclineReasonWithoutBreaks'.repeat(5)}`,
                        },
                    }),
            });
        });
    }

    page.on('pageerror', (error) =>
        failures.push(`Browser error: ${error.message}`),
    );
    // Chromium reports an enforced-policy block as a console error.
    page.on('console', (message) => {
        if (message.text().includes('Content Security Policy')) {
            failures.push(`CSP violation: ${message.text().slice(0, 300)}`);
        }
    });

    async function checkInvoiceRecovery(
        screen,
        width,
        state,
        pattern,
        submit,
        field,
    ) {
        // Synthetic API outcomes never write fixture money or send mail. The
        // normal invoice journey below separately checks real canonical writes.
        const requests = [];
        await page.route(
            pattern,
            async (route) => {
                const request = route.request();
                requests.push({
                    method: request.method(),
                    url: request.url(),
                    body: request.postData(),
                    key: request.headers()['idempotency-key'],
                });
                expect(requests.at(-1).key).toBeTruthy();

                if (requests.length > 1) {
                    expect(requests.at(-1)).toEqual(requests[0]);
                }

                await route.fulfill({
                    status:
                        requests.length === 1
                            ? 408
                            : requests.length === 2
                              ? 422
                              : 200,
                    json:
                        requests.length < 3
                            ? {
                                  message:
                                      'Synthetic uncertain result. Check the original request before starting another change.',
                              }
                            : { data: {} },
                });
            },
            { times: 3 },
        );
        await submit.click();
        const check = page.getByRole('button', {
            name: 'Check original request',
            exact: true,
        });
        await expect(check).toBeEnabled();

        if (invoiceHistoryOnly) {
            const keptUrl = page.url();
            await page.evaluate(() => window.history.back());
            await expect(page.getByRole('alert')).toContainText(
                'Check the original result before leaving this page.',
            );
            await expect(page).toHaveURL(keptUrl);
            await expect(page.getByRole('dialog')).toBeVisible();
        }

        if (field) {
            await expect(field).toBeDisabled();
        }

        await capture(screen, `${state}-uncertain`, width);
        await check.click();
        await expect.poll(() => requests.length).toBe(2);
        await expect(check).toBeEnabled();

        if (field) {
            await expect(field).toBeDisabled();
        }

        await page.route(page.url(), (route) => route.abort('failed'), {
            times: 1,
        });
        await check.click();
        const refresh = page.getByRole('button', {
            name: 'Refresh saved result',
            exact: true,
        });
        await expect(refresh).toBeEnabled();
        await expect(page.getByRole('alert')).toContainText(
            'The change was saved, but the page could not refresh',
        );

        if (field) {
            await expect(field).toBeDisabled();
        }

        await capture(screen, `${state}-saved-refresh-failure`, width);
        await refresh.click();
        await expect(refresh).toHaveCount(0);
        expect(requests).toHaveLength(3);
    }

    async function checkExpenseRecovery(screen, width, pattern, submitLabel) {
        // Exercise browser recovery without adding rows to the width fixtures.
        // Real canonical writes are checked separately after these captures.
        const requests = [];
        await page.route(
            pattern,
            async (route) => {
                const request = route.request();
                requests.push({
                    url: request.url(),
                    body: request.postData(),
                    key: request.headers()['idempotency-key'],
                });

                if (requests.length === 2) {
                    expect(requests[1]).toEqual(requests[0]);
                }

                await route.fulfill({
                    status: requests.length === 1 ? 408 : 201,
                    contentType: 'application/json',
                    body: JSON.stringify(
                        requests.length === 1
                            ? {
                                  message:
                                      'Synthetic uncertain result. Check the original request before starting another change.',
                              }
                            : { data: {} },
                    ),
                });
            },
            { times: 2 },
        );
        await page
            .getByRole('button', { name: submitLabel, exact: true })
            .click();
        await expect(
            page.getByRole('button', {
                name: 'Check original request',
                exact: true,
            }),
        ).toBeEnabled();
        await expect(
            page.getByLabel('Description', { exact: true }),
        ).toBeDisabled();
        await expect(
            page.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeDisabled();
        await capture(screen, 'uncertain-request', width);
        await page.route(page.url(), (route) => route.abort('failed'), {
            times: 1,
        });
        await page
            .getByRole('button', {
                name: 'Check original request',
                exact: true,
            })
            .click();
        await expect(
            page.getByRole('button', {
                name: 'Refresh saved result',
                exact: true,
            }),
        ).toBeEnabled();
        await expect(
            page.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeDisabled();
        await capture(screen, 'saved-refresh-failure', width);
        await page
            .getByRole('button', { name: 'Refresh saved result', exact: true })
            .click();
        await expect(
            page.getByLabel('Description', { exact: true }),
        ).toHaveCount(0);
        expect(requests).toHaveLength(2);
    }

    /**
     * The grouped credential pickers (#582) with the real index, then with an
     * oversized index: unbroken labels, ids and descriptions, an Admin group,
     * and long saved credentials. Nothing is submitted.
     */
    // The browser equivalent of horizontalOverflowRisks: nothing in main may
    // reach past the viewport unless a scroller of its own holds it.
    async function assertNoOverflowRisks(label, width) {
        const risks = await page.evaluate(() => {
            const out = [];

            for (const element of document.querySelectorAll('main *')) {
                const box = element.getBoundingClientRect();

                if (box.width === 0 || box.right <= window.innerWidth + 1) {
                    continue;
                }

                let held = false;

                for (
                    let parent = element.parentElement;
                    parent && parent.tagName !== 'BODY';
                    parent = parent.parentElement
                ) {
                    const overflow = getComputedStyle(parent).overflowX;

                    if (overflow === 'auto' || overflow === 'scroll') {
                        held = true;
                        break;
                    }
                }

                if (!held) {
                    out.push(
                        `${element.tagName}.${String(element.className).slice(0, 60)}`,
                    );
                }
            }

            return out;
        });

        if (risks.length > 0) {
            failures.push(
                `${label} at ${width}px: ${risks.slice(0, 5).join('; ')}`,
            );
        }
    }

    // Workspace payment connections: every state, with unbroken names, the
    // masked key and a validation refusal. No processor is ever asked.
    /**
     * The invoice document, in light and dark and as printed: the sheet follows
     * the app theme, "Show as printed" turns it to paper, and nothing runs
     * sideways at any width. The page's own pay controls are asserted where they
     * exist, and a proforma has none.
     */
    async function checkInvoiceDocument(screen, width) {
        const sheet = page.locator('article[data-surface]');
        await expect(sheet).toBeVisible();
        await expect(sheet).toHaveAttribute('data-surface', 'screen');

        if (screen === 'document_portal') {
            await expect(
                page.getByRole('button', { name: 'Pay by card', exact: true }),
            ).toBeVisible();
            await expect(
                page.getByRole('link', { name: 'Download PDF', exact: true }),
            ).toBeVisible();
        }

        if (screen === 'document_proforma') {
            await expect(
                page.getByRole('note').filter({ hasText: /PROFORMA/ }),
            ).toBeVisible();
            await expect(
                page.getByRole('button', { name: /pay/i }),
            ).toHaveCount(0);
        }

        if (screen === 'document_invoice') {
            // Appendix B and the rail's receipts card: four receipt files on
            // three expenses, each linked by an address the server chose.
            await expect(
                page.getByRole('heading', {
                    name: 'Appendix B: receipts',
                    exact: true,
                }),
            ).toBeVisible();
            const card = page.getByLabel('Expense receipts');
            await expect(card).toBeVisible();
            await expect(card.getByRole('link')).toHaveCount(4);
            await expect(
                page.locator('#appendix-b').getByRole('link'),
            ).toHaveCount(4);

            for (const link of await page
                .locator('#appendix-b')
                .getByRole('link')
                .all()) {
                expect(await link.getAttribute('href')).toMatch(
                    /^\/workspaces\/[0-9a-f-]{36}\/attachments\/[0-9a-f-]{36}$/,
                );
            }

            await expect(
                page
                    .locator('#appendix-b')
                    .getByText('No receipt on file', { exact: true }),
            ).toBeVisible();
        } else if (screen === 'document_portal') {
            // The portal reads as the client: only the two receipts shared with
            // them (an image on the first expense, one on the second), each
            // linked by a portal address; the unshared PDFs and the expense with
            // no shared receipt are not mentioned at all.
            await expect(
                page.getByRole('heading', {
                    name: 'Appendix B: receipts',
                    exact: true,
                }),
            ).toBeVisible();
            const card = page.getByLabel('Expense receipts');
            await expect(card).toBeVisible();
            await expect(card.getByRole('link')).toHaveCount(2);
            const appendix = page.locator('#appendix-b');
            await expect(appendix.getByRole('link')).toHaveCount(2);
            await expect(appendix.getByRole('row')).toHaveCount(3);

            for (const link of await appendix.getByRole('link').all()) {
                expect(await link.getAttribute('href')).toMatch(
                    /^\/portal\/[0-9a-f-]{36}\/expenses\/[0-9a-f-]{36}\/receipts\/[0-9a-f-]{36}$/,
                );
            }

            await expect(appendix.getByText('scan.pdf')).toHaveCount(0);
            await expect(
                appendix.getByText(/SyntheticReceiptScan/),
            ).toHaveCount(0);
            await expect(appendix.getByText('No receipt on file')).toHaveCount(
                0,
            );
            await expect(appendix.getByText(/hidden|withheld/i)).toHaveCount(0);
        } else {
            // The proforma reads as the client and carries no receipts.
            await expect(
                page.getByRole('heading', { name: /Appendix B/ }),
            ).toHaveCount(0);
            await expect(page.getByLabel('Expense receipts')).toHaveCount(0);
        }

        await capture(screen, 'light', width);
        await page.emulateMedia({ colorScheme: 'dark' });
        await page.reload();
        await expect(sheet).toBeVisible();
        await expect(page.locator('html')).toHaveClass(/dark/);
        await capture(screen, 'dark', width);
        const toggle = page.getByRole('button', {
            name: 'Show as printed',
            exact: true,
        });
        await expect(toggle).toBeVisible();
        await toggle.click();
        await expect(sheet).toHaveClass(/invoice-paper/);
        expect(
            await sheet.evaluate(
                (element) => getComputedStyle(element).colorScheme,
            ),
        ).toBe('light');
        await capture(screen, 'dark-printed', width);
        await page.emulateMedia({ colorScheme: 'light' });
    }

    async function checkPayments(width) {
        const fullKey = `rk_live_${'synthetic'.repeat(6)}a1b2`;
        const states = [
            ['disconnected', 'payments'],
            ['stripe-connected', 'payments_stripe'],
            ['square-connected', 'payments_square'],
            ['reused', 'payments_reused'],
        ];

        for (const [state, key] of states) {
            await page.goto(origin + fixture[key]);
            await expect(
                page.locator('main').getByRole('heading', {
                    name: 'Payment connections',
                }),
            ).toBeVisible();

            if (state === 'disconnected') {
                await expect(
                    page.getByLabel('Stripe restricted key'),
                ).toBeVisible();
                await expect(
                    page.getByLabel('Square access token'),
                ).toBeVisible();
            } else if (state === 'stripe-connected') {
                await expect(
                    page.locator('[data-test="payment-stripe-hint"]'),
                ).toHaveText('rk_live_…a1b2');
                await expect(
                    page.locator('[data-test="payment-stripe-publishable"]'),
                ).toHaveText(`pk_live_${'Synthetic'.repeat(20)}`);
            } else if (state === 'square-connected') {
                await expect(
                    page.locator('[data-test="payment-square-hint"]'),
                ).toHaveText('…wxyz');
                await expect(page.getByText('L'.repeat(64))).toBeVisible();
            } else {
                await expect(page.getByText('Shared from')).toBeVisible();
            }

            // The key never reaches the browser, only its masked hint.
            expect(await page.content()).not.toContain(fullKey);
            await capture('payments', state, width);
            await assertNoOverflowRisks(`payments/${state}`, width);
        }

        // The Stripe webhook line, in every result the card can show. The
        // endpoint URL carries an unbroken token and must wrap; a member sees the
        // sentence but neither the URL nor a button.
        const webhookStates = [
            [
                'webhook-healthy',
                'payments_stripe',
                'Webhook: all',
                true,
                'none',
            ],
            [
                'webhook-missing',
                'payments_webhook_missing',
                'Missing: ',
                true,
                'Add missing events',
            ],
            [
                'webhook-notfound',
                'payments_webhook_notfound',
                'No webhook endpoint found',
                true,
                'Create endpoint',
            ],
            [
                'webhook-denied',
                'payments_webhook_denied',
                'SVC cannot read',
                true,
                'none',
            ],
            [
                'webhook-disabled',
                'payments_webhook_disabled',
                'Webhook endpoint is disabled',
                true,
                'none',
            ],
            [
                'webhook-member',
                'payments_webhook_member',
                'Missing: ',
                false,
                'none',
            ],
        ];

        for (const [state, key, summary, showsUrl, fix] of webhookStates) {
            await page.goto(origin + fixture[key]);
            const health = page.locator('[data-test="stripe-webhook-health"]');
            await expect(health).toBeVisible();
            await expect(
                health.locator('[data-test="stripe-webhook-summary"]'),
            ).toContainText(summary);
            await expect(
                health.locator('[data-test="stripe-webhook-url"]'),
            ).toHaveCount(showsUrl ? 1 : 0);
            await expect(
                health.getByRole('button', { name: 'Check again' }),
            ).toHaveCount(showsUrl ? 1 : 0);

            if (fix !== 'none') {
                await expect(
                    health.getByRole('button', { name: fix }),
                ).toBeVisible();
            }

            await capture('payments', state, width);
            await assertNoOverflowRisks(`payments/${state}`, width);
        }

        // The confirmation dialog, with the long list of missing events.
        await page.goto(origin + fixture.payments_webhook_missing);
        await page
            .locator('[data-test="stripe-webhook-health"]')
            .getByRole('button', { name: 'Add missing events' })
            .click();
        await expect(page.getByRole('alertdialog')).toBeVisible();
        await page.screenshot({
            path: path.join(artifacts, `payments-webhook-confirm-${width}.png`),
            animations: 'disabled',
        });
        await assertNoOverflowRisks('payments/webhook-confirm', width);
        await page.keyboard.press('Escape');

        // The reuse list, open, with its unbroken workspace names.
        await page.goto(origin + fixture.payments);
        await page.locator('#stripe-reuse').click();
        await expect(
            page.getByRole('listbox').getByRole('option').first(),
        ).toBeVisible();
        // The popup closes when the page is resized for a full-page capture, so
        // measure it where it is and take a viewport screenshot of it.
        const popup = await page.getByRole('listbox').boundingBox();

        if (!popup || popup.x < 0 || popup.x + popup.width > width) {
            failures.push(
                `payments/reuse-open at ${width}px: the reuse list reaches outside the viewport.`,
            );
        }

        await page.screenshot({
            path: path.join(artifacts, `payments-reuse-open-${width}.png`),
            animations: 'disabled',
        });
        await assertNoOverflowRisks('payments/reuse-open', width);
        await page.keyboard.press('Escape');

        await page.goto(origin + fixture.payments);
        await page
            .getByLabel('Stripe restricted key')
            .fill(`pk_live_${'x'.repeat(48)}`);
        await page
            .locator('[data-test="payment-stripe"]')
            .getByRole('button', { name: 'Connect', exact: true })
            .click();
        await expect(
            page.locator('[data-test="payment-stripe"]').getByRole('alert'),
        ).toBeVisible();
        await capture('payments', 'validation-error', width);
        await assertNoOverflowRisks('payments/validation-error', width);
    }

    async function checkCredentials(width) {
        const section = page.locator('main');
        await expect(
            section.getByRole('heading', { name: 'API tokens' }),
        ).toBeVisible();
        await expect(
            section.getByRole('button', { name: 'Read-only' }).first(),
        ).toBeVisible();
        await expect(
            section.getByRole('button', { name: 'Create API token' }),
        ).toBeDisabled();
        await capture('credentials', 'real-index', width);

        // The per-credential "Show all tools" switches, on seeded connections
        // with unbroken names. One switch is changed and put back through the
        // real endpoint, against this run's disposable database.
        const settings = page.locator('[data-test="mcp-credential-settings"]');
        await expect(
            settings.getByRole('heading', { name: 'Your connections' }),
        ).toBeVisible();
        await expect(settings.getByRole('switch')).toHaveCount(4);
        await settings.scrollIntoViewIfNeeded();
        await capture('credentials', 'connections', width);

        const short = settings.getByRole('switch', {
            name: 'Show all tools for Short Synthetic App',
        });
        await expect(short).not.toBeChecked();

        for (const checked of [true, false]) {
            const [saved] = await Promise.all([
                page.waitForResponse(
                    (response) =>
                        response.url().includes('/account/mcp-credentials/') &&
                        response.request().method() === 'PUT',
                ),
                short.click(),
            ]);

            if (saved.status() !== 200) {
                failures.push(
                    `credentials/connections at ${width}px: the switch answered ${saved.status()}: ${(await saved.text()).slice(0, 200)}`,
                );
            }

            if (checked) {
                await expect(short).toBeChecked();
            } else {
                await expect(short).not.toBeChecked();
            }
        }

        await assertNoOverflowRisks('credentials/connections', width);

        await section
            .getByRole('button', { name: 'Read-only' })
            .first()
            .click();
        await expect(
            section.getByRole('button', { name: 'Read-only' }).first(),
        ).toHaveAttribute('aria-pressed', 'true');
        await section
            .getByRole('button', { name: /^Adjust individual/ })
            .first()
            .click();
        await capture('credentials', 'preset-and-admin-open', width);

        const long = (label) => label.repeat(6);
        const scopes = [];
        const groupOf = (id, sensitive) => {
            const ids = [1, 2, 3].map(
                (n) => `${long(`synthetic${id}`)}:scope${n}`,
            );

            for (const scope of ids) {
                scopes.push({
                    id: scope,
                    description: long('SyntheticScopeDescriptionWithoutBreaks'),
                });
            }

            return {
                id,
                label: long(`SyntheticGroupLabel${id}`),
                description: sensitive
                    ? long('SyntheticAdminWarningWithoutBreaks')
                    : null,
                sensitive,
                scopes: ids,
            };
        };
        const groups = [groupOf('alpha', false), groupOf('admin', true)];
        const index = {
            scopes,
            scope_groups: groups,
            scope_presets: [
                {
                    id: 'long',
                    label: long('SyntheticPresetLabel'),
                    description: long(
                        'SyntheticPresetDescriptionWithoutBreaks',
                    ),
                    scopes: groups[0].scopes,
                },
            ],
            scope_implications: {
                [groups[0].scopes[1]]: [groups[0].scopes[0]],
            },
            token_lifetimes: ['P30D', 'P90D', 'P365D'],
            issue_token_href: '/account/api-credentials/tokens',
            register_app_href: '/account/api-credentials/apps',
            tokens: [
                {
                    id: 't-long',
                    name: long('SyntheticTokenNameWithoutBreaks'),
                    scopes: scopes.map((scope) => scope.id),
                    created_at: null,
                    expires_at: '2027-01-01T00:00:00Z',
                    revoke_href: '/account/api-credentials/tokens/t-long',
                },
            ],
            apps: [
                {
                    id: 'a'.repeat(36),
                    name: long('SyntheticAppNameWithoutBreaks'),
                    confidential: true,
                    redirect_uris: [
                        `https://${'z'.repeat(300)}.example.test/cb`,
                    ],
                    scopes: scopes.map((scope) => scope.id),
                    created_at: null,
                    delete_href: '/account/api-credentials/apps/a',
                },
            ],
        };
        const handler = (route) =>
            route.request().method() === 'GET'
                ? route.fulfill({
                      status: 200,
                      contentType: 'application/json',
                      body: JSON.stringify({ data: index }),
                  })
                : route.continue();
        await page.route('**/account/api-credentials', handler);
        await page.reload();
        await expect(page.getByText(groups[0].label).first()).toBeVisible();
        await page
            .getByRole('button', { name: /^Adjust individual/ })
            .first()
            .click();
        await capture('credentials', 'oversized', width);

        // The browser equivalent of horizontalOverflowRisks: nothing in the
        // page may reach past the viewport unless a scroller of its own holds it.
        const risks = await page.evaluate(() => {
            const out = [];

            for (const element of document.querySelectorAll('main *')) {
                const box = element.getBoundingClientRect();

                if (box.width === 0 || box.right <= window.innerWidth + 1) {
                    continue;
                }

                let held = false;

                for (
                    let parent = element.parentElement;
                    parent && parent.tagName !== 'BODY';
                    parent = parent.parentElement
                ) {
                    const overflow = getComputedStyle(parent).overflowX;

                    if (overflow === 'auto' || overflow === 'scroll') {
                        held = true;
                        break;
                    }
                }

                if (!held) {
                    out.push(
                        `${element.tagName}.${String(element.className).slice(0, 60)}`,
                    );
                }
            }

            return out;
        });

        if (risks.length > 0) {
            failures.push(
                `credentials/oversized at ${width}px: ${risks.slice(0, 5).join('; ')}`,
            );
        }

        await page.unroute('**/account/api-credentials', handler);
    }

    // Shared projects (--shared-projects). The host's page, the participant's
    // page (read as the participant who owns two workspaces) and the invitation
    // are read with deliberately oversized names. The participant's page must
    // carry nothing of the host's money or notes, and no raw stored status; the
    // discussion is stubbed so oversized comments can be drawn without a session.
    async function checkSharedProjects(screen, width) {
        await page.waitForLoadState('networkidle');
        const comment = (id, body, workspaceName, shared) => ({
            id,
            body,
            author_name: 'Partner'.repeat(10),
            author_workspace_name: workspaceName,
            shared_with_participants: shared,
            created_at: '2026-11-09T10:00:00Z',
        });
        const commentsHandler = async (route) => {
            if (route.request().method() !== 'GET') {
                return route.fulfill({ status: 403, body: '{}' });
            }

            return route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    data: [
                        comment(
                            'c1',
                            'Host '.concat('SharedUnbrokenComment'.repeat(8)),
                            'SyntheticHostWorkspace'.repeat(4),
                            true,
                        ),
                        comment(
                            'c2',
                            'Partner '.concat('ReplyWithoutBreaks'.repeat(10)),
                            'SyntheticPartnerWorkspace'.repeat(4),
                            true,
                        ),
                    ],
                    meta: { next_cursor: null },
                }),
            });
        };

        if (screen === 'shared_index') {
            await expect(
                page.getByRole('heading', {
                    name: 'Shared projects',
                    level: 1,
                }),
            ).toBeVisible();
            await expect(
                page.locator('[data-test="hosted-projects"] a'),
            ).not.toHaveCount(0);
        }

        if (screen === 'shared_host' || screen === 'shared_participant') {
            await page.route(
                '**/shared-projects/*/tasks/*/comments*',
                commentsHandler,
            );
            await expect(page.getByRole('heading', { level: 1 })).toContainText(
                'Shared',
            );
            await expect(
                page.locator('[data-test="shared-tasks"]'),
            ).toBeVisible();
            const body = await page.locator('main').innerText();

            for (const raw of ['in_progress', 'shared_with_participants']) {
                if (body.includes(raw)) {
                    failures.push(
                        `${screen} at ${width}px prints the stored value "${raw}".`,
                    );
                }
            }

            if (screen === 'shared_host') {
                await expect(
                    page.locator('[data-test="shared-participants"]'),
                ).toBeVisible();
                await expect(
                    page.getByLabel('Invite by email address'),
                ).toBeVisible();
                await expect(
                    page.getByText('SECRET-HOST-INTERNAL-TASK'),
                ).toBeVisible();
            } else {
                await expect(
                    page.locator('[data-test="shared-participation"]'),
                ).toBeVisible();
                await expect(
                    page.locator('[data-test="shared-participants"]'),
                ).toHaveCount(0);

                for (const forbidden of [
                    'SECRET-',
                    '987654',
                    '9,876',
                    'Who takes part',
                    'Invoices',
                    'Finance',
                ]) {
                    if (body.includes(forbidden)) {
                        failures.push(
                            `${screen} at ${width}px prints "${forbidden}".`,
                        );
                    }
                }
            }

            await capture(screen, 'loaded', width, false);
            await page
                .getByRole('button', { name: 'Discussion' })
                .first()
                .click();
            await expect(
                page.getByText('SharedUnbrokenComment'.repeat(8)),
            ).toBeVisible();
            await capture(screen, 'discussion', width, false);

            if (screen === 'shared_host') {
                await page
                    .getByRole('button', { name: 'Assign…' })
                    .first()
                    .click();
                await expect(page.getByRole('dialog')).toBeVisible();
                await capture(screen, 'assign', width, false);
                await page.keyboard.press('Escape');
                await expect(page.getByRole('dialog')).toHaveCount(0);
                await page
                    .getByRole('button', { name: 'Remove…' })
                    .first()
                    .click();
                await expect(page.getByRole('alertdialog')).toBeVisible();
                await capture(screen, 'remove', width, false);
                await page.keyboard.press('Escape');
                await expect(page.getByRole('alertdialog')).toHaveCount(0);
            } else {
                await page
                    .getByRole('button', { name: 'Leave this project…' })
                    .click();
                await expect(page.getByRole('alertdialog')).toBeVisible();
                await capture(screen, 'leave', width, false);
                await page.keyboard.press('Escape');
            }

            await expect(page.getByRole('alertdialog')).toHaveCount(0);
            await page.unroute(
                '**/shared-projects/*/tasks/*/comments*',
                commentsHandler,
            );
        }

        if (screen === 'shared_invitation') {
            await expect(
                page.getByRole('heading', {
                    name: 'Join a shared project',
                    level: 1,
                }),
            ).toBeVisible();
            await expect(
                page.getByLabel('Which of your workspaces joins'),
            ).toBeVisible();
            const body = await page.locator('main').innerText();

            if (body.includes('Invitee member only')) {
                failures.push(
                    `shared_invitation at ${width}px offers a workspace the person only belongs to.`,
                );
            }
        }
    }

    // Reviewer grants (--reviewers). The reviewer's "To approve" is read as the
    // reviewer, who holds one provider through a portal membership and two through
    // a grant; oversized names throughout. It must carry no rate, invoice number or
    // internal note of any provider. The owner's grants page lists a contact grant,
    // a workspace grant and one taken back, and confirms before taking one back.
    async function checkReviewers(screen, width) {
        await page.waitForLoadState('networkidle');

        if (screen === 'reviewer_queue') {
            await expect(
                page.getByRole('heading', { name: 'To approve', level: 1 }),
            ).toBeVisible();
            await expect(page.locator('[data-slot="to-approve"]')).toHaveCount(
                3,
            );
            const body = await page.locator('body').innerText();

            for (const forbidden of [
                'SECRET-',
                '987654',
                '9,876',
                '314159',
                'Invoice ',
                'approval_',
                'reviewer_grant',
            ]) {
                if (body.includes(forbidden)) {
                    failures.push(
                        `reviewer_queue at ${width}px prints "${forbidden}".`,
                    );
                }
            }

            await capture(screen, 'loaded', width, false);

            for (const summary of await page
                .locator('[data-slot="to-approve"] details > summary')
                .all()) {
                await summary.click();
            }

            await page
                .getByRole('button', { name: /^Dispute Granted provider work/ })
                .first()
                .click();
            await expect(
                page.getByLabel('Note for your provider (optional)'),
            ).toBeVisible();
            await page
                .getByLabel('Note for your provider (optional)')
                .fill('SyntheticReviewerNote'.repeat(8));
            await capture(screen, 'rows-and-dispute', width, false);
        }

        if (screen === 'reviewer_grants') {
            await expect(
                page.getByRole('heading', { name: 'Reviewers', level: 1 }),
            ).toBeVisible();
            await expect(
                page.locator('[data-test="grant-list"]'),
            ).toBeVisible();
            const body = await page.locator('main').innerText();

            for (const forbidden of [
                'active_marker',
                'grantee_key',
                'contact:',
            ]) {
                if (body.includes(forbidden)) {
                    failures.push(
                        `reviewer_grants at ${width}px prints the stored value "${forbidden}".`,
                    );
                }
            }

            await capture(screen, 'loaded', width, false);
            await page
                .locator('[data-test="grant-list"] details > summary')
                .click();
            await page
                .getByRole('button', { name: 'Take back…' })
                .first()
                .click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'take-back', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);
        }
    }

    // Service packages (--packages). The owner's list, new-package form and editors, and
    // the two public pages, with oversized names, summaries, link names, descriptions and
    // questions throughout. Stored values (cadences, kinds, statuses) must read as words;
    // the public pages must show no id, offer no form in this slice and reference nothing
    // from another origin (PUB-7). The editors also open their confirmation dialogs.
    async function checkPackages(screen, width) {
        await page.waitForLoadState('networkidle');
        const isPublic = screen.startsWith('packages_public') || screen === 'packages_catalog';
        const heading = {
            packages_list: 'Packages',
            packages_requests: 'Sign-up requests',
            packages_new: 'New package',
            packages_catalog: /^Services from /,
        }[screen];

        if (heading !== undefined) {
            await expect(
                page.getByRole('heading', { name: heading, level: 1 }),
            ).toBeVisible();
        }

        const text = await page.locator('main').innerText();

        for (const forbidden of [
            'semi_annual',
            'one_time',
            'setup_fee',
            'short_text',
            'self_serve',
            'published_version',
            'draft_marker',
        ]) {
            if (text.includes(forbidden)) {
                failures.push(`${screen} at ${width}px prints the stored value "${forbidden}".`);
            }
        }

        if (isPublic) {
            // The page's own markup. The harness is signed in, so Inertia's
            // shared `auth` prop (in data-page) carries the viewer's id; a
            // visitor has none, and what is checked is what the page prints.
            const id = /.{30}[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-.{20}/.exec(
                await page.evaluate(() => {
                    const copy = document.body.cloneNode(true);

                    for (const element of copy.querySelectorAll(
                        'script[data-page], [data-page]',
                    )) {
                        element.remove();
                    }

                    return copy.innerHTML;
                }),
            );

            if (id !== null) {
                failures.push(`${screen} at ${width}px carries an id: ${id[0]}`);
            }

            const forms = await page.locator('form').count();

            if (screen === 'packages_catalog' && forms > 0) {
                failures.push(`${screen} at ${width}px offers a form; only a package's own page does.`);
            }

            if (screen !== 'packages_catalog') {
                if (forms !== 1) {
                    failures.push(`${screen} at ${width}px should offer exactly one request form, found ${forms}.`);
                }

                // The honeypot is off-screen rather than display:none, and out of the tab order.
                const trap = await page.evaluate(() => {
                    const input = document.querySelector('input[tabindex="-1"][autocomplete="off"]');

                    if (input === null) {
                        return null;
                    }

                    const box = input.getBoundingClientRect();

                    return { right: box.right, hidden: input.closest('[aria-hidden="true"]') !== null };
                });

                if (trap === null || !trap.hidden || trap.right > 0) {
                    failures.push(`${screen} at ${width}px has a honeypot a visitor could reach: ${JSON.stringify(trap)}.`);
                }
            }

            const outside = await page.evaluate(() =>
                performance
                    .getEntriesByType('resource')
                    .map((entry) => entry.name)
                    .filter((name) => new URL(name).origin !== window.location.origin),
            );

            if (outside.length > 0) {
                failures.push(`${screen} at ${width}px loads from another origin: ${outside.join(', ')}.`);
            }
        }

        await capture(screen, 'loaded', width, false);

        if (screen === 'packages_portal_services') {
            // Read as the company's contact: the table, one badge per row, and the add cards.
            await expect(page.getByRole('heading', { name: 'Your services' })).toBeVisible();
            await expect(page.getByRole('heading', { name: 'Add a service' })).toBeVisible();

            // The client tier's strip shows from xl; narrower, the tabs are in the section menu.
            if (width >= 1280) {
                await expect(page.getByRole('navigation', { name: 'Client sections' }).getByRole('link', { name: 'Services' })).toBeVisible();
            }

            const rows = await page.locator('main tbody tr').count();

            // Three from the sign-up slices and three from cancellation.
            if (rows !== 6) {
                failures.push(`${screen} at ${width}px lists ${rows} services, expected 6.`);
            }

            for (const forbidden of ['awaiting_review', 'Awaiting_review']) {
                if (text.includes(forbidden)) {
                    failures.push(`${screen} at ${width}px prints the stored value "${forbidden}".`);
                }
            }
        }

        if (screen === 'packages_portal_review') {
            await expect(page.getByText(/^Updated since you were offered:/)).toBeVisible();
            await expect(page.getByRole('region', { name: 'Agreement text', exact: true })).toBeVisible();
            await page.getByRole('button', { name: 'Accept and sign' }).click();
            await expect(page.getByText('Enter your full name.')).toBeVisible();
            await capture(screen, 'unsigned', width, false);
            await page.getByLabel('Full name').fill('Signer'.repeat(20));
            await page.getByLabel('Title (optional)').fill('Title'.repeat(20));
            await page.getByRole('checkbox').check();
            await page.locator('details > summary').click();
            await capture(screen, 'filled', width, false);
        }

        if (
            screen === 'packages_portal_checkout_estimate' ||
            screen === 'packages_portal_checkout_invoice'
        ) {
            // The checkout card: what sign-up charges, line by line, and autopay consent.
            const card = page.getByLabel('Due now', { exact: true });
            await expect(card).toBeVisible();
            await expect(card.getByText('Autopay required')).toBeVisible();
            await expect(card.getByRole('button', { name: 'Save a card' })).toBeVisible();

            if (screen === 'packages_portal_checkout_estimate') {
                await expect(card.getByText('Due now (estimate)')).toBeVisible();
            } else {
                await expect(card.getByText('Due now (estimate)')).toHaveCount(0);
                await expect(card.getByRole('link', { name: 'Open the invoice to pay' })).toBeVisible();
            }

            for (const forbidden of ['awaiting_payment', 'Awaiting_payment', 'setup_fee', 'first_period']) {
                if (text.includes(forbidden)) {
                    failures.push(`${screen} at ${width}px prints the stored value "${forbidden}".`);
                }
            }
        }

        if (screen === 'packages_portal_cancel') {
            // The self-serve form: the server's dates in a select, then the confirmation.
            await expect(page.getByRole('combobox', { name: 'End on' })).toBeVisible();
            await page.getByLabel('Reason (optional)').fill('Reason'.repeat(40));
            await page.getByRole('button', { name: /^Cancel on / }).click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'confirm-dialog', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);
        }

        if (screen === 'packages_portal_cancel_pending') {
            await expect(page.getByText(/^Cancellation requested · /)).toBeVisible();
            await expect(page.getByRole('button', { name: 'Withdraw request…' })).toBeVisible();
        }

        if (screen === 'packages_portal_cancel_scheduled') {
            await expect(page.getByText(/^Ends /).first()).toBeVisible();
            await expect(page.getByRole('button', { name: 'Undo cancellation…' })).toBeVisible();
        }

        if (screen === 'packages_editor_moves') {
            // Slice 6: the versions with their subscribers, a scheduled and a cancelled move.
            await expect(page.getByText('Versions and subscribers')).toBeVisible();
            await expect(page.getByRole('link', { name: /^Move to the published version/ })).toBeVisible();
            await page.getByRole('button', { name: 'Cancel move…' }).click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'cancel-dialog', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);
        }

        if (screen === 'packages_move') {
            await expect(page.getByRole('heading', { name: 'Move subscribers from v1 to v2' })).toBeVisible();
            await expect(page.getByRole('combobox', { name: 'Takes effect' })).toBeVisible();
            await page.getByLabel('Message to clients (added to the notice email)').fill('Note'.repeat(60));
            await page.getByRole('button', { name: /^Schedule for 1 client/ }).click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'confirm-dialog', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);

            for (const forbidden of ['package_migration_', 'cycle_amount', 'self_serve']) {
                if (text.includes(forbidden)) {
                    failures.push(`${screen} at ${width}px prints the stored value "${forbidden}".`);
                }
            }
        }

        if (screen === 'packages_portal_move_notice') {
            await expect(page.getByRole('note', { name: /^New terms from / })).toBeVisible();
            await expect(page.getByRole('status').filter({ hasText: 'Your autopay limit is' })).toBeVisible();

            for (const forbidden of ['cycle_amount', 'agreement_text']) {
                if (text.includes(forbidden)) {
                    failures.push(`${screen} at ${width}px prints the stored value "${forbidden}".`);
                }
            }
        }

        if (screen === 'packages_operator_cancellation') {
            await expect(page.getByRole('heading', { name: 'Cancellation request' })).toBeVisible();
            await page.getByRole('button', { name: /^Approve, end / }).click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'approve-dialog', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);

            for (const forbidden of ['self_serve', 'waives_notice']) {
                if (text.includes(forbidden)) {
                    failures.push(`${screen} at ${width}px prints the stored value "${forbidden}".`);
                }
            }
        }

        if (screen === 'packages_operator_agreement') {
            await page.getByRole('button', { name: 'Activate service…' }).click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'activate-dialog', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);
        }

        if (screen === 'packages_public') {
            // The server's own submit is not called: the form is shown filled, with the
            // oversized values a visitor could type, then with a refusal and with the sent state.
            await page.getByLabel('Company name').fill('Unbroken'.repeat(14));
            await page.getByLabel('Your name').fill('Contact'.repeat(12));
            await page.getByLabel('Email').fill(`${'unbroken'.repeat(6)}@example.test`);
            await page.getByLabel(/^Unbroken/).first().fill('Unbroken'.repeat(25));
            await capture(screen, 'form-filled', width, false);
            await page.route('**/s/*/*/requests', (route) =>
                route.fulfill({
                    status: 422,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'We could not send this request. Please try again later.', code: 'package_request_refused' }),
                }),
            );
            await page.getByRole('button', { name: 'Send request' }).click();
            await expect(page.getByRole('alert')).toContainText('We could not send this request');
            await capture(screen, 'refused', width, false);
            await page.unroute('**/s/*/*/requests');
            await page.route('**/s/*/*/requests', (route) =>
                route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ status: 'sent' }) }),
            );
            await page.getByRole('button', { name: 'Send request' }).click();
            await expect(page.getByRole('heading', { name: 'Request sent' })).toBeVisible();
            await capture(screen, 'sent', width, false);
            await page.unroute('**/s/*/*/requests');
        }

        if (screen === 'packages_requests') {
            if ((await page.locator('main b').count()) > 0) {
                failures.push(`${screen} at ${width}px rendered visitor text as markup.`);
            }

            const suggested = page.getByRole('button', { name: 'Synthetic Client Company' });
            await suggested.click();
            await page.getByRole('button', { name: /Approve and invite/ }).click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await expect(page.getByRole('alertdialog').getByRole('combobox', { name: 'Client' })).toContainText('(existing)');
            await capture(screen, 'approve-suggested', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);

            await page.getByRole('row').filter({ hasText: 'layout-unbroken' }).getByRole('button').click();
            await page.getByRole('button', { name: /Approve and invite/ }).click();
            await page.getByRole('alertdialog').getByRole('combobox', { name: 'Client' }).click();
            await expect(page.getByRole('option').first()).toBeVisible();
            await page.keyboard.press('Escape');
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);

            await page.getByRole('button', { name: /Decline/ }).click();
            await page.getByLabel('Reason (optional)').fill('Unbroken'.repeat(40));
            await capture(screen, 'decline-dialog', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);

            await page
                .getByRole('row')
                .filter({ hasText: 'Declined' })
                .filter({ hasNotText: 'Erased request' })
                .getByRole('button')
                .first()
                .click();
            await capture(screen, 'declined', width, false);
            await page.getByRole('button', { name: 'Erased request' }).click();
            await capture(screen, 'erased', width, false);
        }

        if (screen === 'packages_editor') {
            await page.getByRole('button', { name: 'Publish…' }).click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'publish-confirm', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);
            await page.getByRole('button', { name: 'Add component' }).click();
            await page.getByLabel('Component 4 description').fill('Unbroken'.repeat(40));
            await page.getByLabel('Component 4 amount').fill('not a number');
            await page.getByRole('button', { name: 'Save draft' }).click();
            await expect(page.getByText('Enter an amount such as 45.00.')).toBeVisible();
            await capture(screen, 'invalid-amount', width, false);
        }

        if (screen === 'packages_editor_blocked') {
            await expect(page.getByRole('button', { name: 'Publish…' })).toBeDisabled();
            await expect(page.getByRole('group', { name: 'Why this cannot be published yet' })).toBeVisible();
        }

        if (screen === 'packages_editor_live') {
            await page.getByRole('button', { name: 'Retire…' }).click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'retire-confirm', width, false);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('alertdialog')).toHaveCount(0);
        }
    }

    // The partner's light workspace (--light-workspace): My work with its light card,
    // the month to submit, the approved timesheet and the invitation that makes the
    // workspace. Oversized names throughout. No private note may appear, the
    // navigation offers no billing, and the timesheet holds only the two approved rows.
    async function checkAutopay(screen, width) {
        await page.waitForLoadState('networkidle');
        const body = await page.locator('main').innerText();

        for (const forbidden of [
            'pm_layout',
            'cus_layout',
            'sk_test',
            'already_attempted',
            'payment_intent',
        ]) {
            if (body.includes(forbidden)) {
                failures.push(`${screen} at ${width}px prints "${forbidden}".`);
            }
        }

        if (screen === 'autopay_billing') {
            await expect(
                page.getByRole('heading', {
                    name: 'Autopay',
                    exact: true,
                    level: 2,
                }),
            ).toBeVisible();
            await expect(
                page.getByText('Visa ending 4242 (default)'),
            ).toBeVisible();
            await page.getByText('Autopay history').click();
            await capture(screen, 'history', width, true);
            await page
                .getByRole('button', { name: 'Change limit', exact: true })
                .click();
            await expect(page.getByRole('dialog')).toBeVisible();
            await capture(screen, 'change-limit', width, true);
            await page.keyboard.press('Escape');
            await page
                .getByRole('button', { name: 'Turn off autopay', exact: true })
                .click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'turn-off', width, true);
            await page.keyboard.press('Escape');

            // Saved payment methods (#642). Stripe.js cannot load here, so a
            // stand-in mounts a placeholder in Stripe's place and the setup
            // request is answered locally; the server is asked nothing else.
            await page
                .getByRole('button', {
                    name: 'Remove Visa ending 4242',
                    exact: true,
                })
                .click();
            await expect(page.getByRole('alertdialog')).toContainText(
                'autopay will turn off',
            );
            await capture(screen, 'remove-default', width, true);
            await page.keyboard.press('Escape');
            await page
                .getByRole('button', {
                    name: 'Remove Bank account ending 6789',
                    exact: true,
                })
                .click();
            await capture(screen, 'remove-other', width, true);
            await page.keyboard.press('Escape');

            await page.route('**/payment-methods/setup', (route) =>
                route.fulfill({
                    status: 201,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        client_secret: 'seti_layout_secret_synthetic',
                    }),
                }),
            );
            await page
                .getByRole('button', {
                    name: 'Add payment method',
                    exact: true,
                })
                .click();
            const adding = page.getByRole('dialog');
            await expect(adding).toBeVisible();
            await capture(screen, 'add-consent', width, true);
            await adding.getByRole('checkbox').check();
            await adding
                .getByRole('button', { name: 'Continue', exact: true })
                .click();
            await expect(
                adding.getByRole('button', { name: 'Save payment method' }),
            ).toBeVisible();
            await expect(
                adding.getByLabel('Payment method details'),
            ).toContainText('Stripe form placeholder');
            await capture(screen, 'add-form', width, true);
            await adding
                .getByRole('button', { name: 'Save payment method' })
                .click();
            await expect(adding.getByRole('alert')).toContainText(
                'Your card was declined',
            );
            await capture(screen, 'add-refused', width, true);
            await page.keyboard.press('Escape');
        }

        if (screen === 'autopay_billing_off') {
            await page
                .getByRole('button', { name: 'Turn on autopay', exact: true })
                .click();
            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await dialog.getByRole('checkbox').check();
            await capture(screen, 'consent-dialog', width, true);
            await page.keyboard.press('Escape');
        }

        if (screen === 'autopay_portal_will') {
            await expect(
                page.getByRole('heading', { name: /^Autopay on / }),
            ).toBeVisible();
        }

        if (screen === 'autopay_portal_over') {
            await expect(
                page.getByRole('heading', {
                    name: 'This invoice won’t be charged automatically',
                }),
            ).toBeVisible();
        }

        if (screen === 'autopay_portal_failed') {
            await expect(
                page.getByRole('heading', {
                    name: 'Autopay couldn’t charge your card',
                }),
            ).toBeVisible();
        }

        if (screen === 'autopay_settings') {
            await expect(
                page.getByRole('heading', {
                    name: 'Autopay',
                    exact: true,
                    level: 2,
                }),
            ).toBeVisible();
            await expect(
                page.getByText(/over limit, not charged/),
            ).toBeVisible();
            await page
                .getByRole('button', { name: 'Change limit', exact: true })
                .click();
            const dialog = page.getByRole('dialog');
            await dialog
                .getByLabel('How did the client agree to autopay?')
                .fill('SyntheticAttestation'.repeat(20));
            await capture(screen, 'change-limit', width, true);
            await page.keyboard.press('Escape');
            await page
                .getByRole('button', { name: 'Turn off autopay', exact: true })
                .click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'turn-off', width, true);
            await page.keyboard.press('Escape');
        }

        if (screen === 'autopay_portal_closed') {
            await expect(
                page.getByText(/Your card was not charged for this one/),
            ).toBeVisible();
        }

        if (screen === 'autopay_invoice_held') {
            await page
                .getByRole('button', {
                    name: 'Close out this attempt',
                    exact: true,
                })
                .click();
            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await expect(
                dialog.getByText(/never sends a charge/),
            ).toBeVisible();
            await dialog
                .getByLabel('What did you check?')
                .fill('SyntheticCheckedNote'.repeat(12));
            await capture(screen, 'close-out-not-charged', width, true);
            await dialog
                .getByRole('radio', { name: 'The client was charged' })
                .check();
            await dialog
                .getByLabel('PaymentIntent id')
                .fill('pi_'.concat('SyntheticIntent'.repeat(12)));
            await capture(screen, 'close-out-charged', width, true);
            await page.keyboard.press('Escape');
        }

        if (screen === 'autopay_invoice_closed') {
            await expect(
                page.getByText(/Left for manual collection/),
            ).toBeVisible();
            await expect(
                page.getByText(/Closed out by Synthetic Layout Owner/),
            ).toBeVisible();
        }

        if (
            screen === 'autopay_settings' ||
            screen === 'autopay_invoice_will'
        ) {
            await expect(
                page.getByText(/the Stripe connection needs attention/),
            ).toBeVisible();
            await expect(
                page.getByRole('link', { name: 'Open payments settings' }),
            ).toBeVisible();
        }

        if (screen === 'autopay_invoice_will') {
            await page
                .getByRole('button', {
                    name: 'Skip autopay for this invoice',
                    exact: true,
                })
                .click();
            await expect(page.getByRole('alertdialog')).toBeVisible();
            await capture(screen, 'skip', width, true);
            await page.keyboard.press('Escape');
        }

        if (screen === 'autopay_invoice_failed') {
            await expect(
                page.getByText(/Not retried; payment reminders resume/),
            ).toBeVisible();
        }

        if (screen === 'autopay_invoice_skipped') {
            await expect(
                page.getByText(/Skipped by Synthetic Layout Owner/),
            ).toBeVisible();
        }
    }

    async function checkLight(screen, width) {
        await page.waitForLoadState('networkidle');
        const body = await page.locator('body').innerText();

        for (const forbidden of [
            'Private note',
            'billing_rate',
            'approval_source',
        ]) {
            if (body.includes(forbidden)) {
                failures.push(`${screen} at ${width}px prints "${forbidden}".`);
            }
        }

        if (screen === 'light_my_work') {
            await expect(
                page.getByRole('heading', { name: 'My work', level: 1 }),
            ).toBeVisible();
            await expect(
                page.locator('[data-test="light-workspace"]'),
            ).toBeVisible();
            const work = 'SyntheticInheritedWork'.repeat(12);
            await page
                .getByLabel('What did you do?', { exact: true })
                .fill(work);
            await page
                .getByRole('switch', { name: 'Visible to client' })
                .click();
            await expect(
                page.locator('p').filter({ hasText: work }),
            ).toHaveCount(1);
            await capture(screen, 'inherited-preview', width, false);
            await page
                .getByLabel('Client-facing description (optional)', {
                    exact: true,
                })
                .fill('Synthetic client override');
            await expect(
                page.getByText('Synthetic client override', { exact: true }),
            ).toBeVisible();
            await capture(screen, 'override-preview', width, false);
            await page
                .getByRole('switch', { name: 'Visible to client' })
                .click();
            await expect(
                page.getByText('Client preview', { exact: true }),
            ).toHaveCount(0);
        }

        if (screen === 'light_submissions') {
            await expect(
                page.getByRole('heading', {
                    name: 'Submit for review',
                    level: 1,
                }),
            ).toBeVisible();
            await expect(page.getByText('Disputed').first()).toBeVisible();
        }

        if (screen === 'light_timesheet') {
            await expect(
                page.getByRole('heading', {
                    name: 'Approved timesheet',
                    level: 1,
                }),
            ).toBeVisible();
            await expect(page.locator('tbody tr')).toHaveCount(2);
            await expect(
                page.getByRole('link', { name: /Download CSV/ }),
            ).toBeVisible();
            await expect(
                page.getByRole('link', { name: /Download PDF/ }),
            ).toBeVisible();
        }

        if (screen === 'light_invitation') {
            await page
                .getByLabel('The client you bill for this work')
                .fill('SyntheticClientName'.repeat(6));
            await capture(screen, 'filled', width, false);
        }
    }

    // The command palette (--palette), read as four people on four pages: an
    // owner with no client in context, an owner on a client, a member scoped to
    // one project, and the client contact in the portal. For each: the palette at
    // rest (commands and recent items), a search that reaches every kind that
    // person may see, the keyboard sheet, and the checks the layout cannot see for
    // itself: nothing a person may not do is offered, the dialog stays inside the
    // window with unbroken names, the list is operable from the keyboard, the
    // result count is announced, and axe finds nothing serious or critical inside
    // the dialog.
    async function checkPalette(screen, width) {
        await page.waitForLoadState('networkidle');

        const manager =
            screen === 'palette_owner' || screen === 'palette_owner_client';
        const portal = screen === 'palette_portal';
        const trigger = page
            .locator('header')
            .getByRole('button', { name: 'Search', exact: true });
        const dialog = page.getByRole('dialog', { name: 'Search' });

        async function dialogChecks(label) {
            const box = await page.getByRole('dialog').first().boundingBox();

            if (!box || box.x < 0 || box.x + box.width > width + 0.5) {
                failures.push(
                    `${screen}/${label} at ${width}px: the dialog leaves the window (${JSON.stringify(box)}).`,
                );
            }

            const axe = await axeScan(page)
                .include('[role="dialog"]')
                .analyze();
            const serious = axe.violations
                .filter((violation) =>
                    ['serious', 'critical'].includes(violation.impact ?? ''),
                )
                .map(
                    (violation) =>
                        `${violation.id} (${violation.impact}: ${violation.nodes
                            .slice(0, 3)
                            .map((node) => node.target.join(' '))
                            .join(', ')})`,
                );

            if (serious.length > 0) {
                failures.push(
                    `${screen}/${label} at ${width}px: axe in the dialog: ${serious.join('; ')}`,
                );
            }
        }

        await trigger.click();
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByText('Commands', { exact: true }),
        ).toBeVisible();
        const status = dialog.getByRole('status');
        await expect(status).toContainText('available. Type to search.');

        // At rest: what this person may do, and nothing they may not.
        const atRest = await dialog.innerText();
        const expectAtRest = (text, present) => {
            if (atRest.includes(text) !== present) {
                failures.push(
                    `${screen}/empty at ${width}px: "${text}" is ${present ? 'missing' : 'offered'}.`,
                );
            }
        };

        expectAtRest('Switch workspace', true);
        expectAtRest('Keyboard shortcuts', true);
        expectAtRest('Go to Revenue', manager);
        expectAtRest('Go to Payments', manager);
        expectAtRest('New invoice draft', manager);
        expectAtRest('Log time', !portal);
        expectAtRest('Pay an invoice', portal);
        expectAtRest('Billing', portal);

        if (manager) {
            await expect(
                dialog.getByText('Recent', { exact: true }),
            ).toBeVisible();
        }

        await capture(screen, 'empty', width, false);
        await dialogChecks('empty');

        // Operable from the keyboard alone: the highlighted row moves.
        const input = dialog.getByRole('combobox', {
            name: 'Search and commands',
        });
        await expect(input).toBeFocused();
        const selected = dialog.locator('[cmdk-item][aria-selected="true"]');
        const before = await selected.first().innerText();
        await page.keyboard.press('ArrowDown');
        const after = await selected.first().innerText();

        if (before === after) {
            failures.push(
                `${screen}/empty at ${width}px: ArrowDown did not move the highlight.`,
            );
        }

        // A search that reaches every kind this person may see.
        await input.fill('probe');
        await expect(status).toContainText(/\d+ results?\./);

        for (const heading of [
            'Agreements',
            'Proposals',
            'Files',
            'Time',
            ...(portal ? [] : ['Expenses']),
        ]) {
            if ((await dialog.getByText(heading, { exact: true }).count()) === 0) {
                failures.push(
                    `${screen}/results at ${width}px: "${heading}" is missing from: ${(await dialog.innerText()).replace(/\s+/g, ' ').slice(0, 300)}`,
                );
            }
        }

        for (const heading of ['Contacts', 'Portal users']) {
            const count = await dialog
                .getByText(heading, { exact: true })
                .count();

            if (count > 0 !== manager) {
                failures.push(
                    `${screen}/results at ${width}px: "${heading}" is ${count > 0 ? 'offered' : 'missing'}.`,
                );
            }
        }

        if (
            portal &&
            (await dialog.getByText('Expenses', { exact: true }).count()) > 0
        ) {
            failures.push(
                `${screen}/results at ${width}px: Expenses reach the portal.`,
            );
        }

        await capture(screen, 'results', width, false);
        await dialogChecks('results');

        // A typed word matches a command locally and shows it above the records.
        await input.fill(portal ? 'pay' : 'log');
        await expect(
            dialog.getByText('Commands', { exact: true }),
        ).toBeVisible();
        await capture(screen, 'command-match', width, false);

        // Escape closes it; the shortcut sheet opens on a question mark.
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await page.keyboard.press('?');
        const sheet = page.getByRole('dialog', { name: 'Keyboard shortcuts' });
        await expect(sheet).toBeVisible();
        await capture(screen, 'shortcuts', width, false);
        await dialogChecks('shortcuts');
        await page.keyboard.press('Escape');
        await expect(sheet).toBeHidden();
    }

    // "My work" and the portal home (--work-portal). Both are read as the
    // people they are for: a member who is not an owner or admin, and a client
    // contact. The member's page must carry no price however it is read; the
    // client's page must carry the Pay button, the estimate and nothing that is
    // workspace-internal, and no approval queue (slice 8).
    async function checkWorkPortal(screen, width) {
        await page.waitForLoadState('networkidle');

        if (screen === 'my_work') {
            await expect(
                page.getByRole('heading', { name: 'My work', level: 1 }),
            ).toBeVisible();
            await expect(
                page.getByRole('region', { name: 'Overdue' }),
            ).toBeVisible();
            await expect(
                page.getByRole('combobox', { name: /^Status of / }).first(),
            ).toBeVisible();
            await expect(
                page
                    .getByRole('link', { name: 'My work', exact: true })
                    .first(),
            )
                .toHaveAttribute('aria-current', 'page')
                .catch(() => undefined);
            const body = await page.locator('body').innerText();

            for (const forbidden of [
                '987654',
                '765432',
                '9,876',
                '7,654',
                'Invoices',
                'Finance',
                'Revenue',
            ]) {
                if (body.includes(forbidden)) {
                    failures.push(
                        `my_work at ${width}px prints "${forbidden}".`,
                    );
                }
            }

            // The raw stored status never reaches a reader.
            for (const raw of ['in_progress', 'invoiced_', 'billing_']) {
                if (body.includes(raw)) {
                    failures.push(
                        `my_work at ${width}px prints the stored value "${raw}".`,
                    );
                }
            }
        }

        if (screen === 'portal_home') {
            await expect(
                page.locator('[data-slot="card-title"]', {
                    hasText: 'Balance',
                }),
            ).toBeVisible();
            await expect(
                page.getByRole('link', {
                    name: /^Pay .*, invoice PAY-SYNTHETIC/,
                }),
            ).toHaveAttribute(
                'href',
                'https://squareupsandbox.com/pay-invoice/inv_fixture_pay',
            );
            await expect(
                page.getByRole('region', { name: 'Next invoice (estimate)' }),
            ).toBeVisible();
            await expect(
                page.getByText(/is still deferred|of work is still deferred/),
            ).toBeVisible();
            // "To approve" (slice 8): the contact holds the permission, so the
            // section is there with this month and last month, hours as time and
            // never as money, and no receipt.
            const toApprove = page.locator('[data-slot="to-approve"]');
            await expect(toApprove).toBeVisible();
            await expect(
                toApprove.locator('[data-slot="card-title"]'),
            ).toHaveText('To approve');
            await expect(toApprove.getByRole('region')).toHaveCount(2);
            const approveButtons = toApprove.getByRole('button', {
                name: /^Approve .* from /,
            });
            await expect(approveButtons).toHaveCount(2);

            // A checkmark icon on every approve control, and never a filled one:
            // the page's one filled button is Pay.
            for (const button of await approveButtons.all()) {
                await expect(button.locator('svg.lucide-check')).toHaveCount(1);
                await expect(button).not.toHaveClass(/bg-primary/);
            }

            for (const summary of await toApprove
                .getByText(/^Show the \d+ rows?$/)
                .all()) {
                await summary.click();
            }

            await expect(
                toApprove
                    .getByRole('button', {
                        name: /^Approve Synthetic last month/,
                    })
                    .first(),
            ).toBeVisible();
            await expect(
                toApprove.getByText(/Your note: Synthetic dispute note/),
            ).toBeVisible();
            await expect(toApprove).not.toContainText(/987654|9,876/);
            // The dispute form open, with a note that will not break.
            await toApprove
                .getByRole('button', { name: /^Dispute Synthetic last month/ })
                .first()
                .click();
            await toApprove
                .getByLabel('Note for your provider (optional)')
                .fill('SyntheticDisputeNote'.repeat(12));
            const body = await page.locator('body').innerText();

            for (const forbidden of [
                '987654',
                'Synthetic internal note',
                'subcontractor',
            ]) {
                if (body.toLowerCase().includes(forbidden.toLowerCase())) {
                    failures.push(
                        `portal_home at ${width}px prints "${forbidden}".`,
                    );
                }
            }
        }
    }

    // The revenue screens draw after the first paint: the chart is a lazy
    // chunk, and the retainer meters are a deferred prop. Wait for both so a
    // screenshot shows the screen a reader sees, not its skeleton.
    async function settleRevenueScreen(screen) {
        await page.waitForLoadState('networkidle');

        if (screen === 'dashboard' || screen === 'client_overview') {
            await expect(
                page.locator('[data-slot="revenue-chart-table"]'),
            ).toBeAttached();
            await expect(
                page.locator('.recharts-surface').first(),
            ).toBeVisible();
        }

        if (screen === 'workspace_clients') {
            await expect(page.locator('[data-slot="roster"]')).toBeVisible();
            await expect(
                page.locator('[data-slot="retainer-meter"]:visible').first(),
            ).toBeVisible();
            // The meters are a deferred read: wait for it, not its placeholder.
            await expect(page.getByText('Reading hours…')).toHaveCount(0);
        }

        if (screen === 'client_overview') {
            await expect(
                page
                    .locator(
                        '[data-slot="this-period"] [data-slot="retainer-meter"]',
                    )
                    .first(),
            ).toBeVisible();
        }
    }

    async function captureRevenueStates(screen, width) {
        if (screen === 'dashboard' || screen === 'client_overview') {
            await page.getByRole('button', { name: 'Show as table' }).click();
            await expect(
                page.locator('[data-slot="revenue-chart-table"]'),
            ).not.toHaveClass(/sr-only/);
            await capture(screen, 'table', width, false);
            await page.getByRole('button', { name: 'Hide table' }).click();
            await page.getByRole('button', { name: 'Collected' }).click();
            await expect(
                page.getByRole('button', { name: 'Collected' }),
            ).toHaveAttribute('aria-pressed', 'true');
            await page.waitForLoadState('networkidle');
            await capture(screen, 'collected', width, false);
        }

        if (screen === 'workspace_clients') {
            await page
                .getByRole('searchbox', { name: 'Search clients' })
                .fill('Synthetic');
            await page.waitForLoadState('networkidle');
            await capture(screen, 'searched', width, false);
        }
    }

    // Every capture is checked in both themes. The theme follows the browser's
    // colour scheme live (appearance.ts listens to the media query), so an open
    // dialog or menu stays open across the switch and is checked in both.
    // A caller that has already put the page in dark mode (the invoice
    // document) is checked in dark only, and keeps its own light capture.
    async function capture(screen, state, width, measuredOnly = false) {
        await settleStyles(page);
        await page.evaluate(() => window.scrollTo(0, 0));
        const startsDark = await page.evaluate(() =>
            document.documentElement.classList.contains('dark'),
        );

        if (startsDark) {
            await captureTheme(screen, state, width, measuredOnly, 'dark', '');

            return;
        }

        await captureTheme(screen, state, width, measuredOnly, 'light', '');
        await page.emulateMedia({ colorScheme: 'dark' });
        await expect(page.locator('html')).toHaveClass(/dark/);
        await settleStyles(page);

        try {
            await captureTheme(
                screen,
                state,
                width,
                measuredOnly,
                'dark',
                '-dark',
            );
        } finally {
            await page.emulateMedia({ colorScheme: 'light' });
            await expect(page.locator('html')).not.toHaveClass(/dark/);
            await settleStyles(page);
        }
    }

    // The theme switch changes colours on every element; axe samples the
    // computed colour of whatever is on screen at that instant, so wait until
    // the styles have been recalculated and no transition is still running.
    async function settleStyles(page) {
        await page.evaluate(() => document.fonts.ready);
        await page.evaluate(
            () =>
                new Promise((resolve) =>
                    requestAnimationFrame(() => requestAnimationFrame(resolve)),
                ),
        );
        await page
            .waitForFunction(() =>
                document
                    .getAnimations()
                    .every((animation) => animation.playState !== 'running'),
            )
            .catch(() => undefined);
    }

    async function captureTheme(
        screen,
        state,
        width,
        measuredOnly,
        theme,
        suffix,
    ) {
        const metrics = await page.evaluate(() => {
            const header = document.querySelector('header');
            const row = header?.firstElementChild;
            const rect = row?.getBoundingClientRect();

            return {
                viewport: window.innerWidth,
                documentWidth: document.documentElement.scrollWidth,
                navbarHeight: rect?.height ?? null,
                navbarBoxes: row
                    ? Array.from(row.children).map((child) => {
                          const bounds = child.getBoundingClientRect();

                          return {
                              label: (
                                  child.getAttribute('aria-label') ||
                                  child.textContent ||
                                  child.tagName
                              )
                                  .trim()
                                  .slice(0, 24),
                              left: Math.round(bounds.left),
                              right: Math.round(bounds.right),
                          };
                      })
                    : [],
                navbarChildCenters: row
                    ? Array.from(row.children)
                          .map((child) => {
                              const bounds = child.getBoundingClientRect();

                              return bounds.width && bounds.height
                                  ? bounds.top + bounds.height / 2
                                  : null;
                          })
                          .filter((center) => center !== null)
                    : [],
            };
        });
        const centers = metrics.navbarChildCenters;
        const passes =
            metrics.documentWidth === width &&
            metrics.navbarHeight === 48 &&
            centers.length > 0 &&
            Math.max(...centers) - Math.min(...centers) <= 1;
        // Radius, padding and font size come from the cascade, so they are
        // checked here and not in jsdom: cards against the spec tokens, one
        // filled button per page, no bordered link in a card, every action
        // button named. Then axe, at every impact: any violation fails, on
        // every screen and in both themes. Only the advisory consistency
        // risk (a text button without an icon) is reported without failing.
        const uiRisks = await uiConsistencyRisks(page);
        const uiErrors = uiRisks.filter((risk) => risk.severity === 'error');
        const axeResult = await axeScan(page).analyze();
        const axeFindings = axeResult.violations.map(
            (violation) =>
                `${violation.id} (${violation.impact}, ${violation.nodes.length} nodes: ${violation.nodes
                    .slice(0, 3)
                    .map(
                        (node) =>
                            `${node.target.join(' ')} [${node.html.slice(0, 140)}]`,
                    )
                    .join(', ')})`,
        );
        const screenshot = `${screen}-${state}-${width}${suffix}.png`;
        await page.screenshot({
            path: path.join(artifacts, screenshot),
            fullPage: !(screen === 'task_list' && state.startsWith('create-')),
            animations: 'disabled',
        });
        results.push({
            screen,
            state,
            width,
            theme,
            measuredOnly,
            passes,
            ...metrics,
            ui: uiRisks,
            axe: axeFindings,
            axeDetail: axeResult.violations.map((violation) => ({
                id: violation.id,
                impact: violation.impact,
                help: violation.help,
                nodes: violation.nodes.map((node) => ({
                    target: node.target.join(' '),
                    summary: node.failureSummary?.split('\n').slice(0, 3),
                })),
            })),
            screenshot,
        });
        const where = `${screen}/${state} at ${width}px (${theme})`;

        if (!passes && !measuredOnly) {
            failures.push(`${where}: overflow or navbar no longer one row.`);
        }

        if (uiErrors.length > 0) {
            failures.push(
                `${where}: UI consistency: ${uiErrors
                    .slice(0, 5)
                    .map((risk) => `${risk.rule} ${risk.detail}`)
                    .join('; ')}`,
            );
        }

        if (axeFindings.length > 0) {
            failures.push(`${where}: axe: ${axeFindings.join('; ')}`);
        }
    }

    for (const width of widths) {
        await page.setViewportSize({ width, height: 1000 });

        for (const screen of packagesOnly
            ? [
                  'packages_list',
                  'packages_requests',
                  'packages_new',
                  'packages_editor',
                  'packages_editor_blocked',
                  'packages_editor_live',
                  'packages_catalog',
                  'packages_public',
                  'packages_public_short',
                  'packages_portal_services',
                  'packages_portal_review',
                  'packages_portal_checkout_estimate',
                  'packages_portal_checkout_invoice',
                  'packages_operator_agreement',
                  'packages_portal_cancel',
                  'packages_portal_cancel_pending',
                  'packages_portal_cancel_scheduled',
                  'packages_operator_cancellation',
                  'packages_editor_moves',
                  'packages_move',
                  'packages_portal_move_notice',
              ]
            : paletteOnly
            ? ['palette_owner', 'palette_owner_client', 'palette_member', 'palette_portal']
            : autopayOnly
            ? [
                  'autopay_billing',
                  'autopay_billing_off',
                  'autopay_portal_will',
                  'autopay_portal_over',
                  'autopay_portal_failed',
                  'autopay_settings',
                  'autopay_invoice_will',
                  'autopay_invoice_failed',
                  'autopay_invoice_skipped',
                  'autopay_invoice_held',
                  'autopay_invoice_closed',
                  'autopay_portal_closed',
              ]
            : lightOnly
              ? [
                    'light_my_work',
                    'light_submissions',
                    'light_timesheet',
                    'light_invitation',
                ]
              : reviewersOnly
                ? ['reviewer_queue', 'reviewer_grants']
                : sharedProjectsOnly
                  ? [
                        'shared_index',
                        'shared_host',
                        'shared_participant',
                        'shared_invitation',
                    ]
                  : invoiceDocumentOnly
                    ? [
                          'document_invoice',
                          'document_portal',
                          'document_proforma',
                      ]
                    : paymentsOnly
                      ? ['payments']
                      : workPortalOnly
                        ? ['my_work', 'portal_home']
                        : invoiceSendOnly
                          ? ['invoice']
                          : invoiceHistoryOnly
                            ? ['draft_time']
                            : invoiceRecoveryOnly
                              ? [
                                    'invoice',
                                    'client_invoices',
                                    'draft_time',
                                    'time',
                                    'draft_invoice',
                                    'invoice_review',
                                ]
                              : receiptsOnly
                                ? ['receipts']
                                : projectsOnly
                                  ? ['settings']
                                  : schedulesOnly
                                    ? ['expense_schedules']
                                    : expensesOnly
                                      ? ['expenses']
                                      : workspacesOnly
                                        ? ['selector']
                                        : credentialsOnly
                                          ? ['mcp_setup']
                                          : invoiceActionsOnly
                                            ? [
                                                  'invoice',
                                                  'invoice_review',
                                                  'draft_invoice',
                                                  'draft_time',
                                              ]
                                            : engagementOnly
                                              ? [
                                                    'client_agreements',
                                                    'agreement',
                                                    'project_page',
                                                    'client_overview',
                                                ]
                                              : disputesOnly
                                                ? ['invoice', 'square_portal']
                                                : taskLookupsOnly
                                                  ? ['task_editor']
                                                  : tasksOnly
                                                    ? [
                                                          'task_list',
                                                          'task_project',
                                                          'task_editor',
                                                          'task_portal',
                                                      ]
                                                    : historyOnly
                                                      ? [
                                                            'history_index',
                                                            'history_discussion',
                                                            'history_invoice',
                                                        ]
                                                      : portalOnly
                                                        ? ['settings']
                                                        : correctionOnly
                                                          ? ['invoice_review']
                                                          : squareOnly
                                                            ? [
                                                                  'square_explore',
                                                                  'square_invoice',
                                                                  'square_portal',
                                                              ]
                                                            : remindersOnly
                                                              ? [
                                                                    'reminder_invoice',
                                                                    'settings',
                                                                ]
                                                              : revenueOnly
                                                                ? [
                                                                      'dashboard',
                                                                      'workspace_clients',
                                                                      'client_overview',
                                                                  ]
                                                                : timeOnly
                                                                  ? [
                                                                        'time',
                                                                        'draft_time',
                                                                    ]
                                                                  : backlogOnly
                                                                    ? [
                                                                          'agreement',
                                                                      ]
                                                                    : [
                                                                          'mcp_setup',
                                                                          'invoice',
                                                                          'invoice_review',
                                                                          'reminder_invoice',
                                                                          'settings',
                                                                          'draft_invoice',
                                                                          'draft_time',
                                                                          'proposal',
                                                                          'proposal_acceptance',
                                                                          'client_agreements',
                                                                          'client_invoices',
                                                                          'dashboard',
                                                                          'workspace_clients',
                                                                          'workspace_invoices',
                                                                          'workspace_time',
                                                                          'workspace_finance',
                                                                          'time',
                                                                          'expenses',
                                                                          'receipts',
                                                                          'expense_schedules',
                                                                      ]) {
            if (
                resourceChromeOnly &&
                !['invoice', 'proposal', 'proposal_acceptance'].includes(screen)
            ) {
                continue;
            }

            const response = await page.goto(
                origin + fixture[portalOnly ? 'portal_settings' : screen],
            );
            expect(response.status()).toBe(200);
            await expect(page.locator('main'))
                .toBeVisible()
                .catch(async (error) => {
                    writeFileSync(
                        path.join(artifacts, `${screen}-failure.html`),
                        await page.content(),
                    );
                    await page.screenshot({
                        path: path.join(artifacts, `${screen}-failure.png`),
                        fullPage: true,
                    });

                    throw error;
                });

            if (invoiceDocumentOnly) {
                await checkInvoiceDocument(screen, width);

                continue;
            }

            if (resourceChromeOnly) {
                await expect(
                    page.locator('main').getByRole('link', { name: /^←/ }),
                ).toHaveCount(0);
                await expect(
                    page.locator('main').getByRole('heading', { level: 1 }),
                ).toBeVisible();

                if (screen === 'proposal_acceptance') {
                    await expect(page.locator('#signer-name')).toBeVisible();
                    await expect(
                        page.getByRole('button', {
                            name: 'Accept',
                            exact: true,
                        }),
                    ).toBeVisible();
                    await page
                        .locator('#signer-name')
                        .fill('SyntheticChromeSigner'.repeat(5));
                    await page
                        .locator('#signer-title')
                        .fill('SyntheticChromeTitle'.repeat(5));
                }

                await capture(screen, 'shared-shell', width);
                continue;
            }

            if (credentialsOnly) {
                await checkCredentials(width);

                continue;
            }

            if (paymentsOnly) {
                await checkPayments(width);

                continue;
            }

            if (paletteOnly) {
                await checkPalette(screen, width);

                continue;
            }

            if (taskLookupsOnly) {
                await capture(screen, 'seeded-options', width);
                const staffSearch = page.getByLabel(
                    'Find staff with project access',
                );
                const staffResponse = page.waitForResponse(
                    (response) =>
                        response.url().includes('/api/v1/workspaces/') &&
                        response.url().includes('/task-assignees?q=') &&
                        response.request().method() === 'GET',
                );
                await staffSearch.fill('27');
                const staff = await staffResponse;
                expect(staff.status()).toBe(200);
                const staffRows = await staff.json();
                expect(staffRows.data).toHaveLength(1);
                expect(Object.keys(staffRows.data[0]).sort()).toEqual([
                    'id',
                    'name',
                ]);
                expect(staffRows.data[0].name).toMatch(/27$/);
                await capture(screen, 'searched-assignee', width);

                for (const [label, pathPart, query] of [
                    [
                        'Find labels',
                        '/task-label-options',
                        'Synthetic lookup label',
                    ],
                    ['Find prerequisites', '/dependency-options', 'ZZZ'],
                    [
                        'Find contacts',
                        '/contact-responsibility-options',
                        'Synthetic lookup contact',
                    ],
                ]) {
                    const control = page.getByLabel(label, { exact: true });
                    const responsePromise = page.waitForResponse(
                        (response) =>
                            response.url().includes('/api/v1/workspaces/') &&
                            response.url().includes(pathPart) &&
                            response.url().includes('q=') &&
                            response.request().method() === 'GET',
                    );
                    await control.fill(query);
                    const response = await responsePromise;
                    expect(response.status()).toBe(200);
                    const result = await response.json();
                    expect(result.data.length).toBe(25);
                    expect(result.meta.next_cursor).toBeTruthy();
                    expect(result.next_href).toContain('/api/v1/');
                    await capture(screen, pathPart.slice(1) + '-search', width);
                    const nextResponse = page.waitForResponse(
                        (response) =>
                            response.url() === result.next_href &&
                            response.request().method() === 'GET',
                    );
                    await control
                        .locator('..')
                        .getByRole('button', {
                            name:
                                'Load more ' +
                                label.replace('Find ', '').toLowerCase(),
                            exact: true,
                        })
                        .click();
                    const continuation = await nextResponse;
                    expect(continuation.status()).toBe(200);
                    await expect(
                        control.locator('..').getByRole('button', {
                            name:
                                'Load more ' +
                                label.replace('Find ', '').toLowerCase(),
                            exact: true,
                        }),
                    ).toHaveCount(pathPart === '/dependency-options' ? 1 : 0);
                    await capture(
                        screen,
                        pathPart.slice(1) + '-continued',
                        width,
                    );
                }

                continue;
            }

            if (screen === 'task_list') {
                const createdTitle = `SyntheticTaskCreatedInBrowser${width}`;
                await expect(
                    page.getByRole('link', { name: 'Next tasks', exact: true }),
                ).toBeVisible();
                await page
                    .getByRole('link', { name: 'Next tasks', exact: true })
                    .click();
                await expect(
                    page.getByRole('link', {
                        name: 'Previous tasks',
                        exact: true,
                    }),
                ).toBeVisible();
                await expect(
                    page.getByRole('link', { name: 'Next tasks', exact: true }),
                ).toHaveCount(0);
                await capture(screen, 'last-page', width);
                await page
                    .getByRole('link', { name: 'Previous tasks', exact: true })
                    .click();
                await expect(
                    page.getByRole('link', { name: 'Next tasks', exact: true }),
                ).toBeVisible();
                await page
                    .getByRole('button', { name: 'New task', exact: true })
                    .click();
                await expect(page.getByRole('dialog')).toBeVisible();
                await capture(screen, 'create-empty', width);
                await page
                    .getByLabel('Title', { exact: true })
                    .fill(createdTitle);
                await page
                    .getByLabel('Description', { exact: true })
                    .fill('Synthetic create task description. '.repeat(20));
                await page
                    .getByLabel('Start date', { exact: true })
                    .fill('2026-11-01');
                await page
                    .getByLabel('Due date', { exact: true })
                    .fill('2026-11-02');
                await expect(page.getByRole('checkbox').first()).toBeVisible();
                await page.getByRole('checkbox').first().check();
                await page
                    .getByRole('button', { name: 'Create task', exact: true })
                    .scrollIntoViewIfNeeded();
                await capture(screen, 'create-dialog', width);

                const createPattern =
                    origin +
                    new URL(fixture.task_create, origin).pathname +
                    '*';
                const readPattern = origin + new URL(page.url()).pathname + '*';
                const writes = [];
                let loseWriteAnswer = true;
                let loseRead = true;
                const createHandler = async (route) => {
                    if (route.request().method() !== 'POST') {
                        return route.continue();
                    }

                    writes.push({
                        body: route.request().postDataJSON(),
                        key: route.request().headers()['idempotency-key'],
                    });

                    if (loseWriteAnswer) {
                        loseWriteAnswer = false;
                        const committed = await route.fetch();
                        expect(committed.status()).toBe(201);

                        return route.abort('failed');
                    }

                    return route.continue();
                };
                const readHandler = async (route) => {
                    if (
                        loseRead &&
                        route.request().method() === 'GET' &&
                        route.request().headers()['x-inertia-partial-data']
                    ) {
                        loseRead = false;

                        return route.abort('failed');
                    }

                    return route.continue();
                };
                await page.route(createPattern, createHandler);
                await page.route(readPattern, readHandler);
                await page
                    .getByRole('button', { name: 'Create task', exact: true })
                    .click();
                const check = page.getByRole('button', {
                    name: 'Check task save',
                    exact: true,
                });
                await expect(check).toBeEnabled();
                await expect(
                    page.getByLabel('Title', { exact: true }),
                ).toBeDisabled();
                await expect(
                    page.getByRole('combobox', {
                        name: 'Project',
                        exact: true,
                    }),
                ).toBeDisabled();
                await page.keyboard.press('Escape');
                await expect(page.getByRole('dialog')).toBeVisible();
                const unresolvedUrl = page.url();
                await page.evaluate(() => window.history.back());
                await expect(page.getByRole('alert')).toContainText(
                    'Check the original change before leaving this page.',
                );
                expect(page.url()).toBe(unresolvedUrl);
                await expect(page.getByRole('dialog')).toBeVisible();
                expect(writes).toHaveLength(1);
                await check.scrollIntoViewIfNeeded();
                await capture(screen, 'create-unknown', width);
                await check.click();
                await expect(page.getByRole('alert')).toContainText(
                    'saved, but current tasks could not be refreshed',
                );
                await expect(check).toBeEnabled();
                expect(writes).toHaveLength(2);
                expect(writes[1]).toEqual(writes[0]);
                await check.scrollIntoViewIfNeeded();
                await capture(screen, 'create-refresh-failed', width);
                await check.click();
                await expect(page.getByRole('dialog')).toHaveCount(0);
                expect(writes).toHaveLength(2);
                await expect(
                    page.getByRole('link', { name: createdTitle, exact: true }),
                ).toHaveCount(1);
                await capture(screen, 'created', width);
                await page.unroute(createPattern, createHandler);
                await page.unroute(readPattern, readHandler);
            }

            if (engagementOnly && screen === 'project_page') {
                // The per-project time form from the retired Operations
                // screen is this link, and it opens the sheet on the project.
                const logTime = page.getByRole('link', {
                    name: 'Log time',
                    exact: true,
                });
                await expect(logTime).toBeVisible();
                expect(await logTime.getAttribute('href')).toContain(
                    '?log_project=',
                );
                await capture(screen, 'log-time-link', width);
            }

            if (engagementOnly && screen === 'client_overview') {
                // The activity feed from the same screen is the last card.
                await expect(
                    page.getByText('Activity', { exact: true }),
                ).toBeVisible();
                await capture(screen, 'activity', width);
            }

            if (screen === 'task_project') {
                const allTasks = page.getByRole('link', {
                    name: 'View all tasks',
                    exact: true,
                });
                await expect(allTasks).toBeVisible();
                const allTasksHref = await allTasks.getAttribute('href');
                expect(allTasksHref).toContain('?project=');
                await allTasks.click();
                await expect(
                    page.getByRole('link', { name: 'Next tasks', exact: true }),
                ).toBeVisible();
                await capture(screen, 'project-filtered-list', width);
                await page.goto(origin + fixture.task_project);
            }

            if (screen === 'task_editor') {
                await expect(
                    page.locator(
                        'header [aria-label$="Client sections"]:visible',
                    ),
                ).toContainText('Tasks');
                await expect(page.locator('header')).not.toContainText(
                    'Select a client',
                );
                await expect(
                    page.getByRole('button', {
                        name: /^Remove SyntheticAssignee/,
                    }),
                ).toHaveCount(10);
                await expect(
                    page.getByText(
                        'More staff match. Refine the search to find them.',
                    ),
                ).toBeVisible();
                await capture(screen, 'editor', width);
                const version = await page.evaluate(() => {
                    const initial = document.querySelector('script[data-page]');

                    if (!initial?.textContent) {
                        throw new Error(
                            'The task page has no initial Inertia data.',
                        );
                    }

                    return JSON.parse(initial.textContent).props.task.version;
                });
                const revised = await context.request.patch(
                    origin + fixture.task_update,
                    {
                        data: { expected_version: version },
                        headers: {
                            'Sec-Fetch-Site': 'same-origin',
                            'Idempotency-Key': randomUUID(),
                        },
                        maxRedirects: 0,
                    },
                );

                expect(revised.status()).toBe(200);

                await page
                    .getByRole('button', { name: 'Save task', exact: true })
                    .click();
                await expect(page.getByRole('alert')).toContainText(
                    'This task has changed. Reload',
                );
                await capture(screen, 'stale-conflict', width);
            }

            if (screen === 'task_portal') {
                await expect(
                    page.getByRole('button', { name: 'New task', exact: true }),
                ).toHaveCount(0);
                await expect(page.getByText(/^SyntheticAssignee/)).toHaveCount(
                    0,
                );
                await page
                    .getByRole('link', { name: 'Next tasks', exact: true })
                    .click();
                await expect(page).toHaveURL(/\/portal\//);
                await expect(
                    page.getByRole('link', {
                        name: 'Previous tasks',
                        exact: true,
                    }),
                ).toBeVisible();
                await expect(
                    page.getByRole('button', { name: 'New task', exact: true }),
                ).toHaveCount(0);
                await capture(screen, 'last-page', width);
                await page
                    .getByRole('link', { name: 'Previous tasks', exact: true })
                    .click();
                await expect(
                    page.getByRole('link', { name: 'Next tasks', exact: true }),
                ).toBeVisible();
            }

            if (disputesOnly) {
                await expect(
                    page.getByText('Disputed', { exact: true }).first(),
                ).toBeVisible();
                await expect(
                    page.getByRole('button', {
                        name: 'Send reminder',
                        exact: true,
                    }),
                ).toHaveCount(0);
                await expect(
                    page.getByRole('button', {
                        name: 'Send invoice',
                        exact: true,
                    }),
                ).toHaveCount(0);

                if (screen === 'square_portal') {
                    await expect(
                        page.getByRole('link', {
                            name: 'View or pay in Square',
                            exact: true,
                        }),
                    ).toHaveCount(0);
                }
            }

            if (screen === 'square_portal') {
                await expect(
                    page.getByText('Still deferred', { exact: true }),
                ).toBeVisible();
                await expect(
                    page.getByText(/3 entries · 4.0333 hours/),
                ).toBeVisible();
            }

            if (screen === 'square_portal' && !disputesOnly) {
                // Paid in SVC while Square still has an open balance: there is
                // nothing left for the client to pay, so no pay link is offered
                // (InvoicePaymentOptions offers one only for a payable invoice).
                await expect(
                    page.getByRole('link', { name: /pay in square/i }),
                ).toHaveCount(0);
            } else if (screen.startsWith('square_') && !disputesOnly) {
                await expect(
                    page
                        .getByRole('link', {
                            name:
                                screen === 'square_explore'
                                    ? 'Open'
                                    : 'View or pay in Square',
                        })
                        .first(),
                ).toHaveAttribute(
                    'href',
                    'https://squareupsandbox.com/pay-invoice/inv_fixture_layout',
                );
            }

            if (screen === 'square_invoice') {
                await expect(page.getByRole('alert')).toContainText(
                    'Paid in SVC while Square still has an open balance',
                );
                await expect(
                    page.getByRole('link', { name: 'the Square dashboard' }),
                ).toHaveAttribute(
                    'href',
                    'https://squareupsandbox.com/dashboard/invoices/inv_fixture_layout',
                );

                // Synthetic provider responses exercise review/confirmation layout
                // without any network request to Square or ledger mutation.
                let recordable = false;
                const reviewPattern = '**/square-coverage/*/payments';
                await page.route(reviewPattern, async (route) => {
                    await route.fulfill({
                        json: {
                            data: {
                                invoice_id:
                                    '00000000-0000-4000-8000-000000000001',
                                invoice_number:
                                    'SYNTHETICCOVEREDINVOICE'.repeat(8),
                                invoice_version: 'a'.repeat(64),
                                balance_amount: 12345,
                                currency: 'USD',
                                square_invoice_id: 'inv_fixture_layout_covered',
                                square_invoice_number:
                                    'SYNTHETICCOVERED'.repeat(10),
                                payments: [
                                    {
                                        square_payment_id:
                                            'synthetic_payment_'.repeat(10),
                                        amount: 12345,
                                        refunded_amount: 0,
                                        currency: 'USD',
                                        received_on: '2030-02-01',
                                        reviewed_version: 'b'.repeat(64),
                                        recorded_payment_id: null,
                                        refusal: recordable
                                            ? null
                                            : 'This payment includes a refund and requires manual review.',
                                        record_href: recordable
                                            ? '/synthetic-covered-record'
                                            : null,
                                    },
                                ],
                            },
                        },
                    });
                });
                await page
                    .getByRole('button', {
                        name: 'Review payments',
                        exact: true,
                    })
                    .click();
                await expect(
                    page.getByText(
                        'This payment includes a refund and requires manual review.',
                        { exact: true },
                    ),
                ).toBeVisible();
                await capture(screen, 'covered-payment-refused', width);
                recordable = true;
                await page
                    .getByRole('button', {
                        name: 'Review payments',
                        exact: true,
                    })
                    .click();
                await page
                    .getByRole('button', {
                        name: 'Record this payment',
                        exact: true,
                    })
                    .click();
                await expect(page.getByRole('alertdialog')).toBeVisible();
                await capture(screen, 'covered-payment-confirm', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                await page.unroute(reviewPattern);
            }

            if (screen === 'reminder_invoice') {
                const card = page.locator('[data-slot="card"]').filter({
                    has: page.getByText('Payment reminders', { exact: true }),
                });
                await expect(
                    card.getByText(
                        'Automatic reminders are on for this client',
                        {
                            exact: false,
                        },
                    ),
                ).toBeVisible();
                await expect(card.getByRole('row')).toHaveCount(4);
            }

            if (screen === 'settings') {
                await expect(
                    page.getByLabel('Billing address', { exact: true }),
                ).toHaveValue('SyntheticAddressWithoutBreaks'.repeat(12));
                await expect(
                    page.getByLabel('Tax ID', { exact: true }),
                ).toHaveValue('SyntheticTaxIdentifier'.repeat(8));
                const historicalContact = page
                    .locator('summary')
                    .filter({ hasText: 'SyntheticContact'.repeat(6) });
                await historicalContact.click();
                await expect(
                    page.getByRole('button', {
                        name: 'Save contact',
                        exact: true,
                    }),
                ).toBeVisible();
                await expect(
                    page.getByText(
                        'Adding a contact does not grant portal access or send an invitation.',
                        { exact: false },
                    ),
                ).toBeVisible();
                await expect(
                    page.getByRole('switch', {
                        name: 'Automatically remind this client about unpaid invoices',
                    }),
                ).toBeChecked();
            }

            if (clientsOnly && screen === 'settings') {
                const restore = page.getByRole('button', {
                    name: 'Restore contact',
                    exact: true,
                });

                if (await restore.count()) {
                    await restore.click();
                    const summary = page
                        .locator('summary')
                        .filter({ hasText: 'SyntheticContact'.repeat(6) });
                    await expect(summary).not.toContainText('Archived');

                    if (
                        !(await summary.evaluate(
                            (element) => element.parentElement.open,
                        ))
                    ) {
                        await summary.click();
                    }

                    await expect(
                        page.getByRole('button', {
                            name: 'Archive contact',
                            exact: true,
                        }),
                    ).toBeVisible();
                }

                // Establish a real Inertia history entry before the unknown write.
                const previousSettingsUrl = page.url();
                await page
                    .getByRole('link', {
                        name: 'Newer invitations',
                        exact: true,
                    })
                    .click();
                await expect(page).not.toHaveURL(previousSettingsUrl);
                const activeSettingsUrl = page.url();

                const profileRequests = [];
                let profileReads = 0;
                const profilePage = (url) =>
                    url.pathname ===
                    new URL(origin + fixture.settings).pathname;
                const profileReadRoute = async (route) => {
                    if (
                        profileRequests.length === 3 &&
                        route
                            .request()
                            .headers()
                            ['x-inertia-partial-data']?.includes(
                                'company_profile',
                            )
                    ) {
                        profileReads++;

                        if (profileReads === 1) {
                            return route.abort('failed');
                        }
                    }

                    return route.fallback();
                };
                await page.route(profilePage, profileReadRoute);
                const profileRoute = async (route) => {
                    const request = route.request();

                    if (request.method() !== 'PATCH') {
                        return route.continue();
                    }

                    profileRequests.push({
                        url: request.url(),
                        method: request.method(),
                        body: request.postData(),
                        key: request.headers()['idempotency-key'],
                    });

                    if (profileRequests.length <= 2) {
                        return route.fulfill({
                            status: profileRequests.length === 1 ? 408 : 409,
                            json: {
                                message:
                                    'Synthetic original change needs checking.',
                            },
                        });
                    }

                    return route.continue();
                };
                await page.route('**/api/v1/**', profileRoute);
                await page
                    .getByLabel('Phone', { exact: true })
                    .first()
                    .fill('555-0100');
                await page
                    .getByRole('button', {
                        name: 'Save company profile',
                        exact: true,
                    })
                    .click();
                await expect(
                    page.getByRole('button', {
                        name: 'Check original change',
                        exact: true,
                    }),
                ).toBeVisible();
                await expect(
                    page.getByLabel('Internal company notes'),
                ).toBeDisabled();
                await capture(screen, 'profile-unknown-change', width);
                await page.evaluate(() => {
                    window.__svcHistoryRestored = false;
                    // oxlint-disable-next-line typescript/unbound-method -- restored and re-applied with the right `this` below
                    const originalPush = window.history.pushState;
                    window.history.pushState = function (...args) {
                        window.history.pushState = originalPush;
                        const result = originalPush.apply(this, args);
                        window.__svcHistoryRestored = true;

                        return result;
                    };
                    window.history.back();
                });
                await page.waitForFunction(
                    () => window.__svcHistoryRestored === true,
                );
                await expect(page).toHaveURL(activeSettingsUrl);
                await expect(
                    page.getByLabel('Phone', { exact: true }).first(),
                ).toHaveValue('555-0100');
                await expect(
                    page.getByLabel('Internal company notes'),
                ).toBeDisabled();
                await expect(
                    page.getByRole('button', {
                        name: 'Check original change',
                        exact: true,
                    }),
                ).toBeVisible();
                expect(profileRequests).toHaveLength(1);
                await capture(screen, 'profile-unknown-history-back', width);
                await page
                    .getByRole('button', {
                        name: 'Check original change',
                        exact: true,
                    })
                    .click();
                await expect(
                    page.getByRole('button', {
                        name: 'Check original change',
                        exact: true,
                    }),
                ).toBeEnabled();
                await expect(
                    page.getByLabel('Internal company notes'),
                ).toBeDisabled();
                expect(profileRequests[1]).toEqual(profileRequests[0]);
                await page
                    .getByRole('button', {
                        name: 'Check original change',
                        exact: true,
                    })
                    .click();
                await expect(
                    page.getByText(
                        'The change was recorded, but this page could not load it. Check the original change.',
                        { exact: true },
                    ),
                ).toBeVisible();
                await expect(
                    page.getByLabel('Internal company notes'),
                ).toBeDisabled();
                await capture(screen, 'profile-recorded-read-failed', width);
                expect(profileRequests[2]).toEqual(profileRequests[0]);
                await page
                    .getByRole('button', {
                        name: 'Check original change',
                        exact: true,
                    })
                    .click();
                await expect(
                    page.getByRole('button', {
                        name: 'Check original change',
                        exact: true,
                    }),
                ).toHaveCount(0);
                await expect(
                    page.getByLabel('Internal company notes'),
                ).toBeEnabled();
                expect(profileRequests).toHaveLength(3);
                expect(profileReads).toBe(2);
                await page.unroute('**/api/v1/**', profileRoute);
                await page.unroute(profilePage, profileReadRoute);

                const contactSummary = page
                    .locator('summary')
                    .filter({ hasText: 'SyntheticContact'.repeat(6) });

                if (
                    !(await contactSummary.evaluate(
                        (element) => element.parentElement.open,
                    ))
                ) {
                    await contactSummary.click();
                }

                await capture(screen, 'client-contact-form', width);
                await page
                    .getByRole('button', {
                        name: 'Archive contact',
                        exact: true,
                    })
                    .click();
                await expect(page.getByRole('alertdialog')).toBeVisible();
                await capture(screen, 'contact-archive-confirmation', width);
                await page
                    .getByRole('alertdialog')
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                await page
                    .getByRole('button', {
                        name: /^Current client/,
                    })
                    .click();
                await page
                    .getByRole('button', { name: 'Add client', exact: true })
                    .click();
                await expect(page.getByRole('dialog')).toBeVisible();
                await page
                    .getByRole('dialog')
                    .getByLabel('Name', { exact: true })
                    .fill('SyntheticNewClient'.repeat(8));
                await page
                    .getByRole('dialog')
                    .getByLabel('Billing email', { exact: true })
                    .fill('billing@example.test');
                await capture(screen, 'create-client-dialog', width);
                const clientRequests = [];
                const clientRoute = async (route) => {
                    const request = route.request();

                    if (request.method() !== 'POST') {
                        return route.continue();
                    }

                    clientRequests.push({
                        url: request.url(),
                        method: request.method(),
                        body: request.postData(),
                        key: request.headers()['idempotency-key'],
                    });

                    return route.fulfill({
                        status: clientRequests.length === 1 ? 408 : 403,
                        json: {
                            message: 'Synthetic client result is uncertain.',
                        },
                    });
                };
                await page.route('**/api/v1/**', clientRoute);
                await page
                    .getByRole('dialog')
                    .getByRole('button', { name: 'Add client', exact: true })
                    .click();
                await expect(
                    page
                        .getByRole('dialog')
                        .getByLabel('Name', { exact: true }),
                ).toBeDisabled();
                await expect(
                    page
                        .getByRole('dialog')
                        .getByRole('button', { name: 'Cancel', exact: true }),
                ).toBeEnabled();
                await page.keyboard.press('Escape');
                await expect(page.getByRole('dialog')).toHaveCount(0);
                await page
                    .getByRole('button', {
                        name: /^Current client/,
                    })
                    .click();
                await page
                    .getByRole('button', { name: 'Add client', exact: true })
                    .click();
                await expect(
                    page
                        .getByRole('dialog')
                        .getByLabel('Name', { exact: true }),
                ).toHaveValue('SyntheticNewClient'.repeat(8));
                await expect(
                    page
                        .getByRole('dialog')
                        .getByLabel('Name', { exact: true }),
                ).toBeDisabled();
                await capture(screen, 'create-client-unknown-change', width);
                await page
                    .getByRole('dialog')
                    .getByRole('button', {
                        name: 'Check original change',
                        exact: true,
                    })
                    .click();
                await expect(
                    page.getByRole('dialog').getByRole('button', {
                        name: 'Check original change',
                        exact: true,
                    }),
                ).toBeEnabled();
                expect(clientRequests[1]).toEqual(clientRequests[0]);
                await expect(
                    page
                        .getByRole('dialog')
                        .getByLabel('Name', { exact: true }),
                ).toBeDisabled();
                await page.unroute('**/api/v1/**', clientRoute);
                // Each viewport starts from its own synthetic dialog attempt.
                await page.goto(origin + fixture.portal_settings);
            }

            if (screen === 'history_index') {
                await expect(page.getByLabel('Search history')).toBeVisible();
                await expect(
                    page.getByRole('link', {
                        name: 'SyntheticHistoricalDiscussion'.repeat(12),
                    }),
                ).toBeVisible();
            }

            if (screen === 'history_discussion') {
                await expect(
                    page.getByRole('heading', { name: 'Related records' }),
                ).toBeVisible();
                await expect(page.locator('main script')).toHaveCount(0);
                await expect(
                    page.getByText('<script>Displayed as text only</script>', {
                        exact: false,
                    }),
                ).toBeVisible();
            }

            if (screen === 'history_invoice') {
                await expect(
                    page.getByRole('heading', { name: 'Invoice items' }),
                ).toBeVisible();
                await expect(
                    page.getByText('0.00400', { exact: true }),
                ).toHaveCount(3);
                await expect(
                    page.getByRole('button', {
                        name: /send|charge|collect|remind/i,
                    }),
                ).toHaveCount(0);
            }

            if (screen === 'proposal_acceptance') {
                await expect(page.locator('#signer-name')).toBeVisible();
                await expect(page.locator('#signer-title')).toBeVisible();
                await expect(
                    page.getByRole('button', { name: 'Accept', exact: true }),
                ).toBeVisible();
                await page
                    .locator('#signer-name')
                    .fill('SyntheticLayoutSigner'.repeat(8));
                await page
                    .locator('#signer-title')
                    .fill('SyntheticLayoutTitle'.repeat(8));
            }

            if (revenueScreens.has(screen)) {
                await settleRevenueScreen(screen);
            }

            if (workPortalOnly) {
                await checkWorkPortal(screen, width);
            }

            if (sharedProjectsOnly) {
                await checkSharedProjects(screen, width);
            }

            if (reviewersOnly) {
                await checkReviewers(screen, width);
            }

            if (packagesOnly) {
                await checkPackages(screen, width);
            }

            if (lightOnly) {
                await checkLight(screen, width);
            }

            if (autopayOnly) {
                await checkAutopay(screen, width);
            }

            if (screen !== 'task_editor') {
                await capture(screen, 'initial', width, false);
            }

            if (revenueOnly) {
                await captureRevenueStates(screen, width);
            }

            if (invoiceSendOnly) {
                await page
                    .getByRole('button', {
                        name: 'Send to client',
                        exact: true,
                    })
                    .click();
                const compose = page.getByRole('dialog');
                await compose
                    .getByLabel('Subject', { exact: true })
                    .fill('SyntheticComposeSubject'.repeat(8));
                const requests = [];
                await page.route(
                    '**/api/v1/workspaces/*/invoices/*/send',
                    async (route) => {
                        const request = route.request();
                        requests.push({
                            url: request.url(),
                            body: request.postData(),
                            key: request.headers()['idempotency-key'],
                        });
                        const count = requests.length;
                        const status =
                            count === 1 || count === 3
                                ? 409
                                : count === 2
                                  ? 408
                                  : 200;
                        await route.fulfill({
                            status,
                            json:
                                status !== 200
                                    ? {
                                          message:
                                              'Synthetic refused or uncertain send. Review the current invoice before confirming again.',
                                      }
                                    : {
                                          data: {
                                              id: new URL(
                                                  request.url(),
                                              ).pathname
                                                  .split('/')
                                                  .at(-2),
                                              version: 'f'.repeat(64),
                                              delivery: {
                                                  id: 'synthetic-send-outcome',
                                                  status:
                                                      count === 4
                                                          ? 'failed'
                                                          : 'sent',
                                                  error_summary:
                                                      count === 4
                                                          ? 'Synthetic known preparation failure.'
                                                          : null,
                                              },
                                          },
                                      },
                        });
                    },
                    { times: 5 },
                );
                // Prove the next confirmation adopts the authoritative read,
                // rather than either the stale attempt or receipt version.
                await page.route(
                    page.url(),
                    async (route) => {
                        const response = await route.fetch();
                        const data = await response.json();
                        data.props.version = 'b'.repeat(64);
                        await route.fulfill({ response, json: data });
                    },
                    { times: 1 },
                );
                await compose
                    .getByRole('button', { name: 'Send', exact: true })
                    .click();
                await expect(compose.getByRole('alert')).toContainText(
                    'Review its current details',
                );
                await expect(
                    compose.getByLabel('Subject', { exact: true }),
                ).toBeEnabled();
                expect(requests).toHaveLength(1);
                await capture(screen, 'send-initial-conflict', width);
                await compose
                    .getByRole('button', { name: 'Send', exact: true })
                    .click();
                await expect(
                    compose.getByRole('button', {
                        name: 'Check delivery',
                        exact: true,
                    }),
                ).toBeEnabled();
                expect(requests[1].key).not.toBe(requests[0].key);
                expect(JSON.parse(requests[1].body).expected_version).toBe(
                    'b'.repeat(64),
                );
                await compose
                    .getByRole('button', {
                        name: 'Check delivery',
                        exact: true,
                    })
                    .click();
                await expect.poll(() => requests.length).toBe(3);
                await expect(
                    compose.getByRole('button', {
                        name: 'Check delivery',
                        exact: true,
                    }),
                ).toBeEnabled();
                expect(requests[2]).toEqual(requests[1]);
                await expect(
                    compose.getByRole('button', {
                        name: 'Cancel',
                        exact: true,
                    }),
                ).toBeDisabled();
                await expect(
                    compose.getByLabel('Subject', { exact: true }),
                ).toBeDisabled();
                await capture(screen, 'send-uncertain-later-conflict', width);
                await page.route(page.url(), (route) => route.abort('failed'), {
                    times: 1,
                });
                await compose
                    .getByRole('button', {
                        name: 'Check delivery',
                        exact: true,
                    })
                    .click();
                await expect(
                    compose.getByRole('button', {
                        name: 'Refresh invoice',
                        exact: true,
                    }),
                ).toBeEnabled();
                expect(requests[3]).toEqual(requests[1]);
                await expect(compose.getByRole('alert')).toContainText(
                    'The message was not handed off, but the invoice could not refresh',
                );
                await capture(screen, 'send-failed-refresh-failure', width);
                await compose
                    .getByRole('button', {
                        name: 'Refresh invoice',
                        exact: true,
                    })
                    .click();
                await expect(
                    compose.getByRole('button', { name: 'Send', exact: true }),
                ).toBeEnabled();
                expect(requests).toHaveLength(4);
                await page.route(page.url(), (route) => route.abort('failed'), {
                    times: 1,
                });
                await compose
                    .getByRole('button', { name: 'Send', exact: true })
                    .click();
                await expect(
                    compose.getByRole('button', {
                        name: 'Refresh invoice',
                        exact: true,
                    }),
                ).toBeEnabled();
                expect(requests[4].key).not.toBe(requests[3].key);
                expect(JSON.parse(requests[4].body).expected_version).toBe(
                    JSON.parse(requests[0].body).expected_version,
                );
                await expect(compose.getByRole('alert')).toContainText(
                    'The message was sent, but the invoice could not refresh',
                );
                await capture(screen, 'send-accepted-refresh-failure', width);
                await compose
                    .getByRole('button', {
                        name: 'Refresh invoice',
                        exact: true,
                    })
                    .click();
                await expect(compose).toHaveCount(0);
                expect(requests).toHaveLength(5);
                continue;
            }

            if (invoiceRecoveryOnly) {
                if (screen === 'invoice') {
                    await page
                        .getByRole('button', {
                            name: 'Record payment',
                            exact: true,
                        })
                        .click();
                    await page
                        .getByLabel('Reference', { exact: true })
                        .fill('SyntheticOriginalReference'.repeat(8));
                    await checkInvoiceRecovery(
                        screen,
                        width,
                        'payment',
                        '**/api/v1/workspaces/*/payments',
                        page.getByRole('button', {
                            name: 'Record',
                            exact: true,
                        }),
                        page.getByLabel('Reference', { exact: true }),
                    );
                } else if (screen === 'client_invoices') {
                    const draft = page
                        .getByRole('form', { name: 'Draft invoice' })
                        .first();
                    await draft
                        .getByLabel('Invoice number', { exact: true })
                        .fill('SYNTHETIC-RECOVERY');
                    await draft
                        .getByLabel('Line description', { exact: true })
                        .fill('SyntheticUnbrokenInvoiceDescription'.repeat(10));
                    await draft
                        .getByLabel('Unit price (USD)', { exact: true })
                        .fill('123.45');
                    await checkInvoiceRecovery(
                        screen,
                        width,
                        'draft',
                        '**/api/v1/workspaces/*/invoices',
                        draft.getByRole('button', {
                            name: 'Draft invoice',
                            exact: true,
                        }),
                        draft.getByLabel('Invoice number', {
                            exact: true,
                        }),
                    );
                } else if (screen === 'draft_time' || screen === 'time') {
                    if (invoiceHistoryOnly) {
                        // Enter by Inertia so Back exercises same-document history,
                        // rather than the browser's separate beforeunload prompt.
                        await page.goto(origin + fixture.draft_invoice);
                        await page
                            .getByRole('link', {
                                name: 'Add time',
                                exact: true,
                            })
                            .click();
                        await expect(page).toHaveURL(
                            origin + fixture.draft_time,
                        );
                    }

                    if (screen === 'time') {
                        await page
                            .getByRole('button', {
                                name: 'Select time to invoice',
                                exact: true,
                            })
                            .click();
                    }

                    await page
                        .getByRole('checkbox', { name: / for invoice$/ })
                        .first()
                        .check();
                    await page
                        .getByRole('button', {
                            name: 'Review draft invoice',
                            exact: true,
                        })
                        .click();

                    if (screen === 'time') {
                        await page
                            .getByLabel('Invoice number', { exact: true })
                            .fill('SYNTHETIC-SELECTED-RECOVERY');
                    }

                    await checkInvoiceRecovery(
                        screen,
                        width,
                        'selection',
                        screen === 'time'
                            ? '**/api/v1/workspaces/*/invoices'
                            : '**/api/v1/workspaces/*/invoices/*/time',
                        page.getByRole('button', {
                            name:
                                screen === 'time'
                                    ? 'Create draft invoice'
                                    : 'Add time to draft',
                            exact: true,
                        }),
                        page.getByRole('button', {
                            name: 'Cancel',
                            exact: true,
                        }),
                    );
                } else if (screen === 'draft_invoice') {
                    await page
                        .getByRole('button', {
                            name: 'Change dates',
                            exact: true,
                        })
                        .click();
                    await page
                        .getByLabel('Due date', { exact: true })
                        .fill('2026-12-31');
                    await checkInvoiceRecovery(
                        screen,
                        width,
                        'dates',
                        '**/api/v1/workspaces/*/invoices/*/details',
                        page.getByRole('button', {
                            name: 'Save dates',
                            exact: true,
                        }),
                        page.getByLabel('Due date', { exact: true }),
                    );
                    // Issue lived on the retired Operations screen as well;
                    // this page's own button is the one left to recover.
                    await checkInvoiceRecovery(
                        screen,
                        width,
                        'issue',
                        '**/api/v1/workspaces/*/invoices/*/issue',
                        page.getByRole('button', {
                            name: 'Issue',
                            exact: true,
                        }),
                        null,
                    );
                } else if (screen === 'invoice_review') {
                    await page
                        .getByRole('button', {
                            name: 'Correct invoice',
                            exact: true,
                        })
                        .click();
                    await page
                        .getByLabel('Reason for correction', { exact: true })
                        .fill('SyntheticCorrectionReason'.repeat(10));
                    await checkInvoiceRecovery(
                        screen,
                        width,
                        'correction',
                        '**/api/v1/workspaces/*/invoices/*/correct',
                        page.getByRole('button', {
                            name: 'Save audited correction',
                            exact: true,
                        }),
                        page.getByLabel('Reason for correction', {
                            exact: true,
                        }),
                    );
                }

                continue;
            }

            if (engagementOnly && screen === 'client_agreements') {
                const proposalForm = page.getByRole('form', {
                    name: 'Draft proposal',
                });
                await proposalForm
                    .getByLabel('Proposal title', { exact: true })
                    .fill('SyntheticProposalTitle'.repeat(12));
                await proposalForm
                    .getByLabel('Line description', { exact: true })
                    .fill('SyntheticProposalLine'.repeat(12));
                await proposalForm
                    .getByLabel('Price (USD)', { exact: true })
                    .fill('1234.50');
                // Every field says what it is in a visible label, and the
                // schedule's cadence is the shared select, reading words
                // rather than the stored value.
                const scheduleForm = page
                    .getByRole('form', { name: /^Add billing schedule for / })
                    .first();
                await expect(
                    scheduleForm.getByText('Cadence', { exact: true }),
                ).toBeVisible();
                await expect(
                    scheduleForm.getByText('Next run', { exact: true }),
                ).toBeVisible();
                await expect(
                    scheduleForm.getByRole('combobox', { name: 'Cadence' }),
                ).not.toContainText('_');
                await scheduleForm
                    .getByLabel('Line description', { exact: true })
                    .fill('SyntheticRecurringLine'.repeat(12));
                await capture(screen, 'engagement-draft', width);
                await page
                    .getByRole('button', { name: 'Activate', exact: true })
                    .first()
                    .click();
                await expect(page.getByRole('dialog')).toBeVisible();
                await capture(screen, 'activation-confirmation', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
            }

            if (engagementOnly && screen === 'agreement') {
                await page
                    .getByRole('button', {
                        name: 'Rename this agreement',
                        exact: true,
                    })
                    .click();
                await capture(screen, 'rename', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                await page
                    .getByRole('button', { name: 'Edit terms', exact: true })
                    .click();
                await capture(screen, 'terms', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
            }

            if (projectsOnly && screen === 'settings') {
                const form = page
                    .locator('form')
                    .filter({
                        has: page.locator('input[aria-label^="Name of "]'),
                    })
                    .first();
                const name = form.locator('input[aria-label^="Name of "]');
                await name.fill(`Synthetic reconciled project ${width}`);
                await page.route(
                    origin + fixture.project_writes.PATCH[0],
                    async (route) => {
                        // The save reaches the real API; only its browser answer is lost.
                        const response = await route.fetch();
                        expect(response.status()).toBe(200);
                        await route.abort('failed');
                    },
                    { times: 1 },
                );
                await form
                    .getByRole('button', { name: 'Save project', exact: true })
                    .click();
                await expect(form.getByRole('alert')).toContainText(
                    'could not be reached',
                );
                await expect(name).toBeDisabled();
                await capture(screen, 'uncertain-save', width);
                await page.route(page.url(), (route) => route.abort('failed'), {
                    times: 1,
                });
                await form
                    .getByRole('button', {
                        name: 'Check project save',
                        exact: true,
                    })
                    .click();
                await expect(
                    form.getByRole('button', {
                        name: 'Refresh saved project',
                        exact: true,
                    }),
                ).toBeEnabled();
                await expect(name).toBeDisabled();
                await capture(screen, 'saved-refresh-failure', width);
                await form
                    .getByRole('button', {
                        name: 'Refresh saved project',
                        exact: true,
                    })
                    .click();
                await expect(name).toBeEnabled();
                await expect(name).toHaveValue(
                    `Synthetic reconciled project ${width}`,
                );
                await expect(form.getByRole('alert')).toHaveCount(0);
                await capture(screen, 'reconciled-save', width);
            }

            if (projectsOnly && screen === 'settings' && width === 1920) {
                const form = page
                    .locator('form')
                    .filter({
                        has: page.locator('input[aria-label^="Name of "]'),
                    })
                    .first();
                const name = form.locator('input[aria-label^="Name of "]');
                await name.fill('Synthetic browser edited project');
                const saved = page.waitForResponse(
                    (response) =>
                        response.request().method() === 'PATCH' &&
                        fixture.project_writes.PATCH.includes(
                            new URL(response.url()).pathname,
                        ),
                );
                await form
                    .getByRole('button', { name: 'Save project', exact: true })
                    .click();
                expect((await saved).status()).toBe(200);
                await expect(
                    page.getByLabel('Name of Synthetic browser edited project'),
                ).toBeVisible();
                const access = page
                    .getByRole('combobox', {
                        name:
                            'Access for ' + 'SyntheticProjectMember'.repeat(12),
                    })
                    .first();
                const granted = page.waitForResponse(
                    (response) =>
                        response.request().method() === 'PUT' &&
                        fixture.project_writes.PUT.includes(
                            new URL(response.url()).pathname,
                        ),
                );
                await access.click();
                await page
                    .getByRole('option', { name: 'Viewer', exact: true })
                    .click();
                expect((await granted).status()).toBe(200);
                await expect(access).toContainText('Viewer');
                await capture(screen, 'project-edited-and-granted', width);
                await page
                    .getByLabel('New project', { exact: true })
                    .fill('Synthetic browser created project');
                const created = page.waitForResponse(
                    (response) =>
                        response.request().method() === 'POST' &&
                        fixture.project_writes.POST.includes(
                            new URL(response.url()).pathname,
                        ),
                );
                await page
                    .getByRole('button', { name: 'Add project', exact: true })
                    .click();
                expect((await created).status()).toBe(201);
                await expect(
                    page.getByLabel(
                        'Name of Synthetic browser created project',
                    ),
                ).toBeVisible();
                await capture(screen, 'project-created', width);
            }

            if (workspacesOnly && screen === 'selector') {
                await page
                    .getByRole('button', { name: 'New workspace', exact: true })
                    .click();
                await page
                    .getByLabel('Name', { exact: true })
                    .fill('SyntheticWorkspaceWithoutBreaks'.repeat(4));
                await capture(screen, 'create-dialog', width);

                const createdName = `Synthetic browser recovered workspace ${width}`;
                await page
                    .getByLabel('Name', { exact: true })
                    .fill(createdName);
                const creations = [];
                const recordCreation = (request) => {
                    if (
                        request.method() === 'POST' &&
                        new URL(request.url()).pathname ===
                            fixture.workspace_create
                    ) {
                        creations.push(request);
                    }
                };
                page.on('request', recordCreation);
                await page.route(
                    '**/workspaces/*/dashboard',
                    (route) => route.abort('failed'),
                    { times: 1 },
                );
                const created = page.waitForResponse(
                    (response) =>
                        response.request().method() === 'POST' &&
                        new URL(response.url()).pathname ===
                            fixture.workspace_create,
                );
                await page
                    .getByRole('button', { name: 'Create', exact: true })
                    .click();
                const result = await created;
                expect(result.status()).toBe(201);
                const body = await result.json();
                await expect(
                    page.getByRole('button', {
                        name: 'Open created workspace',
                        exact: true,
                    }),
                ).toBeEnabled();
                await expect(
                    page.getByLabel('Name', { exact: true }),
                ).toBeDisabled();
                await expect(
                    page.getByRole('button', { name: 'Cancel', exact: true }),
                ).toBeDisabled();
                await capture(screen, 'created-navigation-failure', width);
                await page
                    .getByRole('button', {
                        name: 'Open created workspace',
                        exact: true,
                    })
                    .click();
                await page.waitForURL(body.data.web_url);
                await expect(
                    page.getByRole('heading', {
                        name: 'Dashboard',
                        exact: true,
                    }),
                ).toBeVisible();
                expect(creations).toHaveLength(1);
                page.off('request', recordCreation);
                await page.goto(origin + fixture.selector);
                await expect(
                    page.getByRole('link', {
                        name: `${createdName} Open`,
                        exact: true,
                    }),
                ).toBeVisible();
                await capture(screen, 'created', width);
            }

            if (screen === 'agreement' && backlogOnly) {
                await page
                    .getByRole('button', { name: 'Edit terms', exact: true })
                    .click();
                await expect(
                    page.getByRole('switch', {
                        name: 'Show deferred backlog to client',
                        exact: true,
                    }),
                ).not.toBeChecked();
                await capture(screen, 'portal-visibility-setting', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                await page
                    .getByRole('spinbutton', { name: 'Target hours' })
                    .fill('1');
                await page
                    .getByRole('switch', {
                        name: 'Round up to the next whole entry',
                    })
                    .check();
                await page
                    .getByRole('button', {
                        name: 'Preview deferred work',
                        exact: true,
                    })
                    .click();
                const createDraft = page.getByRole('button', {
                    name: 'Create draft',
                    exact: true,
                });
                await expect(createDraft).toBeEnabled();
                await capture(screen, 'buydown-preview', width);
                const backlogBefore = await page
                    .getByTestId('deferred-backlog-line')
                    .innerText();
                await createDraft.click();
                await expect(
                    page.getByRole('link', { name: 'Open draft', exact: true }),
                ).toBeVisible();

                if (width === 1920) {
                    await expect(
                        page.getByText('No deferred work is waiting', {
                            exact: false,
                        }),
                    ).toBeVisible();
                } else {
                    await expect(
                        page.getByTestId('deferred-backlog-line'),
                    ).not.toHaveText(backlogBefore);
                }

                await capture(screen, 'buydown-created', width);
            }

            if (screen === 'reminder_invoice') {
                await page
                    .getByRole('button', { name: 'Send reminder', exact: true })
                    .click();
                await expect(page.getByRole('alertdialog')).toBeVisible();
                await capture(screen, 'reminder-confirmation', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
            }

            if (portalOnly) {
                const card = page.locator('[data-slot="card"]').filter({
                    has: page.getByText('Portal access', { exact: true }),
                });
                await expect(
                    card.getByRole('button', {
                        name: 'Save access',
                        exact: true,
                    }),
                ).toHaveCount(2);
                await expect(
                    card.getByRole('link', { name: 'Newer invitations' }),
                ).toBeVisible();
                await expect(
                    card.getByRole('button', {
                        name: 'Retry withdrawal',
                        exact: true,
                    }),
                ).toBeVisible();
                await page
                    .getByRole('combobox', {
                        name: 'Portal access for the new contact',
                        exact: true,
                    })
                    .click();
                await page
                    .getByRole('option', {
                        name: 'Selected projects',
                        exact: true,
                    })
                    .click();
                await capture(screen, 'portal-project-selection', width);
                await card
                    .getByRole('button', { name: 'Remove', exact: true })
                    .first()
                    .click();
                await expect(page.getByRole('alertdialog')).toBeVisible();
                await capture(screen, 'portal-removal-confirmation', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                await expect(
                    card.getByLabel('Invitation link', { exact: true }),
                ).toHaveCount(1);
                await card
                    .getByRole('button', { name: 'Withdraw', exact: true })
                    .click();
                await expect(page.getByRole('alertdialog')).toBeVisible();
                await capture(screen, 'portal-invitation-withdrawal', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
            }

            if (screen === 'mcp_setup') {
                await page.emulateMedia({ colorScheme: 'dark' });
                await capture(screen, 'dark', width);
                await page.emulateMedia({ colorScheme: 'light' });
            }

            if (screen === 'expense_schedules') {
                await page
                    .getByRole('button', { name: 'Edit schedule', exact: true })
                    .click();
                await capture(screen, 'edit', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                await page
                    .getByRole('button', { name: 'New schedule', exact: true })
                    .click();
                await page
                    .getByLabel('Description', { exact: true })
                    .fill('SyntheticUnbrokenRecurringExpense'.repeat(8));
                await capture(screen, 'create', width);

                if (schedulesOnly) {
                    await page
                        .getByLabel('Amount in minor units', { exact: true })
                        .fill('9007199254740993');
                    await checkExpenseRecovery(
                        screen,
                        width,
                        '**/api/v1/workspaces/*/expense-schedules',
                        'Save schedule',
                    );
                }
            }

            if (screen === 'expenses') {
                await expect(
                    page
                        .getByRole('link', { name: 'Receipts', exact: true })
                        .first(),
                ).toBeVisible();
                await expect(
                    page.getByRole('link', { name: /^Invoice EXP-SYNTHETIC-/ }),
                ).toBeVisible();
                await expect(
                    page.getByText(/Awaiting an eligible EUR invoice/),
                ).toBeVisible();
                await expect(
                    page
                        .getByText(
                            'Approval is required before this expense can be invoiced.',
                        )
                        .first(),
                ).toBeVisible();
                await page
                    .getByRole('button', {
                        name: 'Record expense',
                        exact: true,
                    })
                    .click();
                await page
                    .getByLabel('Description', { exact: true })
                    .fill('SyntheticUnbrokenExpense'.repeat(10));
                await capture(screen, 'record-dialog', width);

                if (expensesOnly) {
                    await page
                        .getByLabel('Amount', { exact: true })
                        .fill('12.50');
                    await checkExpenseRecovery(
                        screen,
                        width,
                        '**/api/v1/workspaces/*/expenses',
                        'Record',
                    );
                } else {
                    await page
                        .getByRole('button', { name: 'Cancel', exact: true })
                        .click();
                }
            }

            if (screen === 'draft_time') {
                await page
                    .getByRole('checkbox', {
                        name: /^Select SyntheticUnbrokenWork.* for invoice$/,
                    })
                    .check();
                await page
                    .getByRole('button', {
                        name: 'Review draft invoice',
                        exact: true,
                    })
                    .click();
                await expect(page.getByRole('dialog')).toBeVisible();
                await expect(
                    page.getByText('New draft total: $390.75', { exact: true }),
                ).toBeVisible();
                await capture(screen, 'add-preview', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
            }

            if (screen === 'time') {
                await page
                    .getByRole('button', { name: 'Log time', exact: true })
                    .click();
                await expect(
                    page.getByLabel('Hourly rate', { exact: true }),
                ).toBeVisible();
                await capture(screen, 'log-entry', width);
                await page
                    .getByLabel('Hourly rate', { exact: true })
                    .fill('123.45');
                await page
                    .getByLabel('Work performed', { exact: true })
                    .fill('Synthetic explicit rate acceptance');
                await page
                    .getByRole('button', { name: 'Log time', exact: true })
                    .last()
                    .scrollIntoViewIfNeeded();
                await page
                    .getByLabel('Duration', { exact: true })
                    .fill('23:59');
                await page
                    .getByLabel('Work performed', { exact: true })
                    .focus();
                const durationText = await page
                    .getByLabel('Duration', { exact: true })
                    .evaluate((input) => {
                        const style = getComputedStyle(input);
                        const context = document
                            .createElement('canvas')
                            .getContext('2d');
                        context.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;

                        return {
                            available:
                                input.clientWidth -
                                parseFloat(style.paddingLeft) -
                                parseFloat(style.paddingRight),
                            required: Math.ceil(
                                context.measureText(input.value).width,
                            ),
                        };
                    });
                expect(
                    durationText.available,
                    'The duration value must be readable without clipping',
                ).toBeGreaterThanOrEqual(durationText.required);
                await capture(screen, 'log-fields', width);
                await page
                    .getByRole('switch', { name: 'Visible to client' })
                    .click();
                await expect(
                    page
                        .locator('p')
                        .filter({
                            hasText: 'Synthetic explicit rate acceptance',
                        }),
                ).toHaveCount(1);
                await capture(screen, 'inherited-preview', width);
                await page
                    .getByLabel('Client-facing description (optional)', {
                        exact: true,
                    })
                    .fill('SyntheticClientOverride'.repeat(12));
                await capture(screen, 'override-preview', width);
                await page
                    .getByLabel('Client-facing description (optional)', {
                        exact: true,
                    })
                    .fill('');
                await expect(
                    page
                        .locator('p')
                        .filter({
                            hasText: 'Synthetic explicit rate acceptance',
                        }),
                ).toHaveCount(1);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                await page
                    .getByRole('button', {
                        name: 'Select time to invoice',
                        exact: true,
                    })
                    .click();
                const checkboxes = page.getByRole('checkbox', {
                    name: / for invoice$/,
                });
                await expect(checkboxes).toHaveCount(2);
                await checkboxes.nth(0).check();
                await checkboxes.nth(1).check();
                await capture(screen, 'selection', width);
                await page
                    .getByRole('button', {
                        name: 'Review draft invoice',
                        exact: true,
                    })
                    .click();
                const dialog = page.getByRole('dialog');
                await expect(dialog).toBeVisible();
                await expect(dialog).toHaveCSS('opacity', '1');
                await dialog.evaluate((element) =>
                    Promise.all(
                        element
                            .getAnimations()
                            .map((animation) =>
                                animation.finished.catch(() => {}),
                            ),
                    ),
                );
                await expect(
                    dialog.getByText('Draft total: $280.75', { exact: true }),
                ).toBeVisible();
                await dialog.evaluate((element) => {
                    element.scrollTop = 0;
                });
                await capture(screen, 'invoice-preview', width);
                await page
                    .getByLabel('Invoice number', { exact: true })
                    .fill('SYN-SELECTED-'.repeat(6));
                await page
                    .getByLabel('Notes (optional)', { exact: true })
                    .fill('Synthetic review notes '.repeat(12));
                await page
                    .getByRole('button', {
                        name: 'Create draft invoice',
                        exact: true,
                    })
                    .scrollIntoViewIfNeeded();
                await capture(screen, 'invoice-fields', width);
                // This invoice form is inspected without submitting it.
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
            }

            if (screen === 'receipts') {
                await page
                    .getByRole('button', { name: 'Remove file', exact: true })
                    .first()
                    .click();
                await expect(
                    page.getByRole('button', {
                        name: 'Confirm removal',
                        exact: true,
                    }),
                ).toBeVisible();
                await capture(screen, 'remove-receipt', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();

                if (receiptsOnly) {
                    await page.evaluate(() => {
                        const current = window.location.href;
                        const previous = new URL(current);
                        previous.searchParams.set(
                            'synthetic_history',
                            'before',
                        );
                        window.history.replaceState(
                            window.history.state,
                            '',
                            previous.href,
                        );
                        window.history.pushState(
                            window.history.state,
                            '',
                            current,
                        );
                    });
                    const filename = `synthetic-browser-receipt-${width}.pdf`;
                    const uploads = [];
                    await page.route(
                        origin + fixture.receipt_upload + '*',
                        async (route) => {
                            if (route.request().method() !== 'POST') {
                                await route.continue();

                                return;
                            }

                            uploads.push({
                                key: route.request().headers()[
                                    'idempotency-key'
                                ],
                                bytes: route
                                    .request()
                                    .postDataBuffer()
                                    .toString()
                                    .replace(
                                        /------WebKitFormBoundary[^\r\n]+/g,
                                        'SYNTHETIC_BOUNDARY',
                                    ),
                            });
                            const result = await route.fetch();
                            expect(result.status()).toBe(201);

                            if (uploads.length === 1) {
                                await route.abort('failed');
                            } else {
                                await route.fulfill({ response: result });
                            }
                        },
                    );
                    await page.getByLabel('Upload a file').setInputFiles({
                        name: filename,
                        mimeType: 'application/pdf',
                        buffer: Buffer.from(
                            '%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n% Synthetic receipt browser acceptance bytes.',
                        ),
                    });
                    await page.route(
                        (url) =>
                            url.pathname.startsWith(fixture.receipt_upload) &&
                            url.pathname.endsWith('/upload-url'),
                        (route) => route.abort('failed'),
                        { times: 1 },
                    );
                    await page
                        .getByRole('button', {
                            name: 'Upload file',
                            exact: true,
                        })
                        .click();
                    await expect(page.getByRole('alert')).toBeVisible();
                    await expect(
                        page.getByLabel('Upload a file'),
                    ).toBeEnabled();
                    expect(uploads).toHaveLength(0);
                    await capture(screen, 'preparation-failed', width);
                    await page
                        .getByRole('button', {
                            name: 'Upload file',
                            exact: true,
                        })
                        .click();
                    await expect(
                        page.getByRole('button', {
                            name: 'Check upload',
                            exact: true,
                        }),
                    ).toBeEnabled();
                    await expect(
                        page.getByLabel('Upload a file'),
                    ).toBeDisabled();
                    await capture(screen, 'upload-unknown', width);
                    const originalPage = page.url();
                    await page.evaluate(() => window.history.back());
                    await expect(
                        page.getByText(
                            'Check the original file change before leaving this page.',
                            { exact: true },
                        ),
                    ).toBeVisible();
                    expect(page.url()).toBe(originalPage);
                    await expect(
                        page.getByLabel('Upload a file'),
                    ).toBeDisabled();
                    expect(uploads).toHaveLength(1);
                    await capture(screen, 'upload-back-held', width);

                    await page.route(
                        page.url(),
                        (route) => route.abort('failed'),
                        { times: 1 },
                    );
                    await page
                        .getByRole('button', {
                            name: 'Check upload',
                            exact: true,
                        })
                        .click();
                    await expect(
                        page.getByText(
                            'The upload was recorded, but this page could not refresh. Check the original upload to refresh it.',
                            { exact: true },
                        ),
                    ).toBeVisible();
                    await expect(
                        page.getByRole('button', {
                            name: 'Check upload',
                            exact: true,
                        }),
                    ).toBeEnabled();
                    await capture(screen, 'upload-refresh-failed', width);
                    await page
                        .getByRole('button', {
                            name: 'Check upload',
                            exact: true,
                        })
                        .click();
                    const link = page.getByRole('link', {
                        name: filename,
                        exact: true,
                    });
                    await expect(link).toBeVisible();
                    expect(uploads).toHaveLength(2);
                    expect(uploads[1]).toEqual(uploads[0]);
                    await page.unroute(origin + fixture.receipt_upload + '*');
                    await capture(screen, 'uploaded', width);
                    const row = page.locator('li').filter({ has: link });
                    const removals = [];
                    const deletionMatch = (url) =>
                        url.pathname.startsWith(fixture.receipt_prefix);
                    await page.route(deletionMatch, async (route) => {
                        if (route.request().method() !== 'DELETE') {
                            await route.continue();

                            return;
                        }

                        removals.push({
                            body: route.request().postData(),
                            key: route.request().headers()['idempotency-key'],
                        });
                        const result = await route.fetch();
                        expect(result.status()).toBe(200);

                        if (removals.length === 1) {
                            await route.abort('failed');
                        } else {
                            await route.fulfill({ response: result });
                        }
                    });
                    await row
                        .getByRole('button', {
                            name: 'Remove file',
                            exact: true,
                        })
                        .click();
                    await row
                        .getByRole('button', {
                            name: 'Confirm removal',
                            exact: true,
                        })
                        .click();
                    await expect(
                        row.getByRole('button', {
                            name: 'Check removal',
                            exact: true,
                        }),
                    ).toBeEnabled();
                    await expect(
                        row.getByRole('button', {
                            name: 'Cancel',
                            exact: true,
                        }),
                    ).toBeDisabled();
                    await capture(screen, 'removal-unknown', width);
                    await page.route(
                        page.url(),
                        (route) => route.abort('failed'),
                        { times: 1 },
                    );
                    await row
                        .getByRole('button', {
                            name: 'Check removal',
                            exact: true,
                        })
                        .click();
                    await expect(
                        row.getByRole('button', {
                            name: 'Refresh removed file',
                            exact: true,
                        }),
                    ).toBeEnabled();
                    await capture(screen, 'removal-refresh-failed', width);
                    await row
                        .getByRole('button', {
                            name: 'Refresh removed file',
                            exact: true,
                        })
                        .click();
                    await expect(link).toHaveCount(0);
                    expect(removals).toHaveLength(2);
                    expect(removals[1]).toEqual(removals[0]);
                    await page.unroute(deletionMatch);
                    await capture(screen, 'removed', width);
                }
            }

            if (screen === 'invoice') {
                // A disputed invoice cannot be sent (the page offers no "Send to
                // client" and the reminder buttons are asserted absent above), so
                // the compose flow runs on every other group's invoice.
                if (!disputesOnly) {
                    await page
                        .getByRole('button', {
                            name: 'Send to client',
                            exact: true,
                        })
                        .click();
                    const compose = page.getByRole('dialog');
                    await compose
                        .getByLabel('Subject', { exact: true })
                        .fill('Synthetic invoice subject '.repeat(8));
                    await compose
                        .getByLabel('Covering note (optional)', { exact: true })
                        .fill('SyntheticUnbrokenCoveringNote'.repeat(100));
                    await compose
                        .getByLabel('To', { exact: true })
                        .fill(
                            `${'synthetic'.repeat(7)}@${'reserved'.repeat(7)}.example.test`,
                        );
                    await compose
                        .getByRole('button', { name: 'Add', exact: true })
                        .click();
                    await capture(screen, 'send-compose', width);
                    // Synthetic adapter outcome only: no email leaves this layout
                    // fixture. The real after-commit path is proved by
                    // InvoiceSendOutcomeTest with its replaceable mail adapter.
                    let composeChecks = 0;
                    await page.route(
                        '**/api/v1/workspaces/*/invoices/*/send',
                        async (route) => {
                            const request = route.request();
                            const body = request.postDataJSON();

                            if (
                                request.headers()['idempotency-key'] == null ||
                                body.confirm !== true ||
                                typeof body.expected_version !== 'string'
                            ) {
                                throw new Error(
                                    'Invoice compose omitted its confirmed version or retry key.',
                                );
                            }

                            await route.fulfill({
                                status: 200,
                                contentType: 'application/json',
                                body: JSON.stringify({
                                    data: {
                                        id: new URL(request.url()).pathname
                                            .split('/')
                                            .at(-2),
                                        version: body.expected_version,
                                        delivery: {
                                            id: 'synthetic-layout-delivery',
                                            status:
                                                composeChecks++ === 0
                                                    ? 'sending'
                                                    : 'sent',
                                            error_summary: null,
                                        },
                                    },
                                }),
                            });
                        },
                    );
                    await compose
                        .getByRole('button', { name: 'Send', exact: true })
                        .click();
                    await expect(
                        compose.getByRole('button', {
                            name: 'Check delivery',
                            exact: true,
                        }),
                    ).toBeVisible();
                    await expect(
                        compose.getByLabel('Subject', { exact: true }),
                    ).toBeDisabled();
                    await capture(screen, 'send-unresolved', width);
                    await compose
                        .getByRole('button', {
                            name: 'Check delivery',
                            exact: true,
                        })
                        .click();
                    await expect(compose).toHaveCount(0);
                    await expect(
                        page.getByText('Reconciled in finance', {
                            exact: true,
                        }),
                    ).toBeVisible();
                    await expect(
                        page.getByRole('link', {
                            name: 'Finance transaction 2 of 2',
                        }),
                    ).toBeVisible();
                }

                await page
                    .getByRole('button', {
                        name: 'Record payment',
                        exact: true,
                    })
                    .click();
                await expect(
                    page.locator('#payment-received-on'),
                ).toBeVisible();
                await page.locator('#payment-received-on').fill(fixture.date);
                await capture(screen, 'payment', width);
                await page
                    .getByRole('button', { name: 'Correct date', exact: true })
                    .click();
                await expect(
                    page.getByLabel(/^Corrected date for/),
                ).toBeVisible();
                // The reason the correction now requires (#454), oversized
                // and unbroken, so the row it sits in has to give it room.
                await page
                    .getByLabel('Reason for the correction', { exact: true })
                    .fill('SyntheticCorrectionReasonWithoutBreaks'.repeat(8));
                await capture(screen, 'correction', width);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                const voiding = page.getByRole('button', {
                    name: 'Void',
                    exact: true,
                });

                if ((await voiding.count()) > 0) {
                    await voiding.click();
                    await expect(page.getByRole('alertdialog')).toHaveCSS(
                        'opacity',
                        '1',
                    );
                    await page
                        .getByLabel('Reason', { exact: true })
                        .fill('SyntheticVoidReasonWithoutBreaks'.repeat(20));
                    await capture(screen, 'void', width);
                    await page
                        .getByRole('button', { name: 'Cancel', exact: true })
                        .click();
                }
            }

            if (screen === 'invoice_review') {
                const evidence = page.getByRole('link', {
                    name: 'View correction evidence for revision 2',
                });
                await expect(evidence).toBeVisible();
                const recovered = await page.request.get(
                    origin + (await evidence.getAttribute('href')),
                    { headers },
                );
                expect(recovered.status()).toBe(200);
                expect((await recovered.json()).data.to_revision).toBe(2);

                await page
                    .getByRole('button', {
                        name: 'Correct invoice',
                        exact: true,
                    })
                    .click();
                await expect(
                    page.getByLabel('Reason for correction', { exact: true }),
                ).toBeVisible();
                await page
                    .getByLabel('Description', { exact: true })
                    .fill(
                        'SyntheticCorrectedDescriptionWithoutBreaks'.repeat(10),
                    );
                await capture(screen, 'correction', width);
            }
        }
    }

    if (
        !paletteOnly &&
        !resourceChromeOnly &&
        !invoiceActionsOnly &&
        !invoiceSendOnly &&
        !invoiceRecoveryOnly &&
        !schedulesOnly &&
        !expensesOnly &&
        !disputesOnly &&
        !tasksOnly &&
        !portalOnly &&
        !correctionOnly &&
        !squareOnly &&
        !remindersOnly &&
        !autopayOnly &&
        !backlogOnly &&
        !engagementOnly
    ) {
        await page.setViewportSize({ width: 1440, height: 1000 });
        await page.goto(origin + fixture.project_log);
        await expect(page.getByRole('dialog')).toBeVisible();
        await expect(
            page.getByRole('combobox', { name: 'Project', exact: true }),
        ).toContainText('Synthetic second logging project');
        await page
            .getByLabel('Work performed', { exact: true })
            .fill('Synthetic explicit rate acceptance');
        await page.getByLabel('Hourly rate', { exact: true }).fill('123.45');
        await page.getByLabel('Currency', { exact: true }).fill('USD');
        await page
            .getByRole('button', { name: 'Log time', exact: true })
            .last()
            .click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        const logged = page
            .getByRole('row')
            .filter({ hasText: 'Synthetic explicit rate acceptance' });
        // The person who logged it cannot approve it: no Approve control is
        // offered, and the row stays a draft with the rate they stated.
        await expect(logged).toBeVisible();
        await expect(
            logged.getByRole('button', { name: 'Approve', exact: true }),
        ).toHaveCount(0);
        await expect(logged).toContainText('Draft');
        await capture('time', 'explicit-rate-own-time', 1440);
        run('php', ['scripts/layout/verify-time-log.php'], env);
    }

    if (
        !paletteOnly &&
        !resourceChromeOnly &&
        !invoiceSendOnly &&
        !invoiceRecoveryOnly &&
        !schedulesOnly &&
        !expensesOnly &&
        !disputesOnly &&
        !tasksOnly &&
        !portalOnly &&
        !correctionOnly &&
        !squareOnly &&
        !remindersOnly &&
        !autopayOnly &&
        !timeOnly &&
        !backlogOnly &&
        !engagementOnly
    ) {
        // Full operator correction path, all writes confined to the seeded records.
        await page.setViewportSize({ width: 1440, height: 1000 });
        await page.goto(origin + fixture.draft_invoice);
        await page.getByRole('link', { name: 'Add time', exact: true }).click();
        let correction = page
            .getByRole('row')
            .filter({ hasText: 'Synthetic draft correction' });
        await correction
            .getByRole('button', { name: 'Unapprove', exact: true })
            .click();
        await expect(correction).toContainText('Draft');
        await correction
            .getByRole('button', { name: 'Edit', exact: true })
            .click();
        await page.getByLabel('Duration', { exact: true }).fill('1:30');
        await page
            .getByLabel('Work performed', { exact: true })
            .fill('Synthetic corrected work');
        await page
            .getByRole('button', { name: 'Save changes', exact: true })
            .click();
        correction = page
            .getByRole('row')
            .filter({ hasText: 'Synthetic corrected work' });
        await correction
            .getByRole('button', { name: 'Approve', exact: true })
            .click();
        await expect(correction).toContainText('Approved');
        await correction.getByRole('checkbox').check();
        await page
            .getByRole('button', { name: 'Review draft invoice', exact: true })
            .click();
        await expect(
            page.getByText('New draft total: $245.00', { exact: true }),
        ).toBeVisible();
        await page
            .getByRole('button', { name: 'Add time to draft', exact: true })
            .click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await page
            .locator(`a[href="${fixture.draft_invoice}"]`)
            .first()
            .click();
        await expect(page).toHaveURL(origin + fixture.draft_invoice);
        await expect(
            page
                .getByRole('row')
                .filter({ hasText: 'Synthetic preserved fee' }),
        ).toContainText('$5.00');
        await page.getByRole('button', { name: 'Issue', exact: true }).click();
        await expect(
            page.getByRole('button', { name: 'Issue', exact: true }),
        ).toHaveCount(0);
        await page
            .getByRole('button', { name: 'Record payment', exact: true })
            .click();
        await expect(page.getByLabel('Amount', { exact: true })).toHaveValue(
            '245.00',
        );
        await page.getByRole('button', { name: 'Record', exact: true }).click();
        await expect(page.getByLabel('Amount', { exact: true })).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Record payment', exact: true }),
        ).toHaveCount(0);
        await expect(
            page.getByText('Paid', { exact: true }).first(),
        ).toBeVisible();
        await capture('draft_invoice', 'paid-after-correction', 1440);
        run('php', ['scripts/layout/verify-draft-time.php'], env);

        await checkScheduleWrites();
    }

    if (schedulesOnly) {
        await page.setViewportSize({ width: 1440, height: 1000 });
        await checkScheduleWrites();
    }

    async function checkScheduleWrites() {
        // Exercise real saves against the isolated database after layout capture,
        // so the additional schedule cannot change the fixtures used at each width.
        await page.goto(origin + fixture.expense_schedules);
        await page
            .getByRole('button', { name: 'New schedule', exact: true })
            .click();
        await page
            .getByLabel('Description', { exact: true })
            .fill('Synthetic precision journey');
        await page.getByLabel('Amount in minor units').fill('9007199254740993');
        await page.getByLabel('First occurrence').fill(fixture.date);
        await page
            .getByRole('button', { name: 'Save schedule', exact: true })
            .click();
        let card = page.locator('section').filter({
            has: page.getByRole('heading', {
                name: 'Synthetic precision journey',
                exact: true,
            }),
        });
        await expect(card).toBeVisible();
        await card
            .getByRole('button', { name: 'Edit schedule', exact: true })
            .click();
        await expect(page.getByLabel('Amount in minor units')).toHaveValue(
            '9007199254740993',
        );
        await page
            .getByLabel('Description', { exact: true })
            .fill('Synthetic precision journey edited');
        await page
            .getByRole('button', { name: 'Save schedule', exact: true })
            .click();
        card = page.locator('section').filter({
            has: page.getByRole('heading', {
                name: 'Synthetic precision journey edited',
                exact: true,
            }),
        });
        await expect(card).toContainText('90,071,992,547,409.93');
        await card
            .getByRole('button', { name: 'Edit schedule', exact: true })
            .click();
        await expect(page.getByLabel('Amount in minor units')).toHaveValue(
            '9007199254740993',
        );
        await page.getByRole('button', { name: 'Cancel', exact: true }).click();
        await card
            .getByRole('button', { name: 'Generate due drafts', exact: true })
            .click();
        await expect(
            card.getByRole('button', {
                name: 'Generate due drafts',
                exact: true,
            }),
        ).toHaveCount(0);
        await page.goto(origin + fixture.expenses);
        const expense = page
            .getByRole('row')
            .filter({ hasText: 'Synthetic precision journey edited' });
        await expect(expense).toHaveCount(1);
        await expect(expense).toContainText('Draft');
    }

    if (expensesOnly) {
        await page.setViewportSize({ width: 1440, height: 1000 });
        await page.goto(origin + fixture.expenses);
        await page
            .getByRole('button', { name: 'Record expense', exact: true })
            .click();
        await page.getByLabel('Amount', { exact: true }).fill('12.50');
        await page
            .getByLabel('Description', { exact: true })
            .fill('Synthetic API browser journey');
        await page.getByRole('button', { name: 'Record', exact: true }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        const row = page
            .getByRole('row')
            .filter({ hasText: 'Synthetic API browser journey' });
        await expect(row).toContainText('$12.50');
        await row.getByRole('button', { name: 'Approve', exact: true }).click();
        await expect(row).toContainText('Approved');
        await row
            .getByRole('button', { name: 'Return to draft', exact: true })
            .click();
        await expect(row).toContainText('Draft');
    }
} catch (error) {
    failures.push(error.stack ?? String(error));
} finally {
    await browser?.close();
    server?.kill();
    rmSync(runtime, { recursive: true, force: true });
    writeFileSync(path.join(artifacts, 'server.log'), serverLog.join(''));
    writeFileSync(
        path.join(artifacts, 'results.json'),
        JSON.stringify({ results, failures }, null, 2),
    );
    const rows = results.map(
        (row) =>
            `| ${row.screen}/${row.state} | ${row.width} | ${row.documentWidth} | ${row.navbarHeight} | ${row.measuredOnly ? 'measurement only' : row.passes ? 'pass' : 'FAIL'} | ${row.ui.filter((risk) => risk.severity === 'error').length} errors, ${row.ui.filter((risk) => risk.severity === 'advisory').length} advisory / ${row.axe.length} axe | [image](${row.screenshot}) |`,
    );
    writeFileSync(
        path.join(artifacts, 'report.md'),
        [
            '# Browser layout evidence',
            '',
            paymentsOnly
                ? 'Workspace payment connections (disconnected, Stripe connected with the masked key, Square connected, a reused connection and a validation refusal) with unbroken workspace, account and location names, at every required width. No processor is asked.'
                : resourceChromeOnly
                  ? 'Synthetic invoice and native/portal proposal screens use the shared shell without page-owned back links, at every required width. Interactive proposal signing remains visible; no writes are submitted.'
                  : invoiceSendOnly
                    ? 'Invoice send conflict, uncertain replay and known-outcome refresh recovery at every required width; synthetic mail outcome adapter, with actual delivery proved by InvoiceSendOutcomeTest.'
                    : receiptsOnly
                      ? 'Private expense receipts and confirmed removal at every required width; real signed session API upload and versioned deletion against the disposable database.'
                      : projectsOnly
                        ? 'Synthetic project settings with oversized descriptions, repository and member names at every required width; canonical API edit, membership grant and creation verified in the disposable database.'
                        : credentialsOnly
                          ? 'MCP setup credential forms (#582): grouped scope pickers with presets and the Admin group, from the real index and from an oversized one with unbroken labels, ids, descriptions and saved credentials, and the per-credential Show all tools switches on oversized connection names, at every required width. Only one Show all tools switch is changed and put back; nothing else is submitted.'
                          : workspacesOnly
                            ? 'Workspace selector and filled creation dialog at all required widths, with oversized fixture names; real session API creation and finished result navigation verified in the disposable database.'
                            : invoiceActionsOnly
                              ? 'Synthetic invoice bookkeeping and time allocation, plus invoice email composition and unresolved-delivery recovery with oversized reserved-domain addresses and notes, at every required width. Mail outcome is a synthetic browser adapter; real after-commit delivery is proved by InvoiceSendOutcomeTest.'
                              : disputesOnly
                                ? 'Synthetic partially disputed operator invoice with a record-payment form and a disputed Square-linked client copy with collection links withheld at every required width.'
                                : clientsOnly
                                  ? 'Synthetic client settings, contact restoration through the session-authenticated API, archive confirmation and create-client dialog, plus portal controls at every required width.'
                                  : tasksOnly
                                    ? 'Synthetic native project-manager paginated task list and project preview, create dialog, editor with ten assignees and stale conflict, and read-only paginated portal tasks at every required width.'
                                    : portalOnly
                                      ? 'Synthetic portal contacts and invitations on client settings; initial, project selection, removal and invitation withdrawal confirmation states at every required width.'
                                      : squareOnly
                                        ? 'Synthetic Square explore, linked operator invoice and linked client portal invoice at every required width.'
                                        : autopayOnly
                                          ? 'Synthetic autopay (#636, #642): the portal Billing page with autopay on and off, its change-limit, turn-off and consent dialogs, the remove-method and add-method dialogs (Stripe.js stood in for), the portal invoice in its scheduled, over-limit and failed states, the operator client settings with the consent record and upcoming charges, and the operator invoice with a failed, a scheduled and a skipped attempt, with oversized names, wording and failure reasons, at every required width. No request writes anything.'
                                          : remindersOnly
                                            ? 'Synthetic payment reminders: an operator invoice with its reminder log and send confirmation, and the client cadence switch on settings, at every required width.'
                                            : backlogOnly
                                              ? 'Synthetic deferred backlog on the operator agreement page, with an unbroken client and agreement name and a shelf priced in the millions, at every required width.'
                                              : engagementOnly
                                                ? 'Synthetic proposal draft, agreement activation confirmation, agreement rename and terms at every required width. No provider requests or ledger mutations.'
                                                : 'Synthetic local fixtures only. Invoice review/settings/proposal/dashboard/time/expenses are asserted.',

            '',
            '| Page/state | Viewport | Document width | Navbar height | Gate | UI consistency / axe | Screenshot |',
            '| --- | --- | --- | --- | --- | --- | --- |',
            ...rows,
            '',
            '## Manual screenshot review',
            '',
            'Required: inspect every screenshot for overlap, clipping and dead space before calling a layout complete. Numeric checks do not establish this.',
            '',
            '## Failures',
            '',
            ...(failures.length ? failures : ['None in the asserted pages.']),
            '',
        ].join('\n'),
    );
    console.log(`Layout report: ${path.relative(root, artifacts)}/report.md`);

    if (failures.length) {
        console.error(failures.join('\n'));
        process.exitCode = 1;
    }
}

// `SVC_LAYOUT_PROFILE=1` prints where a run spends its time, by browser call,
// when the process exits. Measure with it before changing what a run does.
function profileHarness(page) {
    const totals = {};
    const started = performance.now();
    const timed = (name, call) =>
        async function (...args) {
            const start = performance.now();

            try {
                return await call.apply(this, args);
            } finally {
                const entry = (totals[name] ??= { calls: 0, ms: 0 });
                entry.calls++;
                entry.ms += performance.now() - start;
            }
        };

    for (const method of [
        'goto',
        'reload',
        'evaluate',
        'screenshot',
        'waitForLoadState',
        'waitForFunction',
        'emulateMedia',
        'setViewportSize',
    ]) {
        page[method] = timed(`page.${method}`, page[method].bind(page));
    }

    const { value: analyze } = Object.getOwnPropertyDescriptor(
        AxeBuilder.prototype,
        'analyze',
    );
    AxeBuilder.prototype.analyze = timed('axe.analyze', function () {
        return analyze.call(this);
    });

    process.on('exit', () => {
        console.error(
            `PROFILE wall=${((performance.now() - started) / 1000).toFixed(1)}s`,
        );

        for (const [name, { calls, ms }] of Object.entries(totals).sort(
            (a, b) => b[1].ms - a[1].ms,
        )) {
            console.error(
                `PROFILE ${name} calls=${calls} total=${(ms / 1000).toFixed(1)}s avg=${(ms / calls).toFixed(0)}ms`,
            );
        }
    });
}
