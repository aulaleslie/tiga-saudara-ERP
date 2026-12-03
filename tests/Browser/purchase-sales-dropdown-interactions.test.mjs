import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '../..');
const livewireJsPath = path.join(repoRoot, 'vendor/livewire/livewire/dist/livewire.min.js');

const TEMPLATE_PATHS = {
    supplier: path.join(repoRoot, 'resources/views/livewire/modules/people/supplier-search-dropdown.blade.php'),
    customer: path.join(repoRoot, 'resources/views/livewire/modules/people/customer-search-dropdown.blade.php'),
    paymentTerm: path.join(repoRoot, 'resources/views/livewire/modules/purchase/payment-term-search-dropdown.blade.php'),
};

function findChromeBinary() {
    const candidates = [
        process.env.CHROME_BIN,
        '/usr/bin/google-chrome',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
    ].filter(Boolean);

    for (const bin of candidates) {
        if (fs.existsSync(bin)) {
            return bin;
        }
    }

    throw new Error('No Chrome/Chromium binary found. Set CHROME_BIN to a valid browser executable.');
}

function escapeHtml(value) {
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/**
 * Extracts the exact menu container opening tag from the real Blade template so
 * the browser test exercises the repository's actual template attributes.
 */
function extractMenuOpenTag(templatePath) {
    const source = fs.readFileSync(templatePath, 'utf8');
    const match = source.match(/<div\s+class="dropdown-menu[\s\S]*?>/);
    assert.ok(match, `Could not find dropdown-menu container in ${templatePath}`);
    return match[0];
}

function renderDropdownComponent(config, state) {
    const menuOpenTag = extractMenuOpenTag(config.templatePath);
    const openProp = config.openProp;
    const filtered = config.options.filter((opt) =>
        opt.name.toLowerCase().includes((state.search || '').trim().toLowerCase())
    );

    const optionsHtml = filtered.length
        ? filtered
              .map(
                  (opt) => `
                    <button
                        type="button"
                        class="dropdown-item"
                        wire:click="select('${escapeHtml(opt.id)}')"
                        @click="${openProp} = false"
                        wire:key="${config.keyPrefix}-${escapeHtml(opt.id)}"
                        data-option-id="${escapeHtml(opt.id)}"
                    >${escapeHtml(opt.name)}</button>`
              )
              .join('')
        : '<div class="dropdown-item disabled">Tidak ada hasil</div>';

    const snapshot = JSON.stringify({
        data: {
            [openProp]: Boolean(state[openProp]),
            search: state.search || '',
            selected: state.selected,
            selectedLabel: state.selectedLabel,
        },
        memo: {
            id: config.id,
            name: config.name,
            path: '/',
            method: 'GET',
            children: [],
            scripts: [],
            assets: [],
            errors: [],
            locale: 'en',
        },
        checksum: 'synthetic-checksum',
    });

    const label = state.selectedLabel || config.placeholder;

    return `
<div wire:id="${config.id}"
     wire:snapshot="${escapeHtml(snapshot)}"
     wire:effects="[]"
     data-testid="${config.testId}"
     class="d-flex"
     x-data="{ ${openProp}: $wire.entangle('${openProp}').live }">
    <div class="flex-grow-1 position-relative" @click.away="if (${openProp}) ${openProp} = false">
        <button type="button"
                data-role="trigger"
                class="form-control"
                @click="${openProp} = !${openProp}">
            <span data-role="label">${escapeHtml(label)}</span>
        </button>

        ${menuOpenTag}
            <input
                type="text"
                data-role="search"
                class="form-control form-control-sm mb-2"
                wire:model.live="search"
                placeholder="Cari..."
                autocomplete="off"
                value="${escapeHtml(state.search || '')}"
            >
            ${optionsHtml}
        </div>
    </div>
</div>`.trim();
}

function createFixtureServer() {
    const configs = {
        supplier: {
            id: 'cmp-supplier',
            name: 'modules.people.supplier-search-dropdown',
            testId: 'supplier-dropdown',
            templatePath: TEMPLATE_PATHS.supplier,
            openProp: 'isOpen',
            keyPrefix: 'supplier-option',
            placeholder: 'Pilih Pemasok',
            options: [
                { id: '1', name: 'Supplier Alpha' },
                { id: '2', name: 'Supplier Beta' },
                { id: '3', name: 'Supplier Gamma' },
            ],
        },
        customer: {
            id: 'cmp-customer',
            name: 'modules.people.customer-search-dropdown',
            testId: 'customer-dropdown',
            templatePath: TEMPLATE_PATHS.customer,
            openProp: 'open',
            keyPrefix: 'customer-option',
            placeholder: 'Pilih Pelanggan',
            options: [
                { id: '10', name: 'Customer One' },
                { id: '20', name: 'Customer Two' },
                { id: '30', name: 'Customer Three' },
            ],
        },
        paymentTerm: {
            id: 'cmp-payment-term',
            name: 'modules.purchase.payment-term-search-dropdown',
            testId: 'payment-term-dropdown',
            templatePath: TEMPLATE_PATHS.paymentTerm,
            openProp: 'isOpen',
            keyPrefix: 'payment-term-option',
            placeholder: 'Pilih Term Pembayaran',
            options: [
                { id: '100', name: 'Cash' },
                { id: '101', name: 'Net 15' },
                { id: '102', name: 'Net 30' },
            ],
        },
    };

    const byId = Object.fromEntries(Object.values(configs).map((c) => [c.id, c]));
    const livewireJs = fs.readFileSync(livewireJsPath, 'utf8');

    const server = http.createServer(async (req, res) => {
        if (req.method === 'GET' && req.url === '/livewire/livewire.js') {
            res.writeHead(200, { 'Content-Type': 'application/javascript; charset=utf-8' });
            res.end(livewireJs);
            return;
        }

        if (req.method === 'GET' && req.url === '/') {
            const parentSnapshot = JSON.stringify({
                data: {
                    note: '',
                    dueDate: '2026-12-03',
                    supplierError: null,
                },
                memo: {
                    id: 'cmp-parent',
                    name: 'purchase.create-form',
                    path: '/',
                    method: 'GET',
                    children: {
                        'supplier-child': ['div', 'cmp-supplier'],
                        'customer-child': ['div', 'cmp-customer'],
                        'payment-term-child': ['div', 'cmp-payment-term'],
                    },
                    scripts: [],
                    assets: [],
                    errors: [],
                    locale: 'en',
                },
                checksum: 'synthetic-parent-checksum',
            });

            const html = `<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="test-csrf-token">
    <style>
        [x-cloak] { display: none !important; }
        .dropdown-menu { display: block; border: 1px solid #ccc; padding: 8px; }
    </style>
</head>
<body>
    <div id="outside-area" style="padding: 16px;">Outside Area</div>
    <div wire:id="cmp-parent"
         wire:snapshot="${escapeHtml(parentSnapshot)}"
         wire:effects="[]"
         data-testid="parent-form">
        <input type="text" data-role="parent-note" wire:model.live="note" value="">
        ${renderDropdownComponent(configs.supplier, { isOpen: false, search: '', selected: null, selectedLabel: null })}
        ${renderDropdownComponent(configs.customer, { open: false, search: '', selected: null, selectedLabel: null })}
        ${renderDropdownComponent(configs.paymentTerm, { isOpen: false, search: '', selected: null, selectedLabel: null })}
    </div>
    <script>
        window.__errors = [];
        window.addEventListener('error', (e) => window.__errors.push(e.message || String(e)));
    </script>
    <script src="/livewire/livewire.js" data-csrf="test-csrf-token" data-uri="/livewire/update"></script>
</body>
</html>`;
            res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            res.end(html);
            return;
        }

        if (req.method === 'POST' && req.url === '/livewire/update') {
            let body = '';
            for await (const chunk of req) {
                body += chunk;
            }
            const payload = JSON.parse(body);

            // Simulate overlapping parent/child response latency when requested
            const delayMs = Number(req.headers['x-test-delay-ms'] || 0) || (payload.components.length > 1 ? 400 : 0);
            if (delayMs > 0) {
                await new Promise((r) => setTimeout(r, delayMs));
            }

            const components = payload.components.map((entry) => {
                const snap = JSON.parse(entry.snapshot);
                if (snap.memo.id === 'cmp-parent') {
                    const state = { ...snap.data, ...(entry.updates || {}) };
                    const nextSnap = JSON.stringify({ ...snap, data: state });
                    return {
                        snapshot: nextSnap,
                        effects: {
                            html: `<div wire:id="cmp-parent" data-testid="parent-form"><input type="text" data-role="parent-note" wire:model.live="note" value="${escapeHtml(state.note || '')}"><!--[if BLOCK]><![endif]--><div wire:id="cmp-supplier"></div><div wire:id="cmp-customer"></div><div wire:id="cmp-payment-term"></div><!--[if ENDBLOCK]><![endif]--></div>`,
                        },
                    };
                }
                const cfg = byId[snap.memo.id];
                const state = { ...snap.data };

                for (const [key, value] of Object.entries(entry.updates || {})) {
                    state[key] = value;
                }

                for (const call of entry.calls || []) {
                    if (call.method === 'select') {
                        const id = String(call.params[0]);
                        const found = cfg.options.find((o) => o.id === id);
                        if (found) {
                            state.selected = found.id;
                            state.selectedLabel = found.name;
                            state[cfg.openProp] = false;
                            state.search = '';
                        }
                    }
                }

                const rendered = renderDropdownComponent(cfg, state);
                const nextSnap = JSON.stringify({
                    ...snap,
                    data: state,
                });

                return {
                    snapshot: nextSnap,
                    effects: {
                        html: rendered,
                    },
                };
            });

            res.writeHead(200, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({ components, assets: [] }));
            return;
        }

        res.writeHead(404);
        res.end('Not Found');
    });

    return new Promise((resolve) => {
        server.listen(0, '127.0.0.1', () => {
            const { port } = server.address();
            resolve({ server, baseUrl: `http://127.0.0.1:${port}` });
        });
    });
}

async function launchBrowser() {
    const chromeBin = findChromeBinary();
    const proc = spawn(
        chromeBin,
        [
            '--headless=new',
            '--no-sandbox',
            '--disable-gpu',
            '--disable-dev-shm-usage',
            '--remote-debugging-port=0',
            'about:blank',
        ],
        { stdio: ['ignore', 'pipe', 'pipe'] }
    );

    const wsUrl = await new Promise((resolve, reject) => {
        let stderr = '';
        const timeout = setTimeout(() => reject(new Error(`Timed out waiting for Chrome DevTools:\n${stderr}`)), 10000);
        proc.stderr.on('data', (chunk) => {
            stderr += chunk.toString();
            const match = stderr.match(/DevTools listening on (ws:\/\/[^\s]+)/);
            if (match) {
                clearTimeout(timeout);
                resolve(match[1]);
            }
        });
        proc.on('exit', (code) => {
            clearTimeout(timeout);
            reject(new Error(`Chrome exited early (${code}):\n${stderr}`));
        });
    });

    // Connect to the first page target
    const port = new URL(wsUrl).port;
    const targets = await fetch(`http://127.0.0.1:${port}/json/list`).then((r) => r.json());
    const pageTarget = targets.find((t) => t.type === 'page');
    assert.ok(pageTarget?.webSocketDebuggerUrl, 'Could not find Chrome page target');

    const ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {
        ws.addEventListener('open', resolve, { once: true });
        ws.addEventListener('error', reject, { once: true });
    });

    let nextId = 1;
    const pending = new Map();
    const eventHandlers = new Set();
    ws.addEventListener('message', (event) => {
        const msg = JSON.parse(event.data);
        if (!msg.id) {
            for (const handler of eventHandlers) {
                handler(msg);
            }
        }
        if (msg.id && pending.has(msg.id)) {
            const { resolve, reject } = pending.get(msg.id);
            pending.delete(msg.id);
            if (msg.error) {
                reject(new Error(msg.error.message));
            } else {
                resolve(msg.result);
            }
        }
    });

    function send(method, params = {}) {
        const id = nextId++;
        return new Promise((resolve, reject) => {
            pending.set(id, { resolve, reject });
            ws.send(JSON.stringify({ id, method, params }));
        });
    }

    async function evaluate(expression) {
        const result = await send('Runtime.evaluate', {
            expression: `(async () => { ${expression} })()`,
            awaitPromise: true,
            returnByValue: true,
        });
        if (result.exceptionDetails) {
            throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
        }
        return result.result?.value;
    }

    async function close() {
        try {
            ws.close();
        } catch {}
        proc.kill('SIGTERM');
    }

    await send('Page.enable');
    await send('Runtime.enable');

    return { send, evaluate, close, onEvent: (handler) => eventHandlers.add(handler) };
}

test('supplier, customer, and payment-term dropdown menus stay visible and interactive after Livewire morphs', async () => {
    const { server, baseUrl } = await createFixtureServer();
    let browser;

    try {
        browser = await launchBrowser();
        await browser.send('Page.navigate', { url: baseUrl });

        // Wait for Livewire + Alpine to initialize and hook morph.updated to detect x-cloak restoration
        await browser.evaluate(`
            await new Promise((resolve, reject) => {
                const start = Date.now();
                const tick = () => {
                    if (window.Livewire && window.Alpine && document.querySelectorAll('[data-testid]').length >= 4) {
                        window.__cloakRestorations = [];
                        window.Livewire.hook('morph.updated', ({ el }) => {
                            if (el.classList && el.classList.contains('dropdown-menu') && el.hasAttribute('x-cloak')) {
                                const root = el.closest('[data-testid]');
                                window.__cloakRestorations.push({
                                    testId: root ? root.getAttribute('data-testid') : 'unknown',
                                    display: getComputedStyle(el).display,
                                });
                            }
                        });
                        return resolve(true);
                    }
                    if (Date.now() - start > 5000) {
                        return reject(new Error('Livewire did not boot: ' + JSON.stringify({
                            hasLivewire: Boolean(window.Livewire),
                            hasAlpine: Boolean(window.Alpine),
                            count: document.querySelectorAll('[data-testid]').length,
                            readyState: document.readyState,
                            errors: window.__errors,
                        })));
                    }
                    setTimeout(tick, 50);
                };
                tick();
            });
        `);

        const dropdowns = [
            { testId: 'supplier-dropdown', searchTerm: 'Beta', expectedOption: 'Supplier Beta', secondOption: 'Supplier Gamma' },
            { testId: 'customer-dropdown', searchTerm: 'Two', expectedOption: 'Customer Two', secondOption: 'Customer Three' },
            { testId: 'payment-term-dropdown', searchTerm: '30', expectedOption: 'Net 30', secondOption: 'Net 15' },
        ];

        for (const dd of dropdowns) {
            // 1. Initially closed menu must stay hidden (no flash open)
            const initialDisplay = await browser.evaluate(`
                const menu = document.querySelector('[data-testid="${dd.testId}"] .dropdown-menu');
                return getComputedStyle(menu).display;
            `);
            assert.equal(initialDisplay, 'none', `${dd.testId}: initially closed menu should be hidden`);

            // 2. Open menu -> Livewire entangled update morphs component with x-cloak in server HTML
            const afterOpen = await browser.evaluate(`
                const root = document.querySelector('[data-testid="${dd.testId}"]');
                const trigger = root.querySelector('[data-role="trigger"]');
                const menu = root.querySelector('.dropdown-menu');
                trigger.click();
                await new Promise((r) => setTimeout(r, 250));
                return {
                    display: getComputedStyle(menu).display,
                    hasCloak: menu.hasAttribute('x-cloak'),
                };
            `);
            assert.notEqual(
                afterOpen.display,
                'none',
                `${dd.testId}: menu became invisible after Livewire morph (hasCloak=${afterOpen.hasCloak})`
            );
            assert.equal(afterOpen.hasCloak, false, `${dd.testId}: x-cloak should not be restored on open menu`);

            // 3. Search inside open menu -> children must still morph and filter options
            const searchResult = await browser.evaluate(`
                const root = document.querySelector('[data-testid="${dd.testId}"]');
                const input = root.querySelector('[data-role="search"]');
                const menu = root.querySelector('.dropdown-menu');
                input.value = ${JSON.stringify(dd.searchTerm)};
                input.dispatchEvent(new Event('input', { bubbles: true }));
                await new Promise((r) => setTimeout(r, 250));
                const items = Array.from(menu.querySelectorAll('.dropdown-item')).map((el) => el.textContent.trim());
                return {
                    display: getComputedStyle(menu).display,
                    items,
                };
            `);
            assert.notEqual(searchResult.display, 'none', `${dd.testId}: menu should remain visible while searching`);
            assert.deepEqual(searchResult.items, [dd.expectedOption], `${dd.testId}: search results should refresh`);

            // 4. Select filtered option -> label updates and menu closes
            const afterSelect = await browser.evaluate(`
                const root = document.querySelector('[data-testid="${dd.testId}"]');
                const menu = root.querySelector('.dropdown-menu');
                const item = menu.querySelector('.dropdown-item');
                item.click();
                await new Promise((r) => setTimeout(r, 250));
                return {
                    label: root.querySelector('[data-role="label"]').textContent.trim(),
                    display: getComputedStyle(menu).display,
                };
            `);
            assert.equal(afterSelect.label, dd.expectedOption, `${dd.testId}: selected label should update`);
            assert.equal(afterSelect.display, 'none', `${dd.testId}: menu should close after selection`);

            // 5. Reopen after selection and verify menu is visible again, then click outside to close
            const afterReopenAndOutside = await browser.evaluate(`
                const root = document.querySelector('[data-testid="${dd.testId}"]');
                const trigger = root.querySelector('[data-role="trigger"]');
                const menu = root.querySelector('.dropdown-menu');
                const cloakBeforeReopen = menu.hasAttribute('x-cloak');
                trigger.click();
                await new Promise((r) => setTimeout(r, 250));
                const reopenDisplay = getComputedStyle(menu).display;
                const reopenCloak = menu.hasAttribute('x-cloak');

                document.getElementById('outside-area').click();
                await new Promise((r) => setTimeout(r, 250));
                return {
                    cloakBeforeReopen,
                    reopenDisplay,
                    reopenCloak,
                    outsideDisplay: getComputedStyle(menu).display,
                    labelAfterOutside: root.querySelector('[data-role="label"]').textContent.trim(),
                };
            `);
            assert.equal(
                afterReopenAndOutside.cloakBeforeReopen,
                false,
                `${dd.testId}: Livewire morph must not restore x-cloak on menu container`
            );
            assert.notEqual(
                afterReopenAndOutside.reopenDisplay,
                'none',
                `${dd.testId}: menu should reopen visibly (hasCloak=${afterReopenAndOutside.reopenCloak})`
            );
            assert.equal(afterReopenAndOutside.outsideDisplay, 'none', `${dd.testId}: outside click should close menu`);
            assert.equal(
                afterReopenAndOutside.labelAfterOutside,
                dd.expectedOption,
                `${dd.testId}: outside click should preserve selection`
            );
        }

        const cloakRestorations = await browser.evaluate(`return window.__cloakRestorations;`);
        assert.deepEqual(
            cloakRestorations,
            [],
            `Livewire morph restored x-cloak onto dropdown menu containers: ${JSON.stringify(cloakRestorations)}`
        );

        // 6. Overlapping delayed (~400ms) parent + child updates
        const overlapResult = await browser.evaluate(`
            const parentNote = document.querySelector('[data-role="parent-note"]');
            const supplierRoot = document.querySelector('[data-testid="supplier-dropdown"]');
            const termRoot = document.querySelector('[data-testid="payment-term-dropdown"]');
            const supplierTrigger = supplierRoot.querySelector('[data-role="trigger"]');
            const termTrigger = termRoot.querySelector('[data-role="trigger"]');
            const supplierMenu = supplierRoot.querySelector('.dropdown-menu');
            const termMenu = termRoot.querySelector('.dropdown-menu');

            // Fire a parent update + payment-term open in the same tick (bundled 400ms delayed response)
            parentNote.value = 'Overlapping parent update';
            parentNote.dispatchEvent(new Event('input', { bubbles: true }));
            termTrigger.click();

            // While the 400ms parent+child request is still in flight (~100ms), click supplier trigger to open it
            await new Promise((r) => setTimeout(r, 100));
            supplierTrigger.click();

            // Wait for both overlapping responses to settle
            await new Promise((r) => setTimeout(r, 700));

            return {
                supplierDisplay: getComputedStyle(supplierMenu).display,
                supplierCloak: supplierMenu.hasAttribute('x-cloak'),
                termDisplay: getComputedStyle(termMenu).display,
                termCloak: termMenu.hasAttribute('x-cloak'),
                cloakRestorations: window.__cloakRestorations,
            };
        `);
        assert.notEqual(overlapResult.supplierDisplay, 'none', 'supplier menu must remain visible after overlapping parent/child updates');
        assert.equal(overlapResult.supplierCloak, false, 'supplier menu must not regain x-cloak after overlapping updates');
        assert.equal(overlapResult.termCloak, false, 'payment-term menu must not regain x-cloak after overlapping updates');
        assert.deepEqual(overlapResult.cloakRestorations, [], 'no x-cloak restorations during overlapping parent/child updates');
    } finally {
        if (browser) {
            await browser.close();
        }
        server.close();
    }
});

// Opt-in integration comparison. Uses the running application's real parent and
// reactive children, without creating documents or changing server templates.
// Credentials are supplied only through ERP_BROWSER_EMAIL / ERP_BROWSER_PASSWORD.
test('authenticated purchase menu reproduces the original freeze and stays visible with the fix', {
    skip: !process.env.ERP_BROWSER_URL,
    timeout: 120000,
}, async () => {
    assert.ok(process.env.ERP_BROWSER_EMAIL && process.env.ERP_BROWSER_PASSWORD, 'Set ERP_BROWSER_EMAIL and ERP_BROWSER_PASSWORD');
    const origin = new URL(process.env.ERP_BROWSER_URL).origin;
    const browser = await launchBrowser();
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    const stripMenuProtection = (html) => html.replace(/(<div\s+class="dropdown-menu[^>]*?)\s+wire:ignore\.self/g, '$1');
    let interceptionError;
    let intercepted = 0;
    let intercepting = false;

    browser.onEvent(async (event) => {
        if (event.method !== 'Fetch.requestPaused' || !intercepting) return;
        const response = event.params;
        try {
            const result = await browser.send('Fetch.getResponseBody', { requestId: response.requestId });
            let body = result.base64Encoded ? Buffer.from(result.body, 'base64').toString() : result.body;
            let changed = false;
            if (response.request.url.includes('/livewire/update')) {
                const payload = JSON.parse(body);
                for (const component of payload.components ?? []) {
                    if (!component.effects?.html) continue;
                    const html = stripMenuProtection(component.effects.html);
                    changed ||= html !== component.effects.html;
                    component.effects.html = html;
                }
                body = JSON.stringify(payload);
            } else {
                const html = stripMenuProtection(body);
                changed = html !== body;
                body = html;
            }
            if (changed) intercepted++;
            await browser.send('Fetch.fulfillRequest', {
                requestId: response.requestId,
                responseCode: response.responseStatusCode,
                responseHeaders: response.responseHeaders.filter((header) => !['content-length', 'content-encoding', 'transfer-encoding'].includes(header.name.toLowerCase())),
                body: Buffer.from(body).toString('base64'),
            });
        } catch (error) {
            if (intercepting) interceptionError ??= error;
            await browser.send('Fetch.continueRequest', { requestId: response.requestId }).catch(() => {});
        }
    });

    try {
        await browser.send('Page.navigate', { url: `${origin}/login` });
        await wait(1200);
        await browser.evaluate(`
            document.querySelector('[name=email]').value = ${JSON.stringify(process.env.ERP_BROWSER_EMAIL)};
            document.querySelector('[name=password]').value = ${JSON.stringify(process.env.ERP_BROWSER_PASSWORD)};
            document.querySelector('form').requestSubmit();
        `);
        let loggedIn = false;
        for (let attempt = 0; attempt < 40; attempt++) {
            await wait(250);
            try {
                loggedIn = await browser.evaluate(`return location.pathname !== '/login' && document.querySelector('main') !== null;`);
                if (loggedIn) break;
            } catch { /* The login redirect can destroy the execution context. */ }
        }
        assert.ok(loggedIn, 'Local application login did not complete');
        await browser.send('Network.enable');

        for (const original of [true, false]) {
            if (original) {
                intercepting = true;
                await browser.send('Fetch.enable', { patterns: [
                    { urlPattern: `${origin}/purchases/create*`, requestStage: 'Response' },
                    { urlPattern: `${origin}/livewire/update*`, requestStage: 'Response' },
                ] });
            } else {
                intercepting = false;
                await browser.send('Fetch.disable');
            }
            await browser.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
            await browser.send('Page.navigate', { url: `${origin}/purchases/create` });
            await wait(1800);
            const terms = await browser.evaluate(`
                const c = Livewire.all().find(c => c.name === 'modules.purchase.payment-term-search-dropdown');
                return c.reactive.options.filter(t => t.name.toLowerCase() !== 'custom').slice(0, 3).map(t => String(t.id));
            `);
            assert.equal(terms.length, 3, 'Provide at least three active payment terms in the local app');
            await browser.send('Network.emulateNetworkConditions', { offline: false, latency: 400, downloadThroughput: 175000, uploadThroughput: 175000 });
            let frozen = false;
            for (let iteration = 0; iteration < 6; iteration++) {
                await browser.evaluate(`
                    const c = Livewire.all().find(c => c.name === 'modules.purchase.payment-term-search-dropdown');
                    if (!c.reactive.isOpen) c.el.querySelector('button.form-control').click();
                `);
                await wait(1000);
                const state = await browser.evaluate(`
                    const c = Livewire.all().find(c => c.name === 'modules.purchase.payment-term-search-dropdown');
                    const menu = c.el.querySelector('.dropdown-menu');
                    return { open: c.reactive.isOpen, hidden: getComputedStyle(menu).display === 'none', cloak: menu.hasAttribute('x-cloak') };
                `);
                assert.ok(state.open, 'The menu should be open after its trigger is clicked');
                if (state.hidden) {
                    frozen = true;
                    assert.ok(state.cloak, 'The reproduced freeze must be caused by the restored cloak');
                    break;
                }
                await browser.evaluate(`
                    const c = Livewire.all().find(c => c.name === 'modules.purchase.payment-term-search-dropdown');
                    [...c.el.querySelectorAll('button')].find(e => e.getAttribute('wire:click') === ${JSON.stringify("select('")} + ${JSON.stringify(terms[iteration % terms.length])} + ${JSON.stringify("')")}).click();
                `);
                await wait(100);
                await browser.evaluate(`
                    const date = document.querySelector('#date');
                    const value = new Date(date.value + 'T12:00:00');
                    value.setDate(value.getDate() + ${iteration % 2 ? -1 : 1});
                    date.value = value.toISOString().slice(0, 10);
                    date.dispatchEvent(new Event('input', { bubbles: true }));
                    date.dispatchEvent(new Event('change', { bubbles: true }));
                    const supplier = Livewire.all().find(c => c.name === 'modules.people.supplier-search-dropdown');
                    if (!supplier.reactive.isOpen) supplier.el.querySelector('button.form-control').click();
                `);
                await wait(1400);
                await browser.evaluate(`document.querySelector('label[for=reference]').click();`);
                await wait(450);
            }
            assert.equal(frozen, original, original ? 'Original browser-only markup must reproduce a persistent hidden menu' : 'Fixed markup must remain visible after overlapping updates');
            assert.ifError(interceptionError);
        }
        assert.ok(intercepted > 0, 'The original-markup comparison must actually remove the menu protection');
    } finally {
        intercepting = false;
        await browser.send('Fetch.disable').catch(() => {});
        await browser.close();
    }
});
