@if(auth()->check() && auth()->user()->canAny(['pos.returns.payout', 'pos.returns.payout.request']))
<div class="modal fade" id="posReturnCashPayoutModal" tabindex="-1" role="dialog" aria-labelledby="posReturnCashPayoutModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="posReturnCashPayoutModalLabel">
                    <i class="bi bi-cash-coin mr-1"></i> Pembayaran Retur Tunai
                </h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <div class="input-group mb-3">
                    <input type="text" id="pos-return-payout-search" class="form-control" placeholder="Cari referensi retur, nomor struk, atau nama pelanggan...">
                    <div class="input-group-append">
                        <button type="button" id="pos-return-payout-search-btn" class="btn btn-outline-primary">Cari</button>
                    </div>
                </div>
                <div id="pos-return-payout-feedback" class="alert d-none" role="alert"></div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="thead-light">
                            <tr>
                                <th>Referensi Retur</th>
                                <th>Struk / Pelanggan</th>
                                <th class="text-right">Nominal Tunai (Penuh)</th>
                                <th>Status Persetujuan</th>
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="pos-return-payout-tbody">
                            <tr><td colspan="5" class="text-center text-muted py-3">Memuat daftar retur siap bayar...</td></tr>
                        </tbody>
                    </table>
                </div>
                <div id="pos-return-payout-pagination" class="d-flex justify-content-between align-items-center mt-2 small text-muted"></div>
            </div>
            <div class="modal-footer justify-content-between">
                <small class="text-muted">Pembayaran dilakukan penuh secara tunai dari sesi terminal aktif Anda. Keranjang aktif tidak berubah.</small>
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="posReturnCashPayoutResultModal" tabindex="-1" role="dialog" aria-labelledby="posReturnCashPayoutResultTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content border-0 shadow">
            <div class="modal-header" id="pos-return-payout-result-header">
                <h5 class="modal-title font-weight-bold" id="posReturnCashPayoutResultTitle">Pembayaran Retur Berhasil</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body text-center py-4">
                <div class="text-muted mb-1">Uang retur tunai:</div>
                <div id="pos-return-payout-result-amount" class="h1 font-weight-bold text-success mb-3">Rp0</div>
                <p id="pos-return-payout-result-message" class="mb-3">
                    Pembayaran telah dicatat dan kas sesi telah dikurangi.
                </p>
                <div class="bg-light rounded p-3 text-left small">
                    <div class="d-flex justify-content-between py-1 border-bottom">
                        <span class="text-muted">Referensi Retur</span>
                        <strong id="pos-return-payout-result-return-ref">-</strong>
                    </div>
                    <div class="d-flex justify-content-between py-1 border-bottom">
                        <span class="text-muted">Nomor Struk Asal</span>
                        <strong id="pos-return-payout-result-receipt">-</strong>
                    </div>
                    <div class="d-flex justify-content-between py-1">
                        <span class="text-muted">Referensi Pembayaran</span>
                        <strong id="pos-return-payout-result-payout-ref">-</strong>
                    </div>
                </div>
            </div>
            <div class="modal-footer justify-content-center">
                <button type="button" id="pos-return-payout-result-close-btn" class="btn btn-primary px-4" data-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

@push('page_scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modalEl = document.getElementById('posReturnCashPayoutModal');
    const resultModalEl = document.getElementById('posReturnCashPayoutResultModal');
    if (!modalEl) return;

    const tbody = document.getElementById('pos-return-payout-tbody');
    const searchInput = document.getElementById('pos-return-payout-search');
    const searchBtn = document.getElementById('pos-return-payout-search-btn');
    const feedbackEl = document.getElementById('pos-return-payout-feedback');
    const paginationEl = document.getElementById('pos-return-payout-pagination');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    const resultHeaderEl = document.getElementById('pos-return-payout-result-header');
    const resultTitleEl = document.getElementById('posReturnCashPayoutResultTitle');
    const resultAmountEl = document.getElementById('pos-return-payout-result-amount');
    const resultMessageEl = document.getElementById('pos-return-payout-result-message');
    const resultReturnRefEl = document.getElementById('pos-return-payout-result-return-ref');
    const resultReceiptEl = document.getElementById('pos-return-payout-result-receipt');
    const resultPayoutRefEl = document.getElementById('pos-return-payout-result-payout-ref');

    const indexUrl = @json(route('pos.return-payouts.index'));
    const requestUrlTemplate = @json(route('pos.return-payouts.request-approval', ['claim' => '__CLAIM__']));
    const statusUrlTemplate = @json(route('pos.return-payouts.approval-status', ['requestId' => '__REQ__']));
    const confirmUrlTemplate = @json(route('pos.return-payouts.confirm', ['claim' => '__CLAIM__']));

    let currentPage = 1;
    let listModalState = 'hidden'; // 'hidden' | 'showing' | 'shown' | 'hiding'
    let lastPermissions = { can_payout_direct: false, can_payout_request: false, requires_approval: true };

    const escapeHtml = (value) => String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

    const formatRp = (val) => 'Rp' + Number(val || 0).toLocaleString('id-ID');

    const showFeedback = (message, type = 'info') => {
        feedbackEl.className = `alert alert-${type}`;
        feedbackEl.textContent = message;
        feedbackEl.classList.remove('d-none');
    };

    const clearFeedback = () => {
        feedbackEl.classList.add('d-none');
        feedbackEl.textContent = '';
    };

    const openResultModalAfterListCloses = (responseJson, fallbackRef, fallbackReceipt) => {
        if (!resultModalEl) return;

        const payout = responseJson.payout || {};
        const isAlreadyPaidReplay = responseJson.status === 'already_paid' || responseJson.replayed === true;
        const authoritativeAmount = payout.amount_minor !== undefined && payout.amount_minor !== null
            ? Number(payout.amount_minor) / 100
            : Number(payout.amount || 0);

        resultTitleEl.textContent = isAlreadyPaidReplay
            ? 'Pembayaran Sudah Tercatat'
            : 'Pembayaran Retur Berhasil';

        if (resultHeaderEl) {
            resultHeaderEl.className = isAlreadyPaidReplay
                ? 'modal-header bg-warning text-dark'
                : 'modal-header bg-success text-white';
        }

        resultAmountEl.textContent = formatRp(authoritativeAmount);
        resultAmountEl.className = isAlreadyPaidReplay
            ? 'h1 font-weight-bold text-warning mb-3'
            : 'h1 font-weight-bold text-success mb-3';

        resultMessageEl.textContent = isAlreadyPaidReplay
            ? 'Pembayaran retur ini sudah tercatat sebelumnya. Jangan serahkan uang tunai lagi kepada pelanggan.'
            : 'Pembayaran telah dicatat dan kas sesi telah dikurangi.';

        resultReturnRefEl.textContent = payout.return_reference || fallbackRef || '-';
        resultReceiptEl.textContent = payout.receipt_number || fallbackReceipt || '-';
        resultPayoutRefEl.textContent = payout.reference || '-';

        const showResult = () => {
            if (window.jQuery && typeof window.jQuery(resultModalEl).modal === 'function') {
                window.jQuery(resultModalEl).modal('show');
            } else if (window.coreui?.Modal) {
                window.coreui.Modal.getOrCreateInstance(resultModalEl).show();
            } else if (window.bootstrap?.Modal) {
                window.bootstrap.Modal.getOrCreateInstance(resultModalEl).show();
            }
        };

        const effectiveListState = (listModalState === 'hidden' && modalEl.classList.contains('show'))
            ? 'shown'
            : listModalState;

        // Handle all 4 CoreUI/Bootstrap modal lifecycle states cleanly:
        // - hidden:  show result immediately
        // - hiding:  wait for hidden event, then show result
        // - shown:   wait for hidden event, then hide()
        // - showing: wait for shown event, then follow the shown path
        if (effectiveListState === 'hidden') {
            showResult();
            return;
        }

        const onceListEvents = (eventNames, handler) => {
            let fired = false;
            const wrapped = () => {
                if (fired) return;
                fired = true;
                eventNames.forEach((evt) => modalEl.removeEventListener(evt, wrapped));
                if (window.jQuery) {
                    window.jQuery(modalEl).off(eventNames.join(' '), wrapped);
                }
                handler();
            };

            eventNames.forEach((evt) => modalEl.addEventListener(evt, wrapped));
            if (window.jQuery) {
                window.jQuery(modalEl).on(eventNames.join(' '), wrapped);
            }
        };

        const hideListModal = () => {
            if (window.jQuery && typeof window.jQuery(modalEl).modal === 'function') {
                window.jQuery(modalEl).modal('hide');
            } else if (window.coreui?.Modal) {
                window.coreui.Modal.getOrCreateInstance(modalEl).hide();
            } else if (window.bootstrap?.Modal) {
                window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            } else {
                showResult();
            }
        };

        const hideThenShowResult = () => {
            onceListEvents(['hidden.coreui.modal', 'hidden.bs.modal'], showResult);
            hideListModal();
        };

        if (effectiveListState === 'hiding') {
            onceListEvents(['hidden.coreui.modal', 'hidden.bs.modal'], showResult);
        } else if (effectiveListState === 'showing') {
            onceListEvents(['shown.coreui.modal', 'shown.bs.modal'], hideThenShowResult);
        } else {
            hideThenShowResult();
        }
    };

    const renderStatusBadge = (req) => {
        if (!req) return '<span class="badge badge-secondary">Belum Diajukan</span>';
        if (req.status === 'APPROVED' && req.token) return '<span class="badge badge-success">Disetujui (Siap Bayar)</span>';
        if (req.status === 'PENDING') return '<span class="badge badge-warning">Menunggu Supervisor</span>';
        if (req.status === 'REJECTED') return `<span class="badge badge-danger">Ditolak</span>${req.decision_reason ? `<div class="small text-danger">${escapeHtml(req.decision_reason)}</div>` : ''}`;
        if (req.status === 'EXPIRED') return '<span class="badge badge-secondary">Kedaluwarsa</span>';
        return `<span class="badge badge-light">${escapeHtml(req.status)}</span>`;
    };

    const loadClaims = (page = 1) => {
        currentPage = page;
        const search = (searchInput.value || '').trim();
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3">Memuat daftar retur siap bayar...</td></tr>';

        const url = new URL(indexUrl, window.location.origin);
        url.searchParams.set('page', String(page));
        if (search) url.searchParams.set('search', search);

        fetch(url.toString(), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(async (res) => {
            const json = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(json.message || 'Gagal memuat daftar pembayaran retur.');
            return json;
        })
        .then((res) => {
            lastPermissions = res.permissions || lastPermissions;
            const items = res.data || [];
            if (items.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3">Tidak ada retur tunai yang menunggu pembayaran.</td></tr>';
                paginationEl.innerHTML = '';
                return;
            }

            tbody.innerHTML = items.map((item) => {
                const req = item.latest_approval_request;
                const methods = Array.isArray(item.original_payment_methods) && item.original_payment_methods.length
                    ? `<div class="small text-muted">Metode awal: ${escapeHtml(item.original_payment_methods.join(', '))}</div>`
                    : '';

                let actionHtml = '';
                if (lastPermissions.can_payout_direct) {
                    actionHtml = `<button type="button" class="btn btn-sm btn-success js-confirm-payout" data-claim-id="${item.claim_id}" data-amount-minor="${item.amount_minor}" data-ref="${escapeHtml(item.return_reference)}" data-receipt="${escapeHtml(item.receipt_number || '-')}">Konfirmasi Penyerahan Tunai</button>`;
                } else if (req && req.status === 'APPROVED' && req.token) {
                    actionHtml = `<button type="button" class="btn btn-sm btn-success js-confirm-payout" data-claim-id="${item.claim_id}" data-amount-minor="${item.amount_minor}" data-ref="${escapeHtml(item.return_reference)}" data-receipt="${escapeHtml(item.receipt_number || '-')}" data-token="${escapeHtml(req.token)}">Konfirmasi Penyerahan Tunai</button>`;
                } else if (req && req.status === 'PENDING') {
                    actionHtml = `<button type="button" class="btn btn-sm btn-outline-primary js-check-status" data-request-id="${req.id}">Cek Status</button>`;
                } else if (lastPermissions.can_payout_request) {
                    actionHtml = `<button type="button" class="btn btn-sm btn-warning js-request-approval" data-claim-id="${item.claim_id}">Ajukan Persetujuan</button>`;
                }

                return `<tr>
                    <td><strong>${escapeHtml(item.return_reference)}</strong>${methods}</td>
                    <td>${escapeHtml(item.receipt_number || '-')}<div class="small text-muted">${escapeHtml(item.customer_name || 'Guest')}</div></td>
                    <td class="text-right font-weight-bold text-success">${formatRp(item.amount)}</td>
                    <td>${lastPermissions.can_payout_direct ? '<span class="badge badge-info">Otoritas Langsung</span>' : renderStatusBadge(req)}</td>
                    <td class="text-right">${actionHtml}</td>
                </tr>`;
            }).join('');

            paginationEl.innerHTML = `<span>Halaman ${res.current_page} dari ${res.last_page} (Total ${res.total})</span>
                <div>
                    <button type="button" class="btn btn-xs btn-outline-secondary mr-1 js-page-btn" data-page="${res.current_page - 1}" ${res.current_page <= 1 ? 'disabled' : ''}>Sebelumnya</button>
                    <button type="button" class="btn btn-xs btn-outline-secondary js-page-btn" data-page="${res.current_page + 1}" ${res.current_page >= res.last_page ? 'disabled' : ''}>Berikutnya</button>
                </div>`;
        })
        .catch((err) => {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-danger py-3">Gagal memuat data.</td></tr>';
            showFeedback(err.message, 'danger');
        });
    };

    let hasLoadedForCurrentOpen = false;
    const onListModalShow = () => {
        listModalState = 'showing';
        hasLoadedForCurrentOpen = false;
    };
    const deduplicateBackdrops = () => {
        const backdrops = Array.from(document.querySelectorAll('.modal-backdrop'));
        backdrops.slice(1).forEach((el) => el.remove());
    };

    const onListModalShown = () => {
        listModalState = 'shown';
        deduplicateBackdrops();
        if (hasLoadedForCurrentOpen) return;
        hasLoadedForCurrentOpen = true;
        clearFeedback();
        loadClaims(1);
    };
    const onListModalHide = () => {
        listModalState = 'hiding';
    };
    const onListModalHidden = () => {
        listModalState = 'hidden';
        hasLoadedForCurrentOpen = false;
    };

    // CoreUI 3.2.2 dispatches *.coreui.modal as native DOM CustomEvents, which
    // jQuery .on() treats as namespaced events and ignores. Always attach native
    // listeners for CoreUI/Bootstrap events, plus jQuery listeners for Bootstrap compatibility.
    ['show.coreui.modal', 'show.bs.modal'].forEach((evt) => modalEl.addEventListener(evt, onListModalShow));
    ['shown.coreui.modal', 'shown.bs.modal'].forEach((evt) => modalEl.addEventListener(evt, onListModalShown));
    ['hide.coreui.modal', 'hide.bs.modal'].forEach((evt) => modalEl.addEventListener(evt, onListModalHide));
    ['hidden.coreui.modal', 'hidden.bs.modal'].forEach((evt) => modalEl.addEventListener(evt, onListModalHidden));

    if (window.jQuery) {
        window.jQuery(modalEl)
            .on('show.bs.modal', onListModalShow)
            .on('shown.bs.modal', onListModalShown)
            .on('hide.bs.modal', onListModalHide)
            .on('hidden.bs.modal', onListModalHidden);
    } else {
        document.getElementById('pos-btn-pembayaran-retur')?.addEventListener('click', () => {
            if (hasLoadedForCurrentOpen) return;
            hasLoadedForCurrentOpen = true;
            clearFeedback();
            loadClaims(1);
        });
    }

    searchBtn?.addEventListener('click', () => loadClaims(1));
    searchInput?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            loadClaims(1);
        }
    });

    paginationEl?.addEventListener('click', (e) => {
        const btn = e.target.closest('.js-page-btn');
        if (btn && !btn.disabled) {
            loadClaims(Number(btn.dataset.page || 1));
        }
    });

    tbody?.addEventListener('click', async (e) => {
        const reqBtn = e.target.closest('.js-request-approval');
        if (reqBtn) {
            reqBtn.disabled = true;
            try {
                const res = await fetch(requestUrlTemplate.replace('__CLAIM__', reqBtn.dataset.claimId), {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({})
                });
                const json = await res.json().catch(() => ({}));
                if (!res.ok) throw new Error(json.message || 'Gagal mengajukan persetujuan.');
                showFeedback('Permintaan persetujuan berhasil dikirim ke antrian supervisor.', 'info');
                loadClaims(currentPage);

                if (json.request_id && window.PosActionOtpModal && typeof Swal !== 'undefined') {
                    const routeChoice = await Swal.fire({
                        title: 'Pilih Metode Persetujuan',
                        text: 'Permintaan persetujuan pembayaran retur telah dibuat. Anda dapat menunggu Antrian Persetujuan atau langsung verifikasi dengan OTP Supervisor.',
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonText: 'Setujui dengan OTP',
                        cancelButtonText: 'Tunggu Antrian Persetujuan',
                    });
                    if (routeChoice.isConfirmed) {
                        window.PosActionOtpModal.open({
                            requestId: json.request_id,
                            actionType: 'RETURN_REFUND_PAYOUT',
                            onApproved: () => {
                                showFeedback('Persetujuan OTP diterima. Silakan klik Konfirmasi Penyerahan Tunai untuk menyerahkan uang.', 'success');
                                loadClaims(currentPage);
                            },
                        });
                    }
                }
            } catch (err) {
                showFeedback(err.message, 'danger');
                reqBtn.disabled = false;
            }
            return;
        }

        const checkBtn = e.target.closest('.js-check-status');
        if (checkBtn) {
            checkBtn.disabled = true;
            try {
                const res = await fetch(statusUrlTemplate.replace('__REQ__', checkBtn.dataset.requestId), {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                });
                const json = await res.json().catch(() => ({}));
                if (!res.ok) throw new Error(json.message || 'Gagal memeriksa status persetujuan.');
                showFeedback(json.token_ready ? 'Persetujuan diterima. Silakan klik Konfirmasi Penyerahan Tunai.' : `Status persetujuan saat ini: ${json.status}.`, json.token_ready ? 'success' : 'info');
                loadClaims(currentPage);

                if (!json.token_ready && String(json.status || '').toUpperCase() === 'PENDING' && window.PosActionOtpModal && typeof Swal !== 'undefined') {
                    const switchChoice = await Swal.fire({
                        title: 'Permintaan Masih Pending',
                        text: 'Permintaan pembayaran retur masih menunggu persetujuan. Ingin menyetujuinya sekarang dengan OTP Supervisor?',
                        icon: 'info',
                        showCancelButton: true,
                        confirmButtonText: 'Setujui dengan OTP',
                        cancelButtonText: 'Tetap Tunggu Antrian',
                    });
                    if (switchChoice.isConfirmed) {
                        window.PosActionOtpModal.open({
                            requestId: checkBtn.dataset.requestId,
                            actionType: 'RETURN_REFUND_PAYOUT',
                            onApproved: () => {
                                showFeedback('Persetujuan OTP diterima. Silakan klik Konfirmasi Penyerahan Tunai untuk menyerahkan uang.', 'success');
                                loadClaims(currentPage);
                            },
                        });
                    }
                }
            } catch (err) {
                showFeedback(err.message, 'danger');
                checkBtn.disabled = false;
            }
            return;
        }

        const confirmBtn = e.target.closest('.js-confirm-payout');
        if (confirmBtn) {
            const ref = confirmBtn.dataset.ref || '';
            const receipt = confirmBtn.dataset.receipt || '-';
            if (!window.confirm(`Konfirmasi penyerahan uang tunai penuh untuk retur ${ref}?`)) return;
            confirmBtn.disabled = true;
            try {
                const payload = {
                    amount_minor: Number(confirmBtn.dataset.amountMinor),
                    idempotency_key: `pos-payout-${confirmBtn.dataset.claimId}-${Date.now()}`
                };
                if (confirmBtn.dataset.token) payload.approval_token = confirmBtn.dataset.token;

                const res = await fetch(confirmUrlTemplate.replace('__CLAIM__', confirmBtn.dataset.claimId), {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify(payload)
                });
                const json = await res.json().catch(() => ({}));
                if (!res.ok) throw new Error(json.message || 'Gagal memproses pembayaran retur.');

                openResultModalAfterListCloses(json, ref, receipt);
            } catch (err) {
                showFeedback(err.message, 'danger');
                loadClaims(currentPage);
            }
        }
    });
});
</script>
@endpush
@endif
