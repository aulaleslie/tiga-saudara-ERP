const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const otpModalView = fs.readFileSync(
    path.resolve(__dirname, '../../Resources/views/sell/modals/action_otp_approval.blade.php'),
    'utf8'
);
const sellView = fs.readFileSync(
    path.resolve(__dirname, '../../Resources/views/sell.blade.php'),
    'utf8'
);

const otpModalScript = otpModalView.match(/<script>([\s\S]*?)<\/script>/)?.[1];

function createClassList(initial = []) {
    const set = new Set(initial);
    return {
        add(...cls) { cls.forEach((c) => set.add(c)); },
        remove(...cls) { cls.forEach((c) => set.delete(c)); },
        toggle(c, force) {
            if (force === undefined) {
                if (set.has(c)) { set.delete(c); return false; }
                set.add(c); return true;
            }
            if (force) set.add(c); else set.delete(c);
            return Boolean(force);
        },
        contains(c) { return set.has(c); },
        toArray() { return Array.from(set); },
    };
}

function createElement(id, tagName = 'DIV', initialClasses = []) {
    const attrs = {};
    const listeners = {};
    const el = {
        id,
        tagName,
        value: '',
        textContent: '',
        innerHTML: '',
        disabled: false,
        isConnected: true,
        children: [],
        className: initialClasses.join(' '),
        classList: createClassList(initialClasses),
        appendChild(child) { this.children.push(child); return child; },
        addEventListener(type, fn) {
            listeners[type] = listeners[type] || [];
            listeners[type].push(fn);
        },
        async dispatch(type) {
            const fns = listeners[type] || [];
            for (const fn of fns) {
                await fn({ target: el });
            }
        },
        setAttribute(k, v) { attrs[k] = String(v); },
        getAttribute(k) { return Object.prototype.hasOwnProperty.call(attrs, k) ? attrs[k] : null; },
        removeAttribute(k) { delete attrs[k]; },
    };
    return el;
}

function setupOtpModalHarness(fetchImpl) {
    assert.ok(otpModalScript, 'action_otp_approval.blade.php must contain its script');

    const elements = {
        posActionOtpModal: createElement('posActionOtpModal'),
        posActionOtpActionContext: createElement('posActionOtpActionContext', 'DIV', ['d-none']),
        posActionOtpContextNote: createElement('posActionOtpContextNote'),
        posActionOtpSupervisorSearch: createElement('posActionOtpSupervisorSearch', 'INPUT'),
        posActionOtpSupervisorSelect: createElement('posActionOtpSupervisorSelect', 'SELECT'),
        posActionOtpCodeInput: createElement('posActionOtpCodeInput', 'INPUT'),
        posActionOtpSubmitBtn: createElement('posActionOtpSubmitBtn', 'BUTTON'),
        posActionOtpFallbackQueueBtn: createElement('posActionOtpFallbackQueueBtn', 'BUTTON'),
        posActionOtpNoSupervisorAlert: createElement('posActionOtpNoSupervisorAlert', 'DIV', ['d-none']),
        posActionOtpErrorAlert: createElement('posActionOtpErrorAlert', 'DIV', ['d-none']),
        posActionOtpCloseBtn: createElement('posActionOtpCloseBtn', 'BUTTON'),
    };

    const modalEvents = [];
    const jqHandlers = {};
    const jQuery = () => ({
        modal(action) { modalEvents.push(action); },
        on(event, fn) {
            jqHandlers[event] = jqHandlers[event] || [];
            jqHandlers[event].push(fn);
        },
        trigger(event, evtObj) {
            (jqHandlers[event] || []).forEach((fn) => fn(evtObj));
        },
    });

    const document = {
        getElementById(id) { return elements[id] || null; },
        querySelector(sel) {
            if (sel === 'meta[name="csrf-token"]') return { getAttribute: () => 'csrf-test' };
            return null;
        },
        createElement(tag) { return createElement('', tag.toUpperCase()); },
        addEventListener() {},
    };

    const windowObj = {
        jQuery,
        addEventListener() {},
    };

    vm.runInNewContext(otpModalScript, {
        window: windowObj,
        document,
        fetch: fetchImpl,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        encodeURIComponent,
        console,
    });

    return { window: windowObj, elements, modalEvents, jqHandlers };
}

function extractApprovalManagerScript() {
    const startIdx = sellView.indexOf('const SCOPED_FAST_OTP_ACTIONS = new Set([');
    const endIdx = sellView.indexOf('function getLineEndpoint(lineId)');
    assert.ok(startIdx > 0 && endIdx > startIdx, 'ApprovalManager block must exist in sell.blade.php');
    return sellView.slice(startIdx, endIdx);
}

function setupApprovalManagerHarness({ swalHandler, jsonRequestHandler, otpModalImpl } = {}) {
    const managerScript = extractApprovalManagerScript();
    const statusLogs = [];
    const renderedSnapshots = [];
    const clientPendingApprovals = {};
    const windowObj = {
        PosActionOtpModal: otpModalImpl || { open() {} },
    };

    const context = {
        window: windowObj,
        document: {
            querySelector: () => null,
        },
        Swal: {
            fire: swalHandler || (async () => ({ isDismissed: true })),
        },
        jsonRequest: jsonRequestHandler || (async () => ({})),
        renderCart: (snapshot) => { renderedSnapshots.push(snapshot); },
        setCartStatus: (msg, tone) => { statusLogs.push({ msg, tone }); },
        cartShowEndpoint: '/pos/sell/cart',
        clientPendingApprovals,
        console,
    };

    vm.runInNewContext(managerScript, context);
    return {
        ApprovalManager: windowObj.ApprovalManager,
        statusLogs,
        renderedSnapshots,
        clientPendingApprovals,
    };
}

// ============================================================================
// Task 2.1: Shared OTP modal opt-in fast mode, reset on open, repeat-submit guard
// ============================================================================

test('Task 2.1: shared OTP modal supports opt-in fast_execute mode, awaits callback, prevents repeated submit, and resets for default callers', async () => {
    let approveCalls = 0;
    let resolveCallback;
    const callbackPromise = new Promise((r) => { resolveCallback = r; });

    const { window, elements, modalEvents } = setupOtpModalHarness(async (url) => {
        if (url.includes('/supervisors/search')) {
            return { ok: true, json: async () => ({ results: [{ id: 7, name: 'Sup A', email: 'sup@test.local' }] }) };
        }
        if (url.includes('/approve-otp')) {
            approveCalls++;
            return { ok: true, json: async () => ({ approval_token: 'tok-fast-1', action_type: 'LINE_REMOVE' }) };
        }
        throw new Error('Unexpected fetch: ' + url);
    });

    let callbackToken = null;
    window.PosActionOtpModal.open({
        mode: 'fast_execute',
        requestId: 101,
        actionType: 'LINE_REMOVE',
        actionContext: {
            title: 'Hapus Item Keranjang',
            details: [{ label: 'Produk', value: 'Kopi Tubruk' }],
        },
        onApproved: async (data) => {
            callbackToken = data.approval_token;
            await callbackPromise;
        },
    });

    // Wait for supervisor load
    await new Promise((r) => setTimeout(r, 10));

    assert.equal(elements.posActionOtpSubmitBtn.textContent, 'Verifikasi & Jalankan');
    assert.equal(elements.posActionOtpFallbackQueueBtn.textContent, 'Tanpa OTP');
    assert.equal(elements.posActionOtpActionContext.classList.contains('d-none'), false);
    assert.equal(elements.posActionOtpActionContext.children[0].textContent, 'Hapus Item Keranjang');

    elements.posActionOtpSupervisorSelect.value = '7';
    elements.posActionOtpCodeInput.value = '123456';
    await elements.posActionOtpCodeInput.dispatch('input');
    assert.equal(elements.posActionOtpSubmitBtn.disabled, false);

    // Click submit twice concurrently; second click must be ignored while callback is pending
    const firstSubmit = elements.posActionOtpSubmitBtn.dispatch('click');
    const secondSubmit = elements.posActionOtpSubmitBtn.dispatch('click');
    await new Promise((r) => setTimeout(r, 10));

    assert.equal(approveCalls, 1);
    assert.equal(elements.posActionOtpSubmitBtn.disabled, true);
    assert.equal(elements.posActionOtpSubmitBtn.textContent, 'Menjalankan...');

    resolveCallback();
    await Promise.all([firstSubmit, secondSubmit]);

    assert.equal(callbackToken, 'tok-fast-1');
    assert.ok(modalEvents.includes('hide'));

    // Next open by a default (excluded) caller must reset to approval_only mode
    window.PosActionOtpModal.open({
        requestId: 202,
        actionType: 'RETURN_PAYOUT',
        onApproved: () => {},
    });

    assert.equal(elements.posActionOtpSubmitBtn.textContent, 'Verifikasi OTP');
    assert.equal(elements.posActionOtpFallbackQueueBtn.textContent, 'Gunakan Antrian Persetujuan');
    assert.equal(elements.posActionOtpActionContext.classList.contains('d-none'), true);
    assert.match(elements.posActionOtpContextNote.innerHTML, /Lanjutkan/);
});

// ============================================================================
// Task 1.1: Route chooser before reason, dismissal, unchanged direct authority
// ============================================================================

test('Task 1.1: scoped actions show Dengan OTP / Tanpa OTP before reason, dismissal creates no request, direct authority skips chooser', async () => {
    const swalPrompts = [];
    const requests = [];

    const { ApprovalManager } = setupApprovalManagerHarness({
        swalHandler: async (opts) => {
            swalPrompts.push(opts);
            return { isDismissed: true };
        },
        jsonRequestHandler: async (url, method, body) => {
            requests.push({ url, method, body });
            return {};
        },
    });

    // Direct authority: actionFn succeeds -> no Swal, no approval request
    const directBtn = createElement('direct-btn', 'BUTTON');
    let directRan = 0;
    const directResult = await ApprovalManager.wrapAction(
        directBtn, 'Kosongkan Keranjang', 'CART_CLEAR', 'pos_session', 1, {},
        async () => { directRan++; }
    );
    assert.equal(directResult, true);
    assert.equal(directRan, 1);
    assert.equal(swalPrompts.length, 0);
    assert.equal(requests.length, 0);

    // Restricted user dismisses route chooser -> chooser shown first (no reason input), no request created
    const restrictedBtn = createElement('restricted-btn', 'BUTTON');
    const restrictedResult = await ApprovalManager.wrapAction(
        restrictedBtn, 'Kosongkan Keranjang', 'CART_CLEAR', 'pos_session', 1, {},
        async () => { throw new Error('APPROVAL_REQUIRED'); }
    );
    assert.equal(restrictedResult, false);
    assert.equal(swalPrompts.length, 1);
    assert.equal(swalPrompts[0].confirmButtonText, 'Dengan OTP');
    assert.equal(swalPrompts[0].denyButtonText, 'Tanpa OTP');
    assert.equal(swalPrompts[0].input, undefined);
    assert.equal(requests.length, 0);
});

// ============================================================================
// Task 2.2: All 5 scoped actions execute once without Lanjutkan & clear own pending state
// ============================================================================

test('Task 2.2: all five scoped cart actions execute once on OTP approval, refresh cart, and clear only their own pending state', async () => {
    const scopedActions = [
        { actionType: 'QTY_REDUCE', targetType: 'pos_cart_line', targetId: 10, payload: { qty: 2 } },
        { actionType: 'LINE_REMOVE', targetType: 'pos_cart_line', targetId: 10, payload: {} },
        { actionType: 'CART_CLEAR', targetType: 'pos_session', targetId: 5, payload: {} },
        { actionType: 'LINE_UNIT_PRICE_OVERRIDE', targetType: 'pos_cart_line', targetId: 10, payload: { requested_unit_price: 9000 } },
        { actionType: 'LINE_TOTAL_OVERRIDE', targetType: 'pos_cart_line', targetId: 10, payload: { requested_total: 18000 } },
    ];

    for (const spec of scopedActions) {
        let openedOtpOptions = null;
        const createdRequests = [];
        let executedTokens = [];

        const { ApprovalManager, clientPendingApprovals } = setupApprovalManagerHarness({
            swalHandler: async (opts) => {
                // Must NEVER ask for Lanjutkan or reason
                assert.notEqual(opts.confirmButtonText, 'Lanjutkan');
                assert.equal(opts.input, undefined);
                return { isConfirmed: true }; // Dengan OTP
            },
            jsonRequestHandler: async (url, method, body) => {
                if (url === '/pos/sell/approval-requests' && method === 'POST') {
                    createdRequests.push(body);
                    return { request_id: 500 + createdRequests.length, cart_snapshot: { lines: [] } };
                }
                return {};
            },
            otpModalImpl: {
                open(opts) { openedOtpOptions = opts; },
            },
        });

        // Pre-seed an unrelated pending action on the same line to verify isolation
        clientPendingApprovals[10] = { UNRELATED_ACTION: { requestId: 999, status: 'PENDING' } };

        const btn = createElement('btn-' + spec.actionType, 'BUTTON');
        await ApprovalManager.wrapAction(
            btn,
            'Action',
            spec.actionType,
            spec.targetType,
            spec.targetId,
            spec.payload,
            async (token) => {
                if (!token) throw new Error('APPROVAL_REQUIRED');
                executedTokens.push(token);
            },
            { actionContext: { title: spec.actionType } }
        );

        assert.equal(createdRequests.length, 1);
        assert.equal(createdRequests[0].reason, null, `${spec.actionType} OTP request must have null reason`);
        assert.ok(openedOtpOptions, `${spec.actionType} must open OTP modal`);
        assert.equal(openedOtpOptions.mode, 'fast_execute');
        assert.equal(openedOtpOptions.submitLabel, 'Verifikasi & Jalankan');

        // Simulate OTP approval callback
        await openedOtpOptions.onApproved({ approval_token: 'tok-' + spec.actionType });

        assert.deepEqual(executedTokens, ['tok-' + spec.actionType], `${spec.actionType} must execute exactly once`);
        assert.equal(clientPendingApprovals[10][spec.actionType], undefined, `${spec.actionType} pending state must be cleared`);
        assert.deepEqual(clientPendingApprovals[10].UNRELATED_ACTION, { requestId: 999, status: 'PENDING' });
    }
});

// ============================================================================
// Task 3.1: Failed OTP, no supervisor, queue fallback reuses request, close does not mutate
// ============================================================================

test('Task 3.1: failed OTP leaves cart unchanged, no supervisor shows warning, fallback reuses existing request without duplicate', async () => {
    let fallbackCalledWith = null;
    const { window, elements } = setupOtpModalHarness(async (url) => {
        if (url.includes('/supervisors/search')) {
            return { ok: true, json: async () => ({ results: [] }) };
        }
        if (url.includes('/approve-otp')) {
            return { ok: false, json: async () => ({ message: 'Kode OTP salah.' }) };
        }
        throw new Error('Unexpected fetch');
    });

    let approvedCalled = false;
    window.PosActionOtpModal.open({
        mode: 'fast_execute',
        requestId: 777,
        actionType: 'LINE_REMOVE',
        onApproved: async () => { approvedCalled = true; },
        onFallbackQueue: (reqId) => { fallbackCalledWith = reqId; },
    });

    await new Promise((r) => setTimeout(r, 10));
    assert.equal(elements.posActionOtpNoSupervisorAlert.classList.contains('d-none'), false);

    // Trigger close -> must not mutate
    await elements.posActionOtpCloseBtn.dispatch('click');
    assert.equal(approvedCalled, false);

    // Trigger fallback -> reuses requestId 777
    await elements.posActionOtpFallbackQueueBtn.dispatch('click');
    assert.equal(fallbackCalledWith, 777);
    assert.equal(approvedCalled, false);
});

// ============================================================================
// Task 3.2: Execution failure after OTP approval reconciles state without auto-replay
// ============================================================================

test('Task 3.2: execution failure after OTP approval reports failure, refreshes cart and request status, and does not replay', async () => {
    let openedOtpOptions = null;
    let executionAttempts = 0;
    const fetchedUrls = [];

    const { ApprovalManager, statusLogs, renderedSnapshots } = setupApprovalManagerHarness({
        swalHandler: async () => ({ isConfirmed: true }),
        jsonRequestHandler: async (url, method) => {
            fetchedUrls.push(`${method} ${url}`);
            if (url === '/pos/sell/approval-requests' && method === 'POST') {
                return { request_id: 888 };
            }
            if (url === '/pos/sell/cart' && method === 'GET') {
                return { cart_snapshot: { lines: [{ line_id: 10, qty: 3 }] } };
            }
            if (url === '/pos/sell/approval-requests/888' && method === 'GET') {
                return { state: 'approved', approval_token: 'tok-888' };
            }
            return {};
        },
        otpModalImpl: {
            open(opts) { openedOtpOptions = opts; },
        },
    });

    const btn = createElement('btn-fail', 'BUTTON');
    await ApprovalManager.startScopedOtpRequest(
        btn, 'Hapus', 'LINE_REMOVE', 'pos_cart_line', 10, {},
        async () => {
            executionAttempts++;
            throw new Error('Keranjang telah berubah.');
        }
    );

    await openedOtpOptions.onApproved({ approval_token: 'tok-888' });

    assert.equal(executionAttempts, 1, 'Must not auto-replay failed execution');
    assert.ok(fetchedUrls.includes('GET /pos/sell/cart'), 'Must refresh authoritative cart');
    assert.ok(fetchedUrls.includes('GET /pos/sell/approval-requests/888'), 'Must reconcile request status');
    assert.equal(renderedSnapshots.length, 1);
    assert.ok(
        statusLogs.some((s) => s.tone === 'text-danger' && s.msg.includes('Persetujuan OTP berhasil, tetapi eksekusi gagal')),
        'Must distinguish approval success from execution failure'
    );
    assert.equal(btn.getAttribute('data-approval-token'), 'tok-888', 'Must permit deliberate recovery');
});

// ============================================================================
// Task 3.3: Initial Tanpa OTP preserves optional reason & queue states
// ============================================================================

test('Task 3.3: initial Tanpa OTP collects optional reason, creates queue request without second OTP chooser, and preserves queue states', async () => {
    const swalCalls = [];
    const createdRequests = [];
    let otpOpened = false;

    const { ApprovalManager, statusLogs } = setupApprovalManagerHarness({
        swalHandler: async (opts) => {
            swalCalls.push(opts);
            if (opts.denyButtonText === 'Tanpa OTP') {
                return { isDenied: true };
            }
            if (opts.input === 'textarea') {
                return { isDismissed: false, value: 'Permintaan pelanggan' };
            }
            return { isDismissed: true };
        },
        jsonRequestHandler: async (url, method, body) => {
            if (url === '/pos/sell/approval-requests' && method === 'POST') {
                createdRequests.push(body);
                return { request_id: 901 };
            }
            if (url === '/pos/sell/approval-requests/901' && method === 'GET') {
                return { state: 'rejected', decision_reason: 'Tidak sesuai kebijakan' };
            }
            return {};
        },
        otpModalImpl: {
            open() { otpOpened = true; },
        },
    });

    const btn = createElement('btn-queue', 'BUTTON');
    await ApprovalManager.wrapAction(
        btn, 'Hapus', 'LINE_REMOVE', 'pos_cart_line', 10, {},
        async () => { throw new Error('APPROVAL_REQUIRED'); }
    );

    assert.equal(swalCalls.length, 2, 'Chooser + optional reason only (no second OTP chooser)');
    assert.equal(createdRequests.length, 1);
    assert.equal(createdRequests[0].reason, 'Permintaan pelanggan');
    assert.equal(otpOpened, false);
    assert.equal(btn.getAttribute('data-approval-pending'), '901');

    // Check rejected state
    await ApprovalManager.checkApproval(btn, 'Hapus', '901');
    assert.ok(statusLogs.some((s) => s.msg.includes('Permintaan ditolak') && s.msg.includes('Tidak sesuai kebijakan')));
    assert.equal(btn.getAttribute('data-approval-pending'), null);
});

// ============================================================================
// Review regression checks (P1 & P2 findings)
// ============================================================================

test('Review P1 & P2: override click handler uses overrideControl.label, pending state clears before renderCart, and OTP modal disables fallback/close while submitting', async () => {
    // P1: restricted row-override click handler must reference overrideControl.label, not undefined control.label
    assert.ok(
        sellView.includes('ApprovalManager.chooseApprovalRoute(overrideControl.label)'),
        'Override click handler must pass overrideControl.label'
    );
    assert.equal(
        sellView.includes('ApprovalManager.chooseApprovalRoute(control.label)'),
        false,
        'Undefined control.label must not be referenced in override click handler'
    );

    // P2: clientPendingApprovals must be cleared before renderCart in both qty-reduce and row-override callbacks
    const qtyClearIdx = sellView.indexOf("ApprovalManager.clearLinePendingApproval(capturedLineId, 'QTY_REDUCE');");
    assert.ok(qtyClearIdx > 0, 'QTY_REDUCE callback must clear pending approval');
    const qtyRenderIdx = sellView.indexOf('renderCart(response.cart_snapshot || null);', qtyClearIdx);
    assert.ok(qtyRenderIdx > qtyClearIdx && qtyRenderIdx - qtyClearIdx < 120, 'QTY_REDUCE must clear pending state immediately before renderCart');

    const overrideClearIdx = sellView.indexOf('ApprovalManager.clearLinePendingApproval(capturedLineId, control.actionType);');
    assert.ok(overrideClearIdx > 0, 'Row override callback must clear pending approval');
    const overrideRenderIdx = sellView.indexOf('renderCart(response.cart_snapshot || null);', overrideClearIdx);
    assert.ok(overrideRenderIdx > overrideClearIdx && overrideRenderIdx - overrideClearIdx < 120, 'Row override must clear pending state immediately before renderCart');

    // P2: OTP modal disables fallback and close buttons while submitting and guards in-flight responses by generation
    let resolveApprove;
    const approvePromise = new Promise((r) => { resolveApprove = r; });
    const { window, elements } = setupOtpModalHarness(async (url) => {
        if (url.includes('/supervisors/search')) {
            return { ok: true, json: async () => ({ results: [{ id: 9, name: 'Sup B', email: 'supb@test.local' }] }) };
        }
        if (url.includes('/approve-otp')) {
            await approvePromise;
            return { ok: true, json: async () => ({ approval_token: 'tok-late' }) };
        }
        throw new Error('Unexpected fetch');
    });

    let executed = false;
    let fallbackCalled = false;
    window.PosActionOtpModal.open({
        mode: 'fast_execute',
        requestId: 333,
        actionType: 'LINE_REMOVE',
        onApproved: async () => { executed = true; },
        onFallbackQueue: () => { fallbackCalled = true; },
    });

    await new Promise((r) => setTimeout(r, 10));
    elements.posActionOtpSupervisorSelect.value = '9';
    elements.posActionOtpCodeInput.value = '654321';
    await elements.posActionOtpCodeInput.dispatch('input');

    const submitPromise = elements.posActionOtpSubmitBtn.dispatch('click');
    await new Promise((r) => setTimeout(r, 10));

    // While submitting, fallback and close must be disabled and clicking fallback must be ignored
    assert.equal(elements.posActionOtpFallbackQueueBtn.disabled, true);
    assert.equal(elements.posActionOtpCloseBtn.disabled, true);
    await elements.posActionOtpFallbackQueueBtn.dispatch('click');
    assert.equal(fallbackCalled, false);

    // If modal is reopened (invalidating generation) before in-flight response arrives, late response must NOT execute old callback
    window.PosActionOtpModal.open({
        mode: 'approval_only',
        requestId: 444,
        actionType: 'RETURN_PAYOUT',
        onApproved: () => {},
    });
    resolveApprove();
    await submitPromise;
    assert.equal(executed, false, 'Stale in-flight OTP response must not execute invalidated callback');
});

test('Review P2: Escape (hide.bs.modal) is prevented while OTP is being verified and programmatic hide still works after completion', async () => {
    let resolveApprove;
    const approvePromise = new Promise((r) => { resolveApprove = r; });
    const { window, elements, modalEvents, jqHandlers } = setupOtpModalHarness(async (url) => {
        if (url.includes('/supervisors/search')) {
            return { ok: true, json: async () => ({ results: [{ id: 12, name: 'Sup C', email: 'supc@test.local' }] }) };
        }
        if (url.includes('/approve-otp')) {
            await approvePromise;
            return { ok: true, json: async () => ({ approval_token: 'tok-esc' }) };
        }
        throw new Error('Unexpected fetch');
    });

    let executedToken = null;
    window.PosActionOtpModal.open({
        mode: 'fast_execute',
        requestId: 555,
        actionType: 'LINE_REMOVE',
        onApproved: async (data) => { executedToken = data.approval_token; },
    });

    await new Promise((r) => setTimeout(r, 10));
    elements.posActionOtpSupervisorSelect.value = '12';
    elements.posActionOtpCodeInput.value = '112233';
    await elements.posActionOtpCodeInput.dispatch('input');

    const submitPromise = elements.posActionOtpSubmitBtn.dispatch('click');
    await new Promise((r) => setTimeout(r, 10));

    // Simulate Bootstrap Escape triggering hide.bs.modal during in-flight verification
    let prevented = false;
    const hideEvent = { preventDefault() { prevented = true; } };
    (jqHandlers['hide.bs.modal'] || []).forEach((fn) => fn(hideEvent));
    assert.equal(prevented, true, 'Escape / hide.bs.modal must be prevented while OTP verification is in flight');

    // Finish verification -> executes and programmatically hides modal
    resolveApprove();
    await submitPromise;
    assert.equal(executedToken, 'tok-esc');
    assert.ok(modalEvents.includes('hide'));
});

test('Review P2: mutation committed with lost response clears client pending state and rerenders authoritative cart on terminal status', async () => {
    let openedOtpOptions = null;
    const renderPendingSnapshots = [];

    const { ApprovalManager, clientPendingApprovals, renderedSnapshots } = setupApprovalManagerHarness({
        jsonRequestHandler: async (url, method) => {
            if (url === '/pos/sell/approval-requests' && method === 'POST') {
                return { request_id: 999 };
            }
            if (url === '/pos/sell/cart' && method === 'GET') {
                return { cart_snapshot: { lines: [{ line_id: 10, qty: 2 }] } };
            }
            if (url === '/pos/sell/approval-requests/999' && method === 'GET') {
                // Terminal status because the mutation already committed on the server
                return { state: 'consumed' };
            }
            return {};
        },
        otpModalImpl: {
            open(opts) { openedOtpOptions = opts; },
        },
    });

    // Capture whether clientPendingApprovals[10].QTY_REDUCE exists at each renderCart call
    const origClear = ApprovalManager.clearLinePendingApproval.bind(ApprovalManager);
    let clearedBeforeFinalRender = false;
    ApprovalManager.clearLinePendingApproval = (lineId, actionType) => {
        origClear(lineId, actionType);
        clearedBeforeFinalRender = !clientPendingApprovals[10]?.QTY_REDUCE;
    };

    const btn = createElement('btn-qty-lost', 'BUTTON');
    await ApprovalManager.startScopedOtpRequest(
        btn, '↓ Kurangi', 'QTY_REDUCE', 'pos_cart_line', 10, { qty: 2 },
        async () => { throw new Error('Network connection lost'); },
        { clientPendingMeta: { requestedQty: 2 } }
    );

    assert.ok(clientPendingApprovals[10]?.QTY_REDUCE, 'Pending state should be set before execution');

    await openedOtpOptions.onApproved({ approval_token: 'tok-999' });

    assert.equal(clearedBeforeFinalRender, true, 'Client pending entry must be cleared on terminal status');
    assert.equal(clientPendingApprovals[10]?.QTY_REDUCE, undefined);
    assert.equal(renderedSnapshots.length, 2, 'Cart must rerender after clearing client pending state');
    assert.equal(btn.getAttribute('data-approval-pending'), null);
    assert.equal(btn.getAttribute('data-approval-token'), null);
});
