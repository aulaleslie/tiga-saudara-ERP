<!-- Shared POS Action OTP Approval Modal -->
<div class="modal fade" id="posActionOtpModal" tabindex="-1" role="dialog" aria-labelledby="posActionOtpModalLabel" aria-hidden="true" data-backdrop="static">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="posActionOtpModalLabel">
                    <i class="bi bi-shield-lock mr-1"></i> Setujui dengan OTP Supervisor
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Tutup" id="posActionOtpCloseBtn">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <div class="alert alert-light border py-2 small mb-3 d-none" id="posActionOtpActionContext"></div>

                <div class="alert alert-info py-2 small mb-3" id="posActionOtpContextNote">
                    Persetujuan OTP hanya menyetujui permintaan. Anda tetap perlu klik <strong>Lanjutkan</strong> untuk menjalankan tindakan.
                </div>

                <div class="alert alert-warning py-2 small d-none" id="posActionOtpNoSupervisorAlert">
                    Tidak ada supervisor aktif dengan authenticator OTP yang memiliki izin untuk tindakan ini. Silakan gunakan <strong>Antrian Persetujuan</strong>.
                </div>

                <div class="alert alert-danger py-2 small d-none" id="posActionOtpErrorAlert"></div>

                <div class="form-group">
                    <label for="posActionOtpSupervisorSearch" class="small font-weight-bold">Cari Supervisor</label>
                    <input type="text"
                           id="posActionOtpSupervisorSearch"
                           class="form-control form-control-sm"
                           placeholder="Ketik nama atau email supervisor..."
                           autocomplete="off">
                </div>

                <div class="form-group">
                    <label for="posActionOtpSupervisorSelect" class="small font-weight-bold">Pilih Supervisor</label>
                    <select id="posActionOtpSupervisorSelect" class="form-control form-control-sm">
                        <option value="">-- Memuat daftar supervisor --</option>
                    </select>
                </div>

                <div class="form-group mb-1">
                    <label for="posActionOtpCodeInput" class="small font-weight-bold">Kode OTP (6 digit)</label>
                    <input type="text"
                           id="posActionOtpCodeInput"
                           class="form-control text-center font-weight-bold"
                           style="letter-spacing: 0.35em; font-size: 1.25rem;"
                           inputmode="numeric"
                           pattern="[0-9]{6}"
                           maxlength="6"
                           autocomplete="one-time-code"
                           placeholder="000000">
                    <small class="form-text text-muted">
                        Setiap kode OTP hanya berlaku untuk satu persetujuan. Tunggu kode baru bila baru saja digunakan.
                    </small>
                </div>
            </div>
            <div class="modal-footer d-flex justify-content-between">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="posActionOtpFallbackQueueBtn" data-dismiss="modal">
                    Gunakan Antrian Persetujuan
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="posActionOtpSubmitBtn" disabled>
                    Verifikasi OTP
                </button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    if (window.PosActionOtpModal) {
        return;
    }

    const modalEl = document.getElementById('posActionOtpModal');
    const actionContextEl = document.getElementById('posActionOtpActionContext');
    const contextNoteEl = document.getElementById('posActionOtpContextNote');
    const searchInput = document.getElementById('posActionOtpSupervisorSearch');
    const selectEl = document.getElementById('posActionOtpSupervisorSelect');
    const otpInput = document.getElementById('posActionOtpCodeInput');
    const submitBtn = document.getElementById('posActionOtpSubmitBtn');
    const fallbackBtn = document.getElementById('posActionOtpFallbackQueueBtn');
    const closeBtn = document.getElementById('posActionOtpCloseBtn');
    const noSupAlert = document.getElementById('posActionOtpNoSupervisorAlert');
    const errorAlert = document.getElementById('posActionOtpErrorAlert');

    const DEFAULT_CONTEXT_NOTE_HTML = 'Persetujuan OTP hanya menyetujui permintaan. Anda tetap perlu klik <strong>Lanjutkan</strong> untuk menjalankan tindakan.';
    const FAST_CONTEXT_NOTE_TEXT = 'Verifikasi OTP akan langsung menjalankan tindakan di atas tanpa langkah Lanjutkan tambahan.';
    const DEFAULT_SUBMIT_LABEL = 'Verifikasi OTP';
    const FAST_SUBMIT_LABEL = 'Verifikasi & Jalankan';
    const DEFAULT_FALLBACK_LABEL = 'Gunakan Antrian Persetujuan';
    const FAST_FALLBACK_LABEL = 'Tanpa OTP';

    let state = {
        requestId: null,
        actionType: null,
        mode: 'approval_only',
        submitLabel: DEFAULT_SUBMIT_LABEL,
        onApproved: null,
        onFallbackQueue: null,
        searchTimer: null,
        submitting: false,
        programmaticHide: false,
        generation: 0,
    };

    function hideModalProgrammatically() {
        if (!window.jQuery || !modalEl) return;
        state.programmaticHide = true;
        try {
            window.jQuery(modalEl).modal('hide');
        } finally {
            state.programmaticHide = false;
        }
    }

    function renderActionContext(actionContext) {
        if (!actionContextEl) return;
        actionContextEl.innerHTML = '';
        if (!actionContext) {
            actionContextEl.classList.add('d-none');
            return;
        }

        if (typeof actionContext === 'string') {
            const textEl = document.createElement('div');
            textEl.className = 'font-weight-bold';
            textEl.textContent = actionContext;
            actionContextEl.appendChild(textEl);
            actionContextEl.classList.remove('d-none');
            return;
        }

        if (actionContext.title) {
            const titleEl = document.createElement('div');
            titleEl.className = 'font-weight-bold mb-1';
            titleEl.textContent = String(actionContext.title);
            actionContextEl.appendChild(titleEl);
        }

        const details = Array.isArray(actionContext.details) ? actionContext.details : [];
        details.forEach(function (item) {
            if (!item) return;
            const rowEl = document.createElement('div');
            rowEl.className = 'd-flex justify-content-between';
            const labelEl = document.createElement('span');
            labelEl.className = 'text-muted mr-2';
            labelEl.textContent = String(item.label || '');
            const valueEl = document.createElement('span');
            valueEl.className = 'font-weight-bold text-right';
            valueEl.textContent = String(item.value || '');
            rowEl.appendChild(labelEl);
            rowEl.appendChild(valueEl);
            actionContextEl.appendChild(rowEl);
        });

        actionContextEl.classList.remove('d-none');
    }

    function csrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function clearSensitiveInputs() {
        if (otpInput) {
            otpInput.value = '';
        }
        updateSubmitState();
    }

    function showError(msg) {
        if (!errorAlert) return;
        if (!msg) {
            errorAlert.classList.add('d-none');
            errorAlert.textContent = '';
            return;
        }
        errorAlert.textContent = msg;
        errorAlert.classList.remove('d-none');
    }

    function updateSubmitState() {
        if (!submitBtn || !selectEl || !otpInput) return;
        const supId = String(selectEl.value || '').trim();
        const code = String(otpInput.value || '').replace(/\D/g, '');
        submitBtn.disabled = state.submitting || !supId || code.length !== 6;
        if (fallbackBtn) {
            fallbackBtn.disabled = state.submitting;
        }
        if (closeBtn) {
            closeBtn.disabled = state.submitting;
        }
    }

    async function loadSupervisors(query) {
        if (!state.actionType || !selectEl) return;
        const params = new URLSearchParams();
        params.set('action_type', state.actionType);
        if (query && query.trim() !== '') {
            params.set('q', query.trim());
        }
        params.set('limit', '15');

        try {
            const resp = await fetch('/pos/sell/supervisors/search?' + params.toString(), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            const data = await resp.json();
            const results = Array.isArray(data.results) ? data.results : [];

            selectEl.innerHTML = '';
            if (results.length === 0) {
                const opt = document.createElement('option');
                opt.value = '';
                opt.textContent = '-- Tidak ada supervisor eligible --';
                selectEl.appendChild(opt);
                if (noSupAlert) noSupAlert.classList.remove('d-none');
            } else {
                if (noSupAlert) noSupAlert.classList.add('d-none');
                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = '-- Pilih Supervisor --';
                selectEl.appendChild(placeholder);
                results.forEach(function (sup) {
                    const opt = document.createElement('option');
                    opt.value = String(sup.id);
                    opt.textContent = sup.name + ' (' + sup.email + ')';
                    selectEl.appendChild(opt);
                });
                if (results.length === 1) {
                    selectEl.value = String(results[0].id);
                }
            }
        } catch (err) {
            showError('Gagal memuat daftar supervisor. Anda tetap dapat menggunakan Antrian Persetujuan.');
        } finally {
            updateSubmitState();
        }
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            clearTimeout(state.searchTimer);
            state.searchTimer = setTimeout(function () {
                loadSupervisors(searchInput.value);
            }, 250);
        });
    }

    if (selectEl) {
        selectEl.addEventListener('change', updateSubmitState);
    }

    if (otpInput) {
        otpInput.addEventListener('input', function () {
            otpInput.value = otpInput.value.replace(/\D/g, '').slice(0, 6);
            updateSubmitState();
        });
    }

    if (submitBtn) {
        submitBtn.addEventListener('click', async function () {
            if (state.submitting || !state.requestId) return;
            const supervisorId = parseInt(selectEl.value, 10);
            const otpCode = String(otpInput.value || '').replace(/\D/g, '');
            if (!supervisorId || otpCode.length !== 6) return;

            const activeGeneration = state.generation;
            state.submitting = true;
            showError('');
            updateSubmitState();
            submitBtn.textContent = 'Memverifikasi...';

            try {
                const resp = await fetch('/pos/sell/approval-requests/' + encodeURIComponent(state.requestId) + '/approve-otp', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrfToken(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        supervisor_id: supervisorId,
                        otp_code: otpCode,
                    }),
                });
                const data = await resp.json();

                if (activeGeneration !== state.generation) {
                    return;
                }

                if (!resp.ok) {
                    clearSensitiveInputs();
                    showError(data.message || 'Verifikasi OTP gagal. Silakan coba lagi atau gunakan Antrian Persetujuan.');
                    return;
                }

                clearSensitiveInputs();
                if (state.mode === 'fast_execute') {
                    submitBtn.textContent = 'Menjalankan...';
                    try {
                        if (activeGeneration === state.generation && typeof state.onApproved === 'function') {
                            await state.onApproved(data);
                        }
                    } finally {
                        hideModalProgrammatically();
                    }
                } else {
                    hideModalProgrammatically();
                    if (activeGeneration === state.generation && typeof state.onApproved === 'function') {
                        await state.onApproved(data);
                    }
                }
            } catch (err) {
                if (activeGeneration !== state.generation) {
                    return;
                }
                clearSensitiveInputs();
                showError('Terjadi kesalahan jaringan saat memverifikasi OTP.');
            } finally {
                if (activeGeneration === state.generation) {
                    state.submitting = false;
                    submitBtn.textContent = state.submitLabel || DEFAULT_SUBMIT_LABEL;
                    updateSubmitState();
                }
            }
        });
    }

    if (fallbackBtn) {
        fallbackBtn.addEventListener('click', function () {
            if (state.submitting) return;
            state.generation += 1;
            const reqId = state.requestId;
            state.onApproved = null;
            clearSensitiveInputs();
            if (typeof state.onFallbackQueue === 'function') {
                state.onFallbackQueue(reqId);
            }
        });
    }

    let modalCloseBound = false;

    function ensureModalCloseHandler() {
        if (modalCloseBound || !window.jQuery || !modalEl) {
            return;
        }
        modalCloseBound = true;
        window.jQuery(modalEl).on('hide.bs.modal', function (e) {
            if (state.submitting && !state.programmaticHide) {
                if (e && typeof e.preventDefault === 'function') {
                    e.preventDefault();
                }
                return;
            }
            if (!state.programmaticHide) {
                state.generation += 1;
                state.onApproved = null;
            }
        });
        window.jQuery(modalEl).on('hidden.bs.modal', function () {
            if (!state.programmaticHide) {
                state.generation += 1;
                state.onApproved = null;
            }
            clearSensitiveInputs();
            showError('');
        });
    }

    if (closeBtn) {
        closeBtn.addEventListener('click', function () {
            if (state.submitting) return;
            state.generation += 1;
            state.onApproved = null;
            clearSensitiveInputs();
            showError('');
        });
    }

    document.addEventListener('DOMContentLoaded', ensureModalCloseHandler);
    ensureModalCloseHandler();

    window.addEventListener('pagehide', clearSensitiveInputs);

    window.PosActionOtpModal = {
        open: function (options) {
            const opts = options || {};
            ensureModalCloseHandler();
            const isFastMode = opts.mode === 'fast_execute';

            state.requestId = opts.requestId || null;
            state.actionType = opts.actionType || null;
            state.mode = isFastMode ? 'fast_execute' : 'approval_only';
            state.submitLabel = opts.submitLabel || (isFastMode ? FAST_SUBMIT_LABEL : DEFAULT_SUBMIT_LABEL);
            state.onApproved = opts.onApproved || null;
            state.onFallbackQueue = opts.onFallbackQueue || null;
            state.submitting = false;
            state.generation += 1;

            if (submitBtn) {
                submitBtn.textContent = state.submitLabel;
            }
            if (fallbackBtn) {
                fallbackBtn.textContent = opts.fallbackLabel || (isFastMode ? FAST_FALLBACK_LABEL : DEFAULT_FALLBACK_LABEL);
            }
            if (contextNoteEl) {
                if (typeof opts.contextNote === 'string') {
                    contextNoteEl.textContent = opts.contextNote;
                } else if (isFastMode) {
                    contextNoteEl.textContent = FAST_CONTEXT_NOTE_TEXT;
                } else {
                    contextNoteEl.innerHTML = DEFAULT_CONTEXT_NOTE_HTML;
                }
            }
            renderActionContext(isFastMode ? (opts.actionContext || null) : null);

            clearSensitiveInputs();
            showError('');
            if (searchInput) searchInput.value = '';
            if (noSupAlert) noSupAlert.classList.add('d-none');

            loadSupervisors('');

            if (window.jQuery && modalEl) {
                window.jQuery(modalEl).modal('show');
            }
        },
        clear: clearSensitiveInputs,
    };
})();
</script>
