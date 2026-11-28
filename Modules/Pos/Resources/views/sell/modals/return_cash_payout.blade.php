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

@push('page_scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modalEl = document.getElementById('posReturnCashPayoutModal');
    if (!modalEl) return;

    const tbody = document.getElementById('pos-return-payout-tbody');
    const searchInput = document.getElementById('pos-return-payout-search');
    const searchBtn = document.getElementById('pos-return-payout-search-btn');
    const feedbackEl = document.getElementById('pos-return-payout-feedback');
    const paginationEl = document.getElementById('pos-return-payout-pagination');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    const indexUrl = @json(route('pos.return-payouts.index'));
    const requestUrlTemplate = @json(route('pos.return-payouts.request-approval', ['claim' => '__CLAIM__']));
    const statusUrlTemplate = @json(route('pos.return-payouts.approval-status', ['requestId' => '__REQ__']));
    const confirmUrlTemplate = @json(route('pos.return-payouts.confirm', ['claim' => '__CLAIM__']));

    let currentPage = 1;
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
                    actionHtml = `<button type="button" class="btn btn-sm btn-success js-confirm-payout" data-claim-id="${item.claim_id}" data-amount-minor="${item.amount_minor}" data-ref="${escapeHtml(item.return_reference)}">Konfirmasi Penyerahan Tunai</button>`;
                } else if (req && req.status === 'APPROVED' && req.token) {
                    actionHtml = `<button type="button" class="btn btn-sm btn-success js-confirm-payout" data-claim-id="${item.claim_id}" data-amount-minor="${item.amount_minor}" data-ref="${escapeHtml(item.return_reference)}" data-token="${escapeHtml(req.token)}">Konfirmasi Penyerahan Tunai</button>`;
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

    if (window.jQuery) {
        window.jQuery(modalEl).on('shown.bs.modal', () => {
            clearFeedback();
            loadClaims(1);
        });
    } else {
        document.getElementById('pos-btn-pembayaran-retur')?.addEventListener('click', () => {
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
            } catch (err) {
                showFeedback(err.message, 'danger');
                checkBtn.disabled = false;
            }
            return;
        }

        const confirmBtn = e.target.closest('.js-confirm-payout');
        if (confirmBtn) {
            const ref = confirmBtn.dataset.ref || '';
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
                showFeedback(`Pembayaran retur ${ref} berhasil dicatat (${json.payout?.reference || 'OK'}).`, 'success');
                loadClaims(currentPage);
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
