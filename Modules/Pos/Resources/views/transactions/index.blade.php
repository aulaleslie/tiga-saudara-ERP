@extends('layouts.app')

@section('title', 'Transaksi POS')

@section('breadcrumb')
    <ol class="breadcrumb border-0 m-0">
        <li class="breadcrumb-item"><a href="{{ route('home') }}">Beranda</a></li>
        <li class="breadcrumb-item active">Transaksi POS</li>
    </ol>
@endsection

@section('content')
    <style>
        .pos-txn-root .pos-chip-scroll {
            max-height: 112px;
            overflow-y: auto;
            display: flex;
            flex-wrap: wrap;
            gap: 0.35rem;
            padding: 0.375rem;
            background-color: #f8f9fa;
            border: 1px solid #dee2e6;
            border-radius: 0.25rem;
        }
        .pos-txn-root .pos-chip {
            display: inline-flex;
            align-items: center;
            max-width: 100%;
            white-space: normal;
            text-align: left;
            line-height: 1.25;
            padding: 0.25rem 0.5rem;
        }
        .pos-txn-root .pos-chip-remove {
            border: 0;
            background: transparent;
            color: inherit;
            font-weight: 700;
            line-height: 1;
            padding: 0 0 0 0.35rem;
            cursor: pointer;
            opacity: 0.85;
        }
        .pos-txn-root .pos-chip-remove:hover {
            opacity: 1;
        }
        .pos-txn-root .pos-checkbox-dropdown {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            z-index: 1065;
            max-height: 240px;
            overflow-y: auto;
            background: #fff;
            border: 1px solid #ced4da;
            border-radius: 0.25rem;
            box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.14);
            margin-top: 0.25rem;
        }
        .pos-txn-root .pos-checkbox-option {
            display: flex;
            align-items: flex-start;
            width: 100%;
            padding: 0.45rem 0.75rem;
            margin: 0;
            cursor: pointer;
            white-space: normal;
            font-size: 0.85rem;
            line-height: 1.35;
            color: #212529;
            user-select: none;
        }
        .pos-txn-root .pos-checkbox-option:hover {
            background-color: #f8f9fa;
        }
        .pos-txn-root .pos-checkbox-input {
            position: static !important;
            margin: 0.2rem 0.55rem 0 0 !important;
            flex-shrink: 0;
            cursor: pointer;
        }
        .pos-txn-root .pos-applied-summary {
            background-color: #f8f9fa;
            border: 1px solid #dee2e6;
            border-radius: 0.25rem;
            padding: 0.5rem 0.75rem;
            font-size: 0.82rem;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.4rem;
        }
        .pos-txn-root .pos-summary-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            padding: 0.2rem 0.55rem;
            border-radius: 999px;
            border: 1px solid #ced4da;
            background: #fff;
            color: #212529;
            font-size: 0.8rem;
            line-height: 1.25;
            max-width: 100%;
            text-align: left;
            white-space: normal;
        }
        .pos-txn-root .pos-summary-pill-btn {
            cursor: pointer;
        }
        .pos-txn-root .pos-summary-pill-btn:hover {
            background-color: #e9ecef;
            border-color: #adb5bd;
        }
        .pos-txn-root .pos-drawer-backdrop {
            position: fixed;
            inset: 0;
            z-index: 1045;
            background: rgba(0, 0, 0, 0.38);
        }
        .pos-txn-root .pos-drawer {
            position: fixed;
            top: 0;
            right: 0;
            z-index: 1050;
            height: 100vh;
            height: 100dvh;
            max-height: 100vh;
            width: min(440px, 100vw);
            background: #fff;
            box-shadow: -6px 0 20px rgba(0, 0, 0, 0.16);
            display: flex;
            flex-direction: column;
        }
        .pos-txn-root .pos-drawer-header {
            flex-shrink: 0;
            padding: 0.85rem 1rem;
            border-bottom: 1px solid #dee2e6;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .pos-txn-root .pos-drawer-body {
            flex: 1 1 auto;
            min-height: 0;
            overflow-y: auto;
            padding: 1rem;
        }
        .pos-txn-root .pos-drawer-footer {
            flex-shrink: 0;
            padding: 0.75rem 1rem;
            border-top: 1px solid #dee2e6;
            background: #f8f9fa;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
        }
        .pos-txn-root .pos-drawer-section-highlight {
            outline: 2px solid #0d6efd;
            outline-offset: 4px;
            border-radius: 0.25rem;
        }
        .pos-txn-root .pos-guidance {
            font-size: 0.78rem;
            color: #475569;
        }
        /* High-contrast accessible button hierarchy scoped to /pos/transactions */
        .pos-txn-root .pos-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.35rem;
            font-weight: 500;
            border-width: 1px;
            border-style: solid;
            line-height: 1.35;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;
            text-decoration: none;
        }
        .pos-txn-root .pos-btn:focus-visible,
        .pos-txn-root button:focus-visible,
        .pos-txn-root a.pos-btn:focus-visible,
        .pos-txn-root select:focus-visible,
        .pos-txn-root input:focus-visible {
            outline: 2px solid #1d4ed8;
            outline-offset: 2px;
            box-shadow: 0 0 0 0.2rem rgba(29, 78, 216, 0.28);
        }
        .pos-txn-root .pos-btn-primary {
            background-color: #1d4ed8;
            border-color: #1e40af;
            color: #ffffff;
            font-weight: 600;
        }
        .pos-txn-root .pos-btn-primary:hover:not(:disabled) {
            background-color: #1e40af;
            border-color: #1e3a8a;
            color: #ffffff;
        }
        .pos-txn-root .pos-btn-primary:active:not(:disabled) {
            background-color: #1e3a8a;
            border-color: #172554;
            color: #ffffff;
        }
        .pos-txn-root .pos-btn-secondary {
            background-color: #f8fafc;
            border-color: #475569;
            color: #0f172a;
            font-weight: 500;
        }
        .pos-txn-root .pos-btn-secondary:hover:not(:disabled) {
            background-color: #e2e8f0;
            border-color: #1e293b;
            color: #0f172a;
        }
        .pos-txn-root .pos-btn-secondary:active:not(:disabled) {
            background-color: #cbd5e1;
            border-color: #0f172a;
            color: #0f172a;
        }
        .pos-txn-root .pos-btn-accent {
            background-color: #eff6ff;
            border-color: #2563eb;
            color: #1e40af;
            font-weight: 600;
        }
        .pos-txn-root .pos-btn-accent:hover:not(:disabled) {
            background-color: #dbeafe;
            border-color: #1d4ed8;
            color: #1e3a8a;
        }
        .pos-txn-root .pos-btn-accent:active:not(:disabled) {
            background-color: #bfdbfe;
            border-color: #1e3a8a;
            color: #172554;
        }
        .pos-txn-root .pos-btn-warning {
            background-color: #fffbeb;
            border-color: #b45309;
            color: #78350f;
            font-weight: 600;
        }
        .pos-txn-root .pos-btn-warning:hover:not(:disabled) {
            background-color: #fef3c7;
            border-color: #92400e;
            color: #451a03;
        }
        .pos-txn-root .pos-btn-warning:active:not(:disabled) {
            background-color: #fde68a;
            border-color: #78350f;
            color: #451a03;
        }
        .pos-txn-root .pos-btn-success {
            background-color: #15803d;
            border-color: #166534;
            color: #ffffff;
            font-weight: 600;
        }
        .pos-txn-root .pos-btn-success:hover:not(:disabled) {
            background-color: #166534;
            border-color: #14532d;
            color: #ffffff;
        }
        .pos-txn-root .pos-btn-danger {
            background-color: #fef2f2;
            border-color: #dc2626;
            color: #b91c1c;
            font-weight: 600;
        }
        .pos-txn-root .pos-btn-danger:hover:not(:disabled) {
            background-color: #dc2626;
            border-color: #b91c1c;
            color: #ffffff;
        }
        .pos-txn-root .pos-btn-danger:active:not(:disabled) {
            background-color: #991b1b;
            border-color: #7f1d1d;
            color: #ffffff;
        }
        .pos-txn-root .pos-btn:disabled:not(.pos-page-btn-current),
        .pos-txn-root .pos-btn[disabled]:not(.pos-page-btn-current) {
            background-color: #f1f5f9 !important;
            border-color: #cbd5e1 !important;
            border-style: dashed !important;
            color: #64748b !important;
            opacity: 0.65;
            cursor: not-allowed;
            box-shadow: none !important;
        }
        .pos-txn-root .pos-drawer-close-btn {
            background-color: #f8fafc;
            border: 1px solid #64748b;
            color: #0f172a;
            border-radius: 0.25rem;
            width: 2rem;
            height: 2rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            line-height: 1;
            cursor: pointer;
        }
        .pos-txn-root .pos-drawer-close-btn:hover {
            background-color: #e2e8f0;
            border-color: #1e293b;
        }
        .pos-txn-root .pos-pagination-bar {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 0.75rem;
        }
        .pos-txn-root .pos-page-btn {
            min-width: 2.1rem;
            padding: 0.25rem 0.55rem;
            font-size: 0.85rem;
        }
        .pos-txn-root .pos-btn.pos-page-btn-current,
        .pos-txn-root .pos-btn.pos-page-btn-current:disabled {
            background-color: #1d4ed8 !important;
            border-color: #1e3a8a !important;
            border-style: solid !important;
            color: #ffffff !important;
            font-weight: 700;
            text-decoration: underline;
            text-underline-offset: 2px;
            box-shadow: inset 0 -2px 0 rgba(255, 255, 255, 0.55);
            opacity: 1 !important;
            cursor: default;
        }
        .pos-txn-root .pos-page-ellipsis {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 1.65rem;
            color: #475569;
            font-weight: 700;
            user-select: none;
        }
        .pos-txn-root .pos-row-actions {
            display: inline-flex;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: 0.3rem;
        }
    </style>

    <div class="container-fluid pos-txn-root">
        @include('utils.alerts')

        <div class="card shadow-sm border-0">
            <div class="card-header bg-white">
                <div class="row g-2 align-items-end">
                    <div class="col-12 col-md-4 col-lg-4 mb-2 mb-md-0">
                        <label for="pos-transaction-search" class="small text-muted mb-1">Kata Kunci</label>
                        <input
                            id="pos-transaction-search"
                            type="text"
                            class="form-control"
                            placeholder="Kode transaksi, no. struk, pelanggan, catatan, produk, paket..."
                            autocomplete="off"
                        >
                    </div>
                    <div class="col-12 col-md-4 col-lg-3 mb-2 mb-md-0">
                        <label for="pos-transaction-identity" class="small text-muted mb-1">Barcode / Nomor Seri</label>
                        <input
                            id="pos-transaction-identity"
                            type="text"
                            class="form-control"
                            placeholder="Barcode atau nomor seri persis"
                            autocomplete="off"
                        >
                    </div>
                    <div class="col-12 col-md-4 col-lg-5 d-flex flex-wrap align-items-center" style="gap: 0.45rem;">
                        <button id="pos-transaction-filter" type="button" class="btn pos-btn pos-btn-primary">Cari</button>
                        <button id="pos-transaction-open-drawer" type="button" class="btn pos-btn pos-btn-secondary">
                            Filter <span id="pos-transaction-filter-count" class="badge badge-primary ml-1 d-none">0</span>
                        </button>
                        <button id="pos-transaction-reset" type="button" class="btn pos-btn pos-btn-secondary">Reset</button>
                        @can('pos.sell')
                            <a href="{{ route('pos.sell') }}" class="btn pos-btn pos-btn-secondary ml-auto">Buka POS Kasir</a>
                        @endcan
                    </div>
                </div>
                <div class="pos-guidance mt-2">
                    <strong>Kata Kunci</strong> mencocokkan semua kata pada kode transaksi, nomor struk, pelanggan, catatan, produk, dan paket.
                    <strong>Barcode / Nomor Seri</strong> mencocokkan nilai persis.
                    Pencarian atau filter status, pelanggan, produk, dan kategori otomatis mencakup <strong>Semua tanggal</strong> kecuali <strong>Batasi tanggal</strong> diaktifkan.
                </div>
            </div>

            <div class="card-body">
                <div id="pos-transaction-applied-summary" class="pos-applied-summary mb-2" aria-live="polite"></div>
                <div id="pos-transaction-status-note" class="small text-muted mb-2"></div>

                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="thead-light">
                        <tr>
                            <th>Kode</th>
                            <th>Status</th>
                            <th>Pemilik</th>
                            <th>Pelanggan</th>
                            <th>Catatan</th>
                            <th class="text-right">Grand Total</th>
                            <th>Dibuat</th>
                            <th class="text-right">Aksi</th>
                        </tr>
                        </thead>
                        <tbody id="pos-transaction-table-body">
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">Memuat data...</td>
                        </tr>
                        </tbody>
                    </table>
                </div>

                <div id="pos-transaction-pagination-bar" class="pos-pagination-bar mt-3 pt-2 border-top">
                    <div class="d-flex flex-wrap align-items-center" style="gap: 0.75rem;">
                        <small id="pos-transaction-pagination-label" class="text-dark"></small>
                        <div class="d-inline-flex align-items-center" style="gap: 0.35rem;">
                            <label for="pos-transaction-per-page" class="small text-muted mb-0">Baris:</label>
                            <select
                                id="pos-transaction-per-page"
                                class="form-control form-control-sm"
                                style="width: auto; min-width: 4.5rem;"
                                aria-label="Jumlah baris per halaman"
                            >
                                <option value="10">10</option>
                                <option value="20" selected>20</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </select>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap align-items-center" style="gap: 0.5rem;">
                        <nav aria-label="Navigasi halaman transaksi" class="d-flex flex-wrap align-items-center" style="gap: 0.25rem;">
                            <button id="pos-transaction-prev" type="button" class="btn btn-sm pos-btn pos-btn-secondary" disabled>Sebelumnya</button>
                            <div id="pos-transaction-page-numbers" class="d-inline-flex flex-wrap align-items-center" style="gap: 0.25rem;"></div>
                            <button id="pos-transaction-next" type="button" class="btn btn-sm pos-btn pos-btn-secondary" disabled>Berikutnya</button>
                        </nav>
                        <div class="d-inline-flex align-items-center" style="gap: 0.25rem;">
                            <label for="pos-transaction-page-jump-input" class="small text-muted mb-0">Halaman:</label>
                            <input
                                id="pos-transaction-page-jump-input"
                                type="number"
                                min="1"
                                step="1"
                                class="form-control form-control-sm"
                                style="width: 4.5rem;"
                                placeholder="No."
                                aria-label="Lompat ke halaman"
                            >
                            <button id="pos-transaction-page-jump-btn" type="button" class="btn btn-sm pos-btn pos-btn-secondary">Lompat</button>
                        </div>
                    </div>
                </div>
                <div id="pos-transaction-page-jump-error" class="small text-danger mt-1 d-none" role="alert"></div>
            </div>
        </div>

        {{-- Right-side Filter Drawer --}}
        <div id="pos-transaction-drawer-backdrop" class="pos-drawer-backdrop d-none" aria-hidden="true"></div>
        <aside
            id="pos-transaction-filter-drawer"
            class="pos-drawer d-none"
            role="dialog"
            aria-modal="true"
            aria-labelledby="pos-drawer-title"
        >
            <div class="pos-drawer-header">
                <h5 id="pos-drawer-title" class="mb-0">Filter Transaksi POS</h5>
                <button id="pos-drawer-close" type="button" class="pos-drawer-close-btn" aria-label="Tutup">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>

            <div class="pos-drawer-body">
                <div id="pos-drawer-error" class="alert alert-danger py-2 px-3 small d-none" role="alert"></div>

                {{-- Explicit Date Range Section --}}
                <div class="mb-3 pb-3 border-bottom" data-drawer-section="date">
                    <div class="custom-control custom-checkbox mb-2">
                        <input type="checkbox" class="custom-control-input" id="pos-transaction-date-enabled">
                        <label class="custom-control-label font-weight-bold small" for="pos-transaction-date-enabled">
                            Batasi tanggal (tanggal dibuat)
                        </label>
                    </div>
                    <div class="small text-muted mb-2">
                        Jika tidak dicentang, tampilan awal menampilkan <strong>Hari ini</strong> dan pencarian atau filter status/pelanggan/produk/kategori otomatis mencari <strong>Semua tanggal</strong>.
                    </div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label for="pos-transaction-date-from" class="small text-muted mb-1">Dari Tanggal</label>
                            <input id="pos-transaction-date-from" type="date" class="form-control" value="{{ $defaultDateFrom }}">
                        </div>
                        <div class="col-6">
                            <label for="pos-transaction-date-to" class="small text-muted mb-1">Sampai Tanggal</label>
                            <input id="pos-transaction-date-to" type="date" class="form-control" value="{{ $defaultDateTo }}">
                        </div>
                    </div>
                </div>

                {{-- Status Multi-select Section --}}
                <div class="mb-3 pb-3 border-bottom" data-drawer-section="status">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="small font-weight-bold mb-0">
                            Status
                            <span id="pos-status-count-badge" class="badge badge-secondary ml-1 d-none">0 dipilih</span>
                        </label>
                        <button id="pos-status-clear" type="button" class="btn btn-link btn-sm text-danger p-0 small d-none">Hapus semua</button>
                    </div>
                    <div class="d-flex flex-wrap" style="gap: 0.75rem;">
                        <label class="mb-0 small d-inline-flex align-items-center" style="cursor: pointer; gap: 0.35rem;">
                            <input type="checkbox" class="js-status-checkbox" value="DRAFT"> Draf
                        </label>
                        <label class="mb-0 small d-inline-flex align-items-center" style="cursor: pointer; gap: 0.35rem;">
                            <input type="checkbox" class="js-status-checkbox" value="LOADED"> Dimuat
                        </label>
                        <label class="mb-0 small d-inline-flex align-items-center" style="cursor: pointer; gap: 0.35rem;">
                            <input type="checkbox" class="js-status-checkbox" value="COMPLETED"> Selesai
                        </label>
                        <label class="mb-0 small d-inline-flex align-items-center" style="cursor: pointer; gap: 0.35rem;">
                            <input type="checkbox" class="js-status-checkbox" value="CANCELLED"> Dibatalkan
                        </label>
                    </div>
                    <div class="small text-muted mt-1">Kosongkan semua untuk menampilkan seluruh status.</div>
                </div>

                {{-- Customer Multi-select Section --}}
                <div class="mb-3 pb-3 border-bottom" data-drawer-section="customer" data-selector-type="customer">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label for="pos-selector-input-customer" class="small font-weight-bold mb-0">
                            Pelanggan
                            <span id="pos-selector-count-customer" class="badge badge-primary ml-1 d-none">0 dipilih</span>
                        </label>
                        <button id="pos-selector-clear-customer" type="button" class="btn btn-link btn-sm text-danger p-0 small d-none">Hapus semua</button>
                    </div>
                    <div id="pos-selector-chips-customer" class="pos-chip-scroll mb-2 d-none"></div>
                    <div class="position-relative">
                        <input
                            id="pos-selector-input-customer"
                            type="text"
                            class="form-control form-control-sm"
                            placeholder="Cari pelanggan (min. 2 karakter)..."
                            autocomplete="off"
                        >
                        <div id="pos-selector-dropdown-customer" class="pos-checkbox-dropdown d-none" role="listbox" aria-multiselectable="true"></div>
                    </div>
                </div>

                {{-- Product Multi-select Section --}}
                <div class="mb-3 pb-3 border-bottom" data-drawer-section="product" data-selector-type="product">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label for="pos-selector-input-product" class="small font-weight-bold mb-0">
                            Produk
                            <span id="pos-selector-count-product" class="badge badge-info ml-1 d-none">0 dipilih</span>
                        </label>
                        <button id="pos-selector-clear-product" type="button" class="btn btn-link btn-sm text-danger p-0 small d-none">Hapus semua</button>
                    </div>
                    <div id="pos-selector-chips-product" class="pos-chip-scroll mb-2 d-none"></div>
                    <div class="position-relative">
                        <input
                            id="pos-selector-input-product"
                            type="text"
                            class="form-control form-control-sm"
                            placeholder="Cari produk atau komponen paket (min. 2 karakter)..."
                            autocomplete="off"
                        >
                        <div id="pos-selector-dropdown-product" class="pos-checkbox-dropdown d-none" role="listbox" aria-multiselectable="true"></div>
                    </div>
                </div>

                {{-- Category Multi-select Section --}}
                <div class="mb-2" data-drawer-section="category" data-selector-type="category">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label for="pos-selector-input-category" class="small font-weight-bold mb-0">
                            Kategori Produk <span class="text-muted font-weight-normal">(termasuk subkategori)</span>
                            <span id="pos-selector-count-category" class="badge badge-success ml-1 d-none">0 dipilih</span>
                        </label>
                        <button id="pos-selector-clear-category" type="button" class="btn btn-link btn-sm text-danger p-0 small d-none">Hapus semua</button>
                    </div>
                    <div id="pos-selector-chips-category" class="pos-chip-scroll mb-2 d-none"></div>
                    <div class="position-relative">
                        <input
                            id="pos-selector-input-category"
                            type="text"
                            class="form-control form-control-sm"
                            placeholder="Cari kategori (min. 2 karakter)..."
                            autocomplete="off"
                        >
                        <div id="pos-selector-dropdown-category" class="pos-checkbox-dropdown d-none" role="listbox" aria-multiselectable="true"></div>
                    </div>
                </div>
            </div>

            <div class="pos-drawer-footer">
                <button id="pos-drawer-reset" type="button" class="btn btn-sm pos-btn pos-btn-danger">Reset</button>
                <div class="d-flex" style="gap: 0.45rem;">
                    <button id="pos-drawer-cancel" type="button" class="btn btn-sm pos-btn pos-btn-secondary">Batal</button>
                    <button id="pos-drawer-apply" type="button" class="btn btn-sm pos-btn pos-btn-primary">Terapkan</button>
                </div>
            </div>
        </aside>
    </div>

    @include('pos::sell.modals.action_otp_approval')
@endsection

@push('page_scripts')
    <script>
        (function () {
            const tableBody = document.getElementById('pos-transaction-table-body');
            const statusNote = document.getElementById('pos-transaction-status-note');
            const appliedSummaryEl = document.getElementById('pos-transaction-applied-summary');
            const filterButton = document.getElementById('pos-transaction-filter');
            const openDrawerButton = document.getElementById('pos-transaction-open-drawer');
            const filterCountBadge = document.getElementById('pos-transaction-filter-count');
            const resetTopButton = document.getElementById('pos-transaction-reset');
            const searchInput = document.getElementById('pos-transaction-search');
            const identityInput = document.getElementById('pos-transaction-identity');
            const dateEnabledCheckbox = document.getElementById('pos-transaction-date-enabled');
            const dateFromInput = document.getElementById('pos-transaction-date-from');
            const dateToInput = document.getElementById('pos-transaction-date-to');
            const prevButton = document.getElementById('pos-transaction-prev');
            const nextButton = document.getElementById('pos-transaction-next');
            const paginationLabel = document.getElementById('pos-transaction-pagination-label');
            const perPageSelect = document.getElementById('pos-transaction-per-page');
            const pageNumbersEl = document.getElementById('pos-transaction-page-numbers');
            const pageJumpInput = document.getElementById('pos-transaction-page-jump-input');
            const pageJumpButton = document.getElementById('pos-transaction-page-jump-btn');
            const pageJumpErrorEl = document.getElementById('pos-transaction-page-jump-error');

            const drawerEl = document.getElementById('pos-transaction-filter-drawer');
            const drawerBackdrop = document.getElementById('pos-transaction-drawer-backdrop');
            const drawerCloseBtn = document.getElementById('pos-drawer-close');
            const drawerCancelBtn = document.getElementById('pos-drawer-cancel');
            const drawerApplyBtn = document.getElementById('pos-drawer-apply');
            const drawerResetBtn = document.getElementById('pos-drawer-reset');
            const drawerErrorEl = document.getElementById('pos-drawer-error');

            const statusCheckboxes = Array.from(document.querySelectorAll('.js-status-checkbox'));
            const statusCountBadge = document.getElementById('pos-status-count-badge');
            const statusClearBtn = document.getElementById('pos-status-clear');

            const dataEndpoint = @json(route('pos.transactions.data'));
            const filterOptionsEndpoint = @json(route('pos.transactions.filter-options'));
            const indexRouteUrl = @json(route('pos.transactions.index'));
            const transactionsBaseUrl = @json(url('/pos/transactions'));
            const approvalRequestsBaseUrl = @json(url('/pos/sell/approval-requests'));
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const canLoad = @json(auth()->user()->can('pos.sell') && auth()->user()->can('pos.transactions.load'));
            const canResetToDraft = @json(auth()->user()->can('pos.transactions.view') && auth()->user()->can('pos.transactions.load'));
            const canRequestCancel = @json(auth()->user()->can('pos.sell'));
            const canReprint = @json(auth()->user()->can('pos.receipts.reprint'));
            const initialBootstrap = @json($listBootstrap ?? null);
            const defaultStatusMessage = 'Draft dapat dimuat untuk kolaborasi bila Anda memiliki izin muat. Pembatalan draft memerlukan otorisasi void atau persetujuan supervisor.';
            const todayDate = (initialBootstrap && initialBootstrap.today) ? initialBootstrap.today : (dateFromInput.value || '');

            const MAX_VISIBLE_CHIPS = 5;
            const SELECTOR_TYPES = ['customer', 'product', 'category'];
            const CHIP_BADGE_CLASS = {
                customer: 'badge-primary',
                product: 'badge-info',
                category: 'badge-success',
            };
            const SELECTOR_ID_KEY = {
                customer: 'customer_ids',
                product: 'product_ids',
                category: 'category_ids',
            };

            const cloneCriteria = (c) => ({
                q: String(c.q || ''),
                identity: String(c.identity || ''),
                status: Array.isArray(c.status) ? [...c.status] : [],
                owner_user_id: c.owner_user_id ? Number(c.owner_user_id) : null,
                customer_ids: Array.isArray(c.customer_ids) ? c.customer_ids.map(Number) : [],
                product_ids: Array.isArray(c.product_ids) ? c.product_ids.map(Number) : [],
                category_ids: Array.isArray(c.category_ids) ? c.category_ids.map(Number) : [],
                date_range_enabled: Boolean(c.date_range_enabled),
                date_mode: c.date_mode || 'today',
                date_from: c.date_from || null,
                date_to: c.date_to || null,
            });

            const cloneLabels = (map) => ({
                customer: { ...(map.customer || {}) },
                product: { ...(map.product || {}) },
                category: { ...(map.category || {}) },
            });

            const hasHistoryCriteria = (c) => (
                String(c.q || '').trim() !== ''
                || String(c.identity || '').trim() !== ''
                || (Array.isArray(c.status) && c.status.length > 0)
                || (Array.isArray(c.customer_ids) && c.customer_ids.length > 0)
                || (Array.isArray(c.product_ids) && c.product_ids.length > 0)
                || (Array.isArray(c.category_ids) && c.category_ids.length > 0)
            );

            const resolveDateModeForCriteria = (c) => {
                if (c.date_range_enabled) {
                    return 'range';
                }
                return hasHistoryCriteria(c) ? 'all' : 'today';
            };

            const createDefaultCriteria = () => ({
                q: '',
                identity: '',
                status: [],
                owner_user_id: null,
                customer_ids: [],
                product_ids: [],
                category_ids: [],
                date_range_enabled: false,
                date_mode: 'today',
                date_from: null,
                date_to: null,
            });

            const labelStore = {
                customer: {},
                product: {},
                category: {},
            };

            const hydrateLabelStoreFromBootstrap = (selectedLabels) => {
                if (!selectedLabels || typeof selectedLabels !== 'object') return;
                SELECTOR_TYPES.forEach((type) => {
                    const list = Array.isArray(selectedLabels[type]) ? selectedLabels[type] : [];
                    list.forEach((item) => {
                        if (item && item.id) {
                            labelStore[type][Number(item.id)] = {
                                label: String(item.label || `#${item.id}`),
                                missing: Boolean(item.missing),
                            };
                        }
                    });
                });
            };

            hydrateLabelStoreFromBootstrap(initialBootstrap && initialBootstrap.selected_labels);

            const DEFAULT_PER_PAGE = 20;
            const ALLOWED_PER_PAGE = [10, 20, 50, 100];

            const normalizePerPage = (val) => {
                const n = Number(val);
                return ALLOWED_PER_PAGE.includes(n) ? n : DEFAULT_PER_PAGE;
            };

            let committedRequest = initialBootstrap && initialBootstrap.criteria
                ? cloneCriteria(initialBootstrap.criteria)
                : createDefaultCriteria();
            let page = initialBootstrap && initialBootstrap.page ? Number(initialBootstrap.page) : 1;
            let perPage = initialBootstrap && initialBootstrap.per_page
                ? normalizePerPage(initialBootstrap.per_page)
                : DEFAULT_PER_PAGE;
            let pagination = null;
            let lastSuccessfulSnapshot = null;
            let drawerDraft = cloneCriteria(committedRequest);
            let drawerOpen = false;
            let latestLoadToken = 0;
            let pendingHistoryMode = 'none';

            const selectorState = {
                customer: { options: [], hasMore: false, open: false, expanded: false, timer: null, token: 0 },
                product: { options: [], hasMore: false, open: false, expanded: false, timer: null, token: 0 },
                category: { options: [], hasMore: false, open: false, expanded: false, timer: null, token: 0 },
            };

            const formatCurrency = (value) => {
                const amount = Number(value || 0);
                const hasFraction = Math.abs(amount % 1) > 0.0001;
                return new Intl.NumberFormat('id-ID', {
                    style: 'currency',
                    currency: 'IDR',
                    minimumFractionDigits: hasFraction ? 2 : 0,
                    maximumFractionDigits: 2,
                }).format(Number.isFinite(amount) ? amount : 0);
            };

            const formatDateTime = (isoString) => {
                if (!isoString) return '-';
                const parsed = new Date(isoString);
                if (Number.isNaN(parsed.getTime())) return '-';
                return parsed.toLocaleString('id-ID');
            };

            const escapeHtml = (value) => String(value ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');

            const jsonRequest = async (url, method = 'GET', payload = null) => {
                const options = {
                    method,
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                };

                if (method !== 'GET') {
                    options.headers['X-CSRF-TOKEN'] = csrfToken;
                    options.headers['Content-Type'] = 'application/json';
                }

                if (payload !== null) {
                    options.body = JSON.stringify(payload);
                }

                const response = await fetch(url, options);
                let body = null;
                try {
                    body = await response.json();
                } catch (error) {
                    body = null;
                }

                if (!response.ok) {
                    const errorMessage = body && body.message ? body.message : 'Permintaan gagal diproses.';
                    const err = new Error(errorMessage);
                    err.code = body && body.code ? body.code : null;
                    err.details = body && body.details ? body.details : null;
                    err.warning = body && body.warning ? body.warning : null;
                    err.status = response.status;
                    throw err;
                }

                return body;
            };

            const statusBadgeClass = (status) => {
                if (status === 'COMPLETED') return 'badge-success';
                if (status === 'CANCELLED') return 'badge-secondary';
                if (status === 'LOADED') return 'badge-info';
                return 'badge-primary';
            };

            const getStatusLabel = (status) => {
                const labels = {
                    'DRAFT': 'Draf',
                    'COMPLETED': 'Selesai',
                    'CANCELLED': 'Dibatalkan',
                    'LOADED': 'Dimuat',
                };
                return labels[status] || status;
            };

            const getLabelForId = (type, id) => {
                const entry = labelStore[type] && labelStore[type][Number(id)];
                if (entry && entry.label) {
                    return entry.label;
                }
                const prefix = type === 'customer' ? 'Pelanggan' : (type === 'product' ? 'Produk' : 'Kategori');
                return `${prefix} #${id}`;
            };

            const getPeriodLabel = (criteria) => {
                if (!criteria) return 'Hari ini';
                if (criteria.date_mode === 'all') return 'Semua tanggal';
                if (criteria.date_mode === 'range') {
                    const from = criteria.date_from || '';
                    const to = criteria.date_to || '';
                    if (from && to && from === to) return `${from}`;
                    if (from && to) return `${from} s/d ${to}`;
                    if (from) return `Mulai ${from}`;
                    if (to) return `Sampai ${to}`;
                    return 'Rentang tanggal';
                }
                return 'Hari ini';
            };

            const buildCanonicalRelativeUrl = (criteria, targetPage, targetPerPage = perPage) => {
                const url = new URL(indexRouteUrl, window.location.origin);
                const params = url.searchParams;
                const resolvedPerPage = normalizePerPage(targetPerPage);

                const q = String(criteria.q || '').trim();
                if (q !== '') params.set('q', q);

                const identity = String(criteria.identity || '').trim();
                if (identity !== '') params.set('identity', identity);

                (criteria.status || []).forEach((s) => params.append('status[]', s));
                if (criteria.owner_user_id) params.set('owner_user_id', String(criteria.owner_user_id));
                (criteria.customer_ids || []).forEach((id) => params.append('customer_ids[]', String(id)));
                (criteria.product_ids || []).forEach((id) => params.append('product_ids[]', String(id)));
                (criteria.category_ids || []).forEach((id) => params.append('category_ids[]', String(id)));

                const isBareToday = criteria.date_mode === 'today'
                    && !criteria.date_range_enabled
                    && q === ''
                    && identity === ''
                    && (criteria.status || []).length === 0
                    && !criteria.owner_user_id
                    && (criteria.customer_ids || []).length === 0
                    && (criteria.product_ids || []).length === 0
                    && (criteria.category_ids || []).length === 0
                    && Number(targetPage || 1) <= 1
                    && resolvedPerPage === DEFAULT_PER_PAGE;

                if (!isBareToday) {
                    params.set('date_mode', criteria.date_mode || 'today');
                }

                if (criteria.date_mode === 'range') {
                    if (criteria.date_from) params.set('date_from', criteria.date_from);
                    if (criteria.date_to) params.set('date_to', criteria.date_to);
                }

                if (Number(targetPage || 1) > 1) {
                    params.set('page', String(targetPage));
                }

                if (resolvedPerPage !== DEFAULT_PER_PAGE) {
                    params.set('per_page', String(resolvedPerPage));
                }

                const qs = params.toString();
                return url.pathname + (qs ? `?${qs}` : '');
            };

            const syncBrowserHistory = (criteria, targetPage, targetPerPage = perPage, mode = 'none') => {
                if (mode === 'none') return;
                const relativeUrl = buildCanonicalRelativeUrl(criteria, targetPage, targetPerPage);
                const currentRelative = window.location.pathname + window.location.search;
                if (mode === 'replace') {
                    window.history.replaceState({ posTxnList: true }, '', relativeUrl);
                } else if (mode === 'push' && relativeUrl !== currentRelative) {
                    window.history.pushState({ posTxnList: true }, '', relativeUrl);
                }
            };

            const buildDataRequestUrl = (criteria, targetPage, targetPerPage = perPage) => {
                const url = new URL(dataEndpoint, window.location.origin);
                url.searchParams.set('page', String(targetPage || 1));
                url.searchParams.set('per_page', String(normalizePerPage(targetPerPage)));
                url.searchParams.set('date_mode', criteria.date_mode || 'today');

                const q = String(criteria.q || '').trim();
                if (q !== '') url.searchParams.set('q', q);

                const identity = String(criteria.identity || '').trim();
                if (identity !== '') url.searchParams.set('identity', identity);

                (criteria.status || []).forEach((s) => url.searchParams.append('status[]', s));
                if (criteria.owner_user_id) url.searchParams.set('owner_user_id', String(criteria.owner_user_id));
                (criteria.customer_ids || []).forEach((id) => url.searchParams.append('customer_ids[]', String(id)));
                (criteria.product_ids || []).forEach((id) => url.searchParams.append('product_ids[]', String(id)));
                (criteria.category_ids || []).forEach((id) => url.searchParams.append('category_ids[]', String(id)));

                if (criteria.date_mode === 'range') {
                    if (criteria.date_from) url.searchParams.set('date_from', criteria.date_from);
                    if (criteria.date_to) url.searchParams.set('date_to', criteria.date_to);
                }

                return url.toString();
            };

            const updateFilterBadge = (criteria) => {
                const count = (criteria.status ? criteria.status.length : 0)
                    + (criteria.customer_ids ? criteria.customer_ids.length : 0)
                    + (criteria.product_ids ? criteria.product_ids.length : 0)
                    + (criteria.category_ids ? criteria.category_ids.length : 0)
                    + (criteria.date_range_enabled ? 1 : 0);

                if (count > 0) {
                    filterCountBadge.textContent = String(count);
                    filterCountBadge.classList.remove('d-none');
                } else {
                    filterCountBadge.textContent = '0';
                    filterCountBadge.classList.add('d-none');
                }
            };

            const formatGroupLabels = (labels) => {
                if (labels.length <= 2) return labels.join(', ');
                return `${labels.slice(0, 2).join(', ')} +${labels.length - 2} lainnya`;
            };

            const renderAppliedSummary = () => {
                const snapCriteria = lastSuccessfulSnapshot ? lastSuccessfulSnapshot.criteria : committedRequest;
                const parts = [];

                parts.push(
                    `<button type="button" class="pos-summary-pill pos-summary-pill-btn js-open-drawer-section" data-section="date">` +
                    `<span class="text-muted">Periode:</span> <strong>${escapeHtml(getPeriodLabel(snapCriteria))}</strong>` +
                    `</button>`
                );

                if (snapCriteria.q && snapCriteria.q.trim() !== '') {
                    parts.push(
                        `<span class="pos-summary-pill"><span class="text-muted">Kata Kunci:</span> <strong>${escapeHtml(snapCriteria.q.trim())}</strong></span>`
                    );
                }

                if (snapCriteria.identity && snapCriteria.identity.trim() !== '') {
                    parts.push(
                        `<span class="pos-summary-pill"><span class="text-muted">Barcode / Nomor Seri:</span> <strong>${escapeHtml(snapCriteria.identity.trim())}</strong></span>`
                    );
                }

                if (snapCriteria.status && snapCriteria.status.length > 0) {
                    const labels = snapCriteria.status.map(getStatusLabel);
                    parts.push(
                        `<button type="button" class="pos-summary-pill pos-summary-pill-btn js-open-drawer-section" data-section="status">` +
                        `<span class="text-muted">Status:</span> <strong>${escapeHtml(formatGroupLabels(labels))}</strong>` +
                        `</button>`
                    );
                }

                if (snapCriteria.customer_ids && snapCriteria.customer_ids.length > 0) {
                    const labels = snapCriteria.customer_ids.map((id) => getLabelForId('customer', id));
                    parts.push(
                        `<button type="button" class="pos-summary-pill pos-summary-pill-btn js-open-drawer-section" data-section="customer">` +
                        `<span class="text-muted">Pelanggan:</span> <strong>${escapeHtml(formatGroupLabels(labels))}</strong>` +
                        `</button>`
                    );
                }

                if (snapCriteria.product_ids && snapCriteria.product_ids.length > 0) {
                    const labels = snapCriteria.product_ids.map((id) => getLabelForId('product', id));
                    parts.push(
                        `<button type="button" class="pos-summary-pill pos-summary-pill-btn js-open-drawer-section" data-section="product">` +
                        `<span class="text-muted">Produk:</span> <strong>${escapeHtml(formatGroupLabels(labels))}</strong>` +
                        `</button>`
                    );
                }

                if (snapCriteria.category_ids && snapCriteria.category_ids.length > 0) {
                    const labels = snapCriteria.category_ids.map((id) => getLabelForId('category', id));
                    parts.push(
                        `<button type="button" class="pos-summary-pill pos-summary-pill-btn js-open-drawer-section" data-section="category">` +
                        `<span class="text-muted">Kategori:</span> <strong>${escapeHtml(formatGroupLabels(labels))}</strong>` +
                        `</button>`
                    );
                }

                appliedSummaryEl.innerHTML = parts.join('');
                updateFilterBadge(snapCriteria);
            };

            const syncTopInputsFromCriteria = (criteria) => {
                searchInput.value = criteria.q || '';
                identityInput.value = criteria.identity || '';
            };

            const syncDateInputsEnabledUI = () => {
                const enabled = Boolean(dateEnabledCheckbox.checked);
                dateFromInput.disabled = !enabled;
                dateToInput.disabled = !enabled;
            };

            const renderDrawerStatusControls = () => {
                const selected = drawerDraft.status || [];
                statusCheckboxes.forEach((cb) => {
                    cb.checked = selected.includes(cb.value);
                });
                if (selected.length > 0) {
                    statusCountBadge.textContent = `${selected.length} dipilih`;
                    statusCountBadge.classList.remove('d-none');
                    statusClearBtn.classList.remove('d-none');
                } else {
                    statusCountBadge.classList.add('d-none');
                    statusClearBtn.classList.add('d-none');
                }
            };

            const renderSelectorChips = (type) => {
                const ids = drawerDraft[SELECTOR_ID_KEY[type]] || [];
                const countEl = document.getElementById(`pos-selector-count-${type}`);
                const clearBtn = document.getElementById(`pos-selector-clear-${type}`);
                const chipsEl = document.getElementById(`pos-selector-chips-${type}`);
                const state = selectorState[type];

                if (ids.length === 0) {
                    countEl.classList.add('d-none');
                    clearBtn.classList.add('d-none');
                    chipsEl.classList.add('d-none');
                    chipsEl.innerHTML = '';
                    state.expanded = false;
                    return;
                }

                countEl.textContent = `${ids.length} dipilih`;
                countEl.classList.remove('d-none');
                clearBtn.classList.remove('d-none');
                chipsEl.classList.remove('d-none');

                const visibleIds = state.expanded ? ids : ids.slice(0, MAX_VISIBLE_CHIPS);
                const hiddenCount = ids.length - visibleIds.length;
                const badgeCls = CHIP_BADGE_CLASS[type] || 'badge-secondary';

                let html = visibleIds.map((id) => {
                    const label = getLabelForId(type, id);
                    return `<span class="badge ${badgeCls} pos-chip">` +
                        `<span class="text-break">${escapeHtml(label)}</span>` +
                        `<button type="button" class="pos-chip-remove js-remove-selector-chip" data-type="${type}" data-id="${id}" aria-label="Hapus">&times;</button>` +
                        `</span>`;
                }).join('');

                if (hiddenCount > 0) {
                    html += `<button type="button" class="btn btn-link btn-sm p-0 small js-toggle-chip-expand" data-type="${type}">+${hiddenCount} lainnya</button>`;
                } else if (ids.length > MAX_VISIBLE_CHIPS && state.expanded) {
                    html += `<button type="button" class="btn btn-link btn-sm p-0 small js-toggle-chip-expand" data-type="${type}">Ringkas</button>`;
                }

                chipsEl.innerHTML = html;
            };

            const renderSelectorDropdown = (type) => {
                const state = selectorState[type];
                const dropdownEl = document.getElementById(`pos-selector-dropdown-${type}`);
                const inputEl = document.getElementById(`pos-selector-input-${type}`);
                const query = (inputEl.value || '').trim();

                if (!state.open || query.length < 2) {
                    dropdownEl.classList.add('d-none');
                    return;
                }

                const selectedIds = drawerDraft[SELECTOR_ID_KEY[type]] || [];
                let html = '';

                if (state.loading) {
                    html = `<div class="px-3 py-2 text-muted small">Mencari opsi...</div>`;
                } else if (state.error) {
                    html = `<div class="px-3 py-2 text-danger small">${escapeHtml(state.error)}</div>`;
                } else if (!state.options || state.options.length === 0) {
                    html = `<div class="px-3 py-3 text-center text-muted small">Tidak ada opsi ditemukan.</div>`;
                } else {
                    html = state.options.map((opt) => {
                        const checked = selectedIds.includes(Number(opt.id)) ? 'checked' : '';
                        const sub = opt.sublabel ? `<span class="text-muted small">${escapeHtml(opt.sublabel)}</span>` : '';
                        return `<label class="pos-checkbox-option">` +
                            `<input type="checkbox" class="form-check-input pos-checkbox-input js-selector-option-cb" data-type="${type}" data-id="${opt.id}" data-label="${escapeHtml(opt.label)}" ${checked}>` +
                            `<span class="d-flex flex-column text-break"><span class="font-weight-bold">${escapeHtml(opt.label)}</span>${sub}</span>` +
                            `</label>`;
                    }).join('');

                    if (state.hasMore) {
                        html += `<div class="px-3 py-2 border-top bg-light text-muted small">Menampilkan 25 hasil pertama. Persempit pencarian untuk hasil lebih spesifik.</div>`;
                    }
                }

                dropdownEl.innerHTML = html;
                dropdownEl.classList.remove('d-none');
            };

            const fetchSelectorOptions = async (type, query) => {
                const state = selectorState[type];
                const trimmed = (query || '').trim();
                if (trimmed.length < 2) {
                    state.options = [];
                    state.hasMore = false;
                    state.loading = false;
                    state.error = null;
                    renderSelectorDropdown(type);
                    return;
                }

                const token = ++state.token;
                state.loading = true;
                state.error = null;
                state.open = true;
                renderSelectorDropdown(type);

                try {
                    const url = new URL(filterOptionsEndpoint, window.location.origin);
                    url.searchParams.set('type', type);
                    url.searchParams.set('q', trimmed);
                    const res = await jsonRequest(url.toString(), 'GET');
                    if (token !== state.token) return;
                    state.options = Array.isArray(res.options) ? res.options : [];
                    state.hasMore = Boolean(res.has_more);
                    state.loading = false;
                    state.options.forEach((opt) => {
                        if (opt && opt.id) {
                            labelStore[type][Number(opt.id)] = {
                                label: String(opt.label || `#${opt.id}`),
                                missing: false,
                            };
                        }
                    });
                    renderSelectorDropdown(type);
                } catch (err) {
                    if (token !== state.token) return;
                    state.loading = false;
                    state.error = err.message || 'Gagal memuat opsi.';
                    renderSelectorDropdown(type);
                }
            };

            const syncDrawerControlsFromDraft = () => {
                drawerErrorEl.classList.add('d-none');
                drawerErrorEl.textContent = '';

                dateEnabledCheckbox.checked = Boolean(drawerDraft.date_range_enabled);
                if (drawerDraft.date_range_enabled) {
                    // Preserve intentionally empty bounds on open-ended ranges (e.g. end-only or start-only).
                    dateFromInput.value = drawerDraft.date_from || '';
                    dateToInput.value = drawerDraft.date_to || '';
                } else {
                    dateFromInput.value = drawerDraft.date_from || todayDate;
                    dateToInput.value = drawerDraft.date_to || todayDate;
                }
                syncDateInputsEnabledUI();

                renderDrawerStatusControls();
                SELECTOR_TYPES.forEach((type) => {
                    const inputEl = document.getElementById(`pos-selector-input-${type}`);
                    inputEl.value = '';
                    selectorState[type].open = false;
                    selectorState[type].options = [];
                    selectorState[type].hasMore = false;
                    renderSelectorChips(type);
                    renderSelectorDropdown(type);
                });
            };

            const openDrawer = (focusSection = null) => {
                drawerDraft = cloneCriteria(committedRequest);
                if (!drawerDraft.date_range_enabled) {
                    drawerDraft.date_from = todayDate;
                    drawerDraft.date_to = todayDate;
                }
                syncDrawerControlsFromDraft();
                drawerOpen = true;
                drawerEl.classList.remove('d-none');
                drawerBackdrop.classList.remove('d-none');

                if (focusSection) {
                    const sectionEl = drawerEl.querySelector(`[data-drawer-section="${focusSection}"]`);
                    if (sectionEl) {
                        sectionEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        sectionEl.classList.add('pos-drawer-section-highlight');
                        setTimeout(() => sectionEl.classList.remove('pos-drawer-section-highlight'), 1400);
                        const focusable = sectionEl.querySelector('input, button');
                        if (focusable) focusable.focus();
                    }
                }
            };

            const closeDrawerAndDiscard = () => {
                if (!drawerOpen) return;
                drawerOpen = false;
                drawerEl.classList.add('d-none');
                drawerBackdrop.classList.add('d-none');
                drawerDraft = cloneCriteria(committedRequest);
                if (!drawerDraft.date_range_enabled) {
                    drawerDraft.date_from = todayDate;
                    drawerDraft.date_to = todayDate;
                }
                syncDrawerControlsFromDraft();
            };

            const validateRangeCriteria = (criteria) => {
                if (!criteria.date_range_enabled) return null;
                const from = (criteria.date_from || '').trim();
                const to = (criteria.date_to || '').trim();
                if (!from && !to) {
                    return 'Rentang tanggal tidak valid: pilih minimal satu tanggal saat Batasi tanggal diaktifkan.';
                }
                if (from && to && from > to) {
                    return 'Rentang tanggal tidak valid: tanggal awal harus sebelum atau sama dengan tanggal akhir.';
                }
                return null;
            };

            const canCancelRow = (row) => {
                if (!row || row.status !== 'DRAFT') return false;
                return canRequestCancel;
            };

            const applyCancelButtonState = (row) => {
                const approval = row && row.cancel_approval ? row.cancel_approval : null;

                if (!approval || !approval.request_id) {
                    return {
                        className: 'btn btn-sm pos-btn pos-btn-danger js-cancel-transaction',
                        label: 'Batalkan',
                        attrs: '',
                    };
                }

                if (approval.state === 'approved' && (approval.approval_token || approval.token)) {
                    const token = escapeHtml(approval.approval_token || approval.token);
                    return {
                        className: 'btn btn-sm pos-btn pos-btn-success js-cancel-transaction',
                        label: 'Lanjutkan / Batalkan',
                        attrs: ` data-approval-request-id="${approval.request_id}" data-approval-token="${token}"`,
                    };
                }

                return {
                    className: 'btn btn-sm pos-btn pos-btn-warning js-cancel-transaction',
                    label: 'Periksa Persetujuan',
                    attrs: ` data-approval-request-id="${approval.request_id}" data-approval-pending="${approval.request_id}"`,
                };
            };

            const buildActions = (row) => {
                const returnTo = encodeURIComponent(
                    lastSuccessfulSnapshot
                        ? buildCanonicalRelativeUrl(
                            lastSuccessfulSnapshot.criteria,
                            lastSuccessfulSnapshot.page,
                            lastSuccessfulSnapshot.perPage
                        )
                        : (window.location.pathname + window.location.search)
                );
                const actions = [
                    `<a class="btn btn-sm pos-btn pos-btn-secondary" href="${transactionsBaseUrl}/${row.id}?return_to=${returnTo}">Detail</a>`,
                ];

                if (canReprint) {
                    actions.push(`<button type="button" class="btn btn-sm pos-btn pos-btn-accent js-reprint-transaction" data-id="${row.id}">Cetak Ulang</button>`);
                }

                if (canLoad && row.status === 'DRAFT') {
                    actions.push(`<button type="button" class="btn btn-sm pos-btn pos-btn-primary js-load-transaction" data-id="${row.id}">Muat</button>`);
                }

                if (canResetToDraft && row.status === 'LOADED') {
                    actions.push(`<button type="button" class="btn btn-sm pos-btn pos-btn-warning js-reset-transaction" data-id="${row.id}">Kembalikan ke Draf</button>`);
                }

                if (canCancelRow(row)) {
                    const cancelState = applyCancelButtonState(row);
                    actions.push(`<button type="button" class="${cancelState.className}" data-id="${row.id}"${cancelState.attrs}>${cancelState.label}</button>`);
                }

                return `<div class="pos-row-actions">${actions.join('')}</div>`;
            };

            const renderLoadingState = (message = 'Memuat transaksi...') => {
                tableBody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">${escapeHtml(message)}</td></tr>`;
            };

            const renderEmptyState = (message = 'Tidak ada transaksi.') => {
                tableBody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">${escapeHtml(message)}</td></tr>`;
            };

            const renderOutOfRangeState = (requestedPage, lastPage) => {
                tableBody.innerHTML = `<tr><td colspan="8" class="text-center py-4">` +
                    `<div class="text-dark font-weight-bold mb-2">Halaman ${escapeHtml(requestedPage)} tidak tersedia (hanya ada ${escapeHtml(lastPage)} halaman untuk filter saat ini).</div>` +
                    `<div class="d-inline-flex flex-wrap justify-content-center" style="gap: 0.5rem;">` +
                    `<button type="button" class="btn btn-sm pos-btn pos-btn-primary js-go-to-page" data-page="${escapeHtml(lastPage)}">Ke Halaman Terakhir (${escapeHtml(lastPage)})</button>` +
                    `<button type="button" class="btn btn-sm pos-btn pos-btn-secondary js-go-to-page" data-page="1">Ke Halaman 1</button>` +
                    `</div>` +
                    `</td></tr>`;
            };

            const renderErrorState = (message = 'Gagal memuat transaksi.') => {
                tableBody.innerHTML = `<tr><td colspan="8" class="text-center text-danger py-4">` +
                    `<div>${escapeHtml(message)}</div>` +
                    `<button type="button" class="btn btn-sm pos-btn pos-btn-danger mt-2 js-retry-load">Coba Lagi</button>` +
                    `</td></tr>`;
            };

            const renderRows = (rows) => {
                tableBody.innerHTML = rows.map((row) => {
                    const ownerName = row.owner && row.owner.name ? row.owner.name : '-';
                    const customerName = row.customer && row.customer.customer_name ? row.customer.customer_name : '-';
                    const grandTotal = row.snapshot_totals && row.snapshot_totals.grand_total
                        ? row.snapshot_totals.grand_total
                        : 0;
                    const createdAt = formatDateTime(row.created_at || row.updated_at);
                    const updatedAt = row.updated_at ? formatDateTime(row.updated_at) : null;
                    const updatedSub = updatedAt && updatedAt !== createdAt
                        ? `<div class="small text-muted">Diperbarui: ${escapeHtml(updatedAt)}</div>`
                        : '';
                    const note = row.note ? String(row.note) : '';
                    const noteExcerpt = row.note_excerpt ? String(row.note_excerpt) : '-';
                    const noteTitle = note !== '' ? ` title="${escapeHtml(note)}"` : '';

                    return `
                        <tr>
                            <td><strong>${escapeHtml(row.code)}</strong></td>
                            <td><span class="badge ${statusBadgeClass(row.status)}">${escapeHtml(getStatusLabel(row.status) || '-')}</span></td>
                            <td>${escapeHtml(ownerName)}</td>
                            <td>${escapeHtml(customerName)}</td>
                            <td class="text-break"><span${noteTitle}>${escapeHtml(noteExcerpt)}</span></td>
                            <td class="text-right">${formatCurrency(grandTotal)}</td>
                            <td><div>${escapeHtml(createdAt)}</div>${updatedSub}</td>
                            <td class="text-right">${buildActions(row)}</td>
                        </tr>
                    `;
                }).join('');
            };

            const clearPageJumpError = () => {
                pageJumpErrorEl.textContent = '';
                pageJumpErrorEl.classList.add('d-none');
            };

            const showPageJumpError = (message) => {
                pageJumpErrorEl.textContent = message;
                pageJumpErrorEl.classList.remove('d-none');
            };

            const buildPaginationSequence = (currentPage, lastPage) => {
                const totalPages = Math.max(1, Number(lastPage || 1));
                if (totalPages <= 7) {
                    return Array.from({ length: totalPages }, (_, idx) => idx + 1);
                }

                const clamped = Math.min(Math.max(Number(currentPage || 1), 1), totalPages);
                const pages = new Set([1, totalPages, clamped]);
                if (clamped - 1 >= 1) pages.add(clamped - 1);
                if (clamped + 1 <= totalPages) pages.add(clamped + 1);
                if (clamped <= 3) {
                    pages.add(2);
                    pages.add(3);
                    pages.add(4);
                }
                if (clamped >= totalPages - 2) {
                    pages.add(totalPages - 1);
                    pages.add(totalPages - 2);
                    pages.add(totalPages - 3);
                }

                const sorted = Array.from(pages).filter((p) => p >= 1 && p <= totalPages).sort((a, b) => a - b);
                const result = [];
                for (let i = 0; i < sorted.length; i++) {
                    const p = sorted[i];
                    if (i > 0) {
                        const gap = p - sorted[i - 1];
                        if (gap === 2) {
                            result.push(sorted[i - 1] + 1);
                        } else if (gap > 2) {
                            result.push('ellipsis');
                        }
                    }
                    result.push(p);
                }
                return result;
            };

            const updatePaginationState = (isLoading = false) => {
                const currentPage = Number(pagination?.current_page || 1);
                const lastPage = Math.max(1, Number(pagination?.last_page || 1));
                const total = Number(pagination?.total || 0);
                const effectivePerPage = normalizePerPage(pagination?.per_page || perPage);

                perPageSelect.value = String(effectivePerPage);
                perPageSelect.disabled = Boolean(isLoading);

                const hasData = total > 0;
                const isOutOfRange = hasData && currentPage > lastPage;

                prevButton.disabled = Boolean(isLoading) || !hasData || currentPage <= 1;
                nextButton.disabled = Boolean(isLoading) || !hasData || currentPage >= lastPage;

                pageJumpInput.max = String(lastPage);
                pageJumpInput.disabled = Boolean(isLoading) || !hasData || lastPage <= 1;
                pageJumpButton.disabled = Boolean(isLoading) || !hasData || lastPage <= 1;

                if (!hasData) {
                    paginationLabel.textContent = `Halaman 1 / 1 • Total 0 transaksi`;
                    pageNumbersEl.innerHTML = `<button type="button" class="btn btn-sm pos-btn pos-page-btn pos-page-btn-current" aria-current="page" disabled>1</button>`;
                    return;
                }

                if (isOutOfRange) {
                    paginationLabel.textContent = `Halaman ${currentPage} / ${lastPage} (di luar rentang) • Total ${total} transaksi`;
                } else {
                    const from = (currentPage - 1) * effectivePerPage + 1;
                    const to = Math.min(currentPage * effectivePerPage, total);
                    paginationLabel.textContent = `Menampilkan ${from}–${to} dari ${total} transaksi • Halaman ${currentPage} / ${lastPage}`;
                }

                const seq = buildPaginationSequence(currentPage, lastPage);
                pageNumbersEl.innerHTML = seq.map((item) => {
                    if (item === 'ellipsis') {
                        return `<span class="pos-page-ellipsis" aria-hidden="true">&hellip;</span>`;
                    }
                    const isCurrent = item === currentPage && !isOutOfRange;
                    const cls = isCurrent
                        ? 'btn btn-sm pos-btn pos-page-btn pos-page-btn-current'
                        : 'btn btn-sm pos-btn pos-btn-secondary pos-page-btn js-page-number';
                    const ariaCurrent = isCurrent ? ' aria-current="page"' : '';
                    const disabledAttr = (isLoading || isCurrent) ? ' disabled' : '';
                    return `<button type="button" class="${cls}" data-page="${item}" aria-label="Halaman ${item}"${ariaCurrent}${disabledAttr}>${item}</button>`;
                }).join('');
            };

            const setStatus = (message, tone = 'muted') => {
                statusNote.textContent = message || '';
                statusNote.classList.remove('text-danger', 'text-success', 'text-muted');
                statusNote.classList.add(tone === 'danger' ? 'text-danger' : (tone === 'success' ? 'text-success' : 'text-muted'));
            };

            const setLoadingControls = (isLoading) => {
                filterButton.disabled = Boolean(isLoading);
                openDrawerButton.disabled = Boolean(isLoading);
                resetTopButton.disabled = Boolean(isLoading);
                updatePaginationState(Boolean(isLoading));
            };

            const loadRows = async ({ showLoading = true, historyMode = 'none' } = {}) => {
                const requestCriteria = cloneCriteria(committedRequest);
                const requestPage = Number(page || 1);
                const requestPerPage = normalizePerPage(perPage);
                const loadToken = ++latestLoadToken;
                const effectiveHistoryMode = historyMode !== 'none' ? historyMode : pendingHistoryMode;
                pendingHistoryMode = effectiveHistoryMode;
                clearPageJumpError();

                if (showLoading) {
                    renderLoadingState();
                }
                setLoadingControls(true);
                setStatus(showLoading ? 'Memuat transaksi...' : defaultStatusMessage, showLoading ? 'muted' : 'success');

                try {
                    const response = await jsonRequest(buildDataRequestUrl(requestCriteria, requestPage, requestPerPage), 'GET');
                    if (loadToken !== latestLoadToken) {
                        return null;
                    }

                    pagination = response.pagination || { current_page: requestPage, last_page: 1, per_page: requestPerPage, total: 0 };
                    const rows = Array.isArray(response.data) ? response.data : [];

                    lastSuccessfulSnapshot = {
                        criteria: cloneCriteria(requestCriteria),
                        page: Number(pagination.current_page || requestPage),
                        perPage: normalizePerPage(pagination.per_page || requestPerPage),
                        pagination: { ...pagination },
                        rows,
                        labels: cloneLabels(labelStore),
                    };
                    page = lastSuccessfulSnapshot.page;
                    perPage = lastSuccessfulSnapshot.perPage;

                    renderAppliedSummary();
                    syncBrowserHistory(lastSuccessfulSnapshot.criteria, lastSuccessfulSnapshot.page, lastSuccessfulSnapshot.perPage, effectiveHistoryMode);
                    pendingHistoryMode = 'none';

                    const total = Number(pagination?.total || 0);
                    const lastPage = Math.max(1, Number(pagination?.last_page || 1));

                    if (rows.length === 0 && total > 0 && page > lastPage) {
                        renderOutOfRangeState(page, lastPage);
                        setStatus(`Halaman ${page} melebihi jumlah halaman yang tersedia (${lastPage}).`, 'danger');
                    } else if (rows.length === 0) {
                        renderEmptyState();
                        setStatus('Tidak ada transaksi pada filter saat ini.', 'muted');
                    } else {
                        renderRows(rows);
                        setStatus(`Menampilkan ${rows.length} transaksi (total ${total}). ${defaultStatusMessage}`, 'success');
                    }
                    updatePaginationState(false);
                    return true;
                } catch (error) {
                    if (loadToken !== latestLoadToken) {
                        return null;
                    }
                    // Do NOT overwrite lastSuccessfulSnapshot or URL on failure!
                    pagination = { current_page: requestPage, last_page: 1, per_page: requestPerPage, total: 0 };
                    renderErrorState(error.message || 'Gagal memuat transaksi.');
                    updatePaginationState(false);
                    setStatus(error.message || 'Gagal memuat transaksi.', 'danger');
                    return false;
                } finally {
                    if (loadToken === latestLoadToken) {
                        setLoadingControls(false);
                        updatePaginationState(false);
                    }
                }
            };

            const commitAndLoad = async (nextCriteria, historyMode = 'push') => {
                const normalized = cloneCriteria(nextCriteria);
                normalized.q = String(normalized.q || '').trim();
                normalized.identity = String(normalized.identity || '').trim();
                normalized.date_mode = resolveDateModeForCriteria(normalized);

                if (normalized.date_mode !== 'range') {
                    normalized.date_from = null;
                    normalized.date_to = null;
                }

                const rangeErr = validateRangeCriteria(normalized);
                if (rangeErr) {
                    if (drawerOpen) {
                        drawerErrorEl.textContent = rangeErr;
                        drawerErrorEl.classList.remove('d-none');
                    } else {
                        setStatus(rangeErr, 'danger');
                    }
                    return false;
                }

                committedRequest = normalized;
                page = 1;
                if (drawerOpen) {
                    drawerOpen = false;
                    drawerEl.classList.add('d-none');
                    drawerBackdrop.classList.add('d-none');
                }
                return loadRows({ showLoading: true, historyMode });
            };

            const resetAllFilters = async () => {
                const fresh = createDefaultCriteria();
                perPage = DEFAULT_PER_PAGE;
                perPageSelect.value = String(perPage);
                pageJumpInput.value = '';
                clearPageJumpError();
                syncTopInputsFromCriteria(fresh);
                dateEnabledCheckbox.checked = false;
                dateFromInput.value = todayDate;
                dateToInput.value = todayDate;
                syncDateInputsEnabledUI();
                drawerDraft = cloneCriteria(fresh);
                await commitAndLoad(fresh, 'replace');
            };

            const parseCriteriaFromUrl = async () => {
                const params = new URLSearchParams(window.location.search);
                const criteria = createDefaultCriteria();
                criteria.q = (params.get('q') || '').trim();
                criteria.identity = (params.get('identity') || '').trim();
                criteria.status = params.getAll('status[]').map((s) => s.trim().toUpperCase()).filter(Boolean);
                const owner = Number(params.get('owner_user_id') || 0);
                criteria.owner_user_id = owner > 0 ? owner : null;
                criteria.customer_ids = [...new Set(params.getAll('customer_ids[]').map(Number).filter((n) => n > 0))];
                criteria.product_ids = [...new Set(params.getAll('product_ids[]').map(Number).filter((n) => n > 0))];
                criteria.category_ids = [...new Set(params.getAll('category_ids[]').map(Number).filter((n) => n > 0))];

                const rawMode = (params.get('date_mode') || '').trim();
                const rawFrom = (params.get('date_from') || '').trim();
                const rawTo = (params.get('date_to') || '').trim();

                if (rawMode === 'range' || (!rawMode && (rawFrom || rawTo))) {
                    criteria.date_range_enabled = true;
                    criteria.date_mode = 'range';
                    criteria.date_from = rawFrom || null;
                    criteria.date_to = rawTo || null;
                } else if (rawMode === 'all') {
                    criteria.date_range_enabled = false;
                    criteria.date_mode = 'all';
                } else if (rawMode === 'today') {
                    criteria.date_range_enabled = false;
                    criteria.date_mode = 'today';
                } else {
                    criteria.date_range_enabled = false;
                    criteria.date_mode = resolveDateModeForCriteria(criteria);
                }

                const parsedPage = Number(params.get('page') || 1);
                const parsedPerPage = normalizePerPage(params.get('per_page') || DEFAULT_PER_PAGE);

                // Resolve any missing labels for restored IDs
                await Promise.all(SELECTOR_TYPES.map(async (type) => {
                    const ids = criteria[SELECTOR_ID_KEY[type]] || [];
                    const unknownIds = ids.filter((id) => !labelStore[type][id]);
                    if (unknownIds.length === 0) return;
                    try {
                        const url = new URL(filterOptionsEndpoint, window.location.origin);
                        url.searchParams.set('type', type);
                        unknownIds.forEach((id) => url.searchParams.append('selected_ids[]', String(id)));
                        const res = await jsonRequest(url.toString(), 'GET');
                        if (Array.isArray(res.selected)) {
                            res.selected.forEach((item) => {
                                if (item && item.id) {
                                    labelStore[type][Number(item.id)] = {
                                        label: String(item.label || `#${item.id}`),
                                        missing: Boolean(item.missing),
                                    };
                                }
                            });
                        }
                    } catch (e) {
                        // Keep fallback ID labels
                    }
                }));

                return { criteria, page: parsedPage > 0 ? parsedPage : 1, perPage: parsedPerPage };
            };

            const resetCancelButton = (button) => {
                button.removeAttribute('data-approval-pending');
                button.removeAttribute('data-approval-token');
                button.removeAttribute('data-approval-request-id');
                button.className = 'btn btn-sm pos-btn pos-btn-danger js-cancel-transaction';
                button.textContent = 'Batalkan';
            };

            const requestCancelApproval = async (button, transactionId) => {
                const { value: reasonInput, isDismissed } = await Swal.fire({
                    title: 'Permintaan Persetujuan',
                    text: 'Masukkan alasan pembatalan transaksi (opsional).',
                    input: 'textarea',
                    inputPlaceholder: 'Tulis alasan di sini...',
                    showCancelButton: true,
                    confirmButtonText: 'Kirim Permintaan',
                    cancelButtonText: 'Tutup',
                });

                if (isDismissed) return;

                const response = await jsonRequest(approvalRequestsBaseUrl, 'POST', {
                    action_type: 'TRANSACTION_CANCEL',
                    target_type: 'pos_transaction',
                    target_id: transactionId,
                    payload: {},
                    reason: (reasonInput || '').trim() || null,
                });

                if (!response || !response.request_id) {
                    throw new Error('Permintaan persetujuan tidak valid.');
                }

                button.setAttribute('data-approval-pending', String(response.request_id));
                button.setAttribute('data-approval-request-id', String(response.request_id));
                button.removeAttribute('data-approval-token');
                button.className = 'btn btn-sm pos-btn pos-btn-warning js-cancel-transaction';
                button.textContent = 'Periksa Persetujuan';
                setStatus('Permintaan pembatalan dikirim. Klik lagi untuk memeriksa hasil persetujuan atau setujui dengan OTP.', 'success');

                if (window.PosActionOtpModal && typeof Swal !== 'undefined') {
                    const routeChoice = await Swal.fire({
                        title: 'Pilih Metode Persetujuan',
                        text: 'Permintaan pembatalan telah dibuat. Anda dapat menunggu Antrian Persetujuan atau langsung verifikasi dengan OTP Supervisor.',
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonText: 'Setujui dengan OTP',
                        cancelButtonText: 'Tunggu Antrian Persetujuan',
                    });
                    if (routeChoice.isConfirmed) {
                        window.PosActionOtpModal.open({
                            requestId: response.request_id,
                            actionType: 'TRANSACTION_CANCEL',
                            onApproved: (otpRes) => {
                                const token = otpRes && (otpRes.approval_token || otpRes.token);
                                if (token) {
                                    button.removeAttribute('data-approval-pending');
                                    button.setAttribute('data-approval-request-id', String(response.request_id));
                                    button.setAttribute('data-approval-token', token);
                                    button.className = 'btn btn-sm pos-btn pos-btn-success js-cancel-transaction';
                                    button.textContent = 'Lanjutkan / Batalkan';
                                    setStatus('Persetujuan OTP tersedia. Klik tombol untuk Lanjutkan atau Batalkan.', 'success');
                                }
                            },
                        });
                    }
                }
            };

            const checkCancelApproval = async (button) => {
                const requestId = button.getAttribute('data-approval-pending') || button.getAttribute('data-approval-request-id');
                if (!requestId) return;

                const response = await jsonRequest(`${approvalRequestsBaseUrl}/${requestId}`, 'GET');
                const state = String(response && (response.state || response.status) || '').toLowerCase();

                if (state === 'pending') {
                    setStatus('Permintaan masih menunggu persetujuan supervisor.', 'muted');
                    if (window.PosActionOtpModal && typeof Swal !== 'undefined') {
                        const switchChoice = await Swal.fire({
                            title: 'Permintaan Masih Pending',
                            text: 'Permintaan pembatalan ini masih menunggu supervisor. Ingin menyetujuinya sekarang dengan OTP Supervisor?',
                            icon: 'info',
                            showCancelButton: true,
                            confirmButtonText: 'Setujui dengan OTP',
                            cancelButtonText: 'Tetap Tunggu Antrian',
                        });
                        if (switchChoice.isConfirmed) {
                            window.PosActionOtpModal.open({
                                requestId: requestId,
                                actionType: 'TRANSACTION_CANCEL',
                                onApproved: (otpRes) => {
                                    const token = otpRes && (otpRes.approval_token || otpRes.token);
                                    if (token) {
                                        button.removeAttribute('data-approval-pending');
                                        button.setAttribute('data-approval-request-id', String(requestId));
                                        button.setAttribute('data-approval-token', token);
                                        button.className = 'btn btn-sm pos-btn pos-btn-success js-cancel-transaction';
                                        button.textContent = 'Lanjutkan / Batalkan';
                                        setStatus('Persetujuan OTP tersedia. Klik tombol untuk Lanjutkan atau Batalkan.', 'success');
                                    }
                                },
                            });
                        }
                    }
                    return;
                }

                if (state === 'approved' && (response.approval_token || response.token)) {
                    const token = response.approval_token || response.token;
                    button.removeAttribute('data-approval-pending');
                    button.setAttribute('data-approval-request-id', String(requestId));
                    button.setAttribute('data-approval-token', token);
                    button.className = 'btn btn-sm pos-btn pos-btn-success js-cancel-transaction';
                    button.textContent = 'Lanjutkan / Batalkan';
                    setStatus('Persetujuan tersedia. Klik tombol untuk melanjutkan atau membuang persetujuan.', 'success');
                    return;
                }

                resetCancelButton(button);
                if (state === 'rejected') {
                    const reason = String(response.decision_reason || '').trim();
                    setStatus(reason ? `Permintaan ditolak: ${reason}` : 'Permintaan pembatalan ditolak.', 'danger');
                } else if (state === 'cancelled') {
                    setStatus('Permintaan pembatalan dibatalkan.', 'muted');
                } else if (state === 'expired') {
                    setStatus('Persetujuan pembatalan kedaluwarsa. Ajukan ulang bila diperlukan.', 'danger');
                } else {
                    setStatus('Status persetujuan tidak dikenali. Ajukan ulang permintaan.', 'danger');
                }
            };

            const discardCancelApproval = async (button) => {
                const requestId = button.getAttribute('data-approval-pending') || button.getAttribute('data-approval-request-id');
                if (requestId) {
                    try {
                        await jsonRequest(`${approvalRequestsBaseUrl}/${requestId}/cancel`, 'POST', {});
                    } catch (error) {
                        // Ignore
                    }
                }
                resetCancelButton(button);
                setStatus('Persetujuan pembatalan dibuang tanpa mengubah transaksi.', 'muted');
            };

            // Event Listeners: Top bar Search / Enter / Filter / Reset
            const applyFromTopBar = async () => {
                const next = cloneCriteria(committedRequest);
                next.q = searchInput.value || '';
                next.identity = identityInput.value || '';
                await commitAndLoad(next, 'push');
            };

            filterButton.addEventListener('click', applyFromTopBar);

            searchInput.addEventListener('keydown', async (event) => {
                if (event.key !== 'Enter') return;
                event.preventDefault();
                await applyFromTopBar();
            });

            identityInput.addEventListener('keydown', async (event) => {
                if (event.key !== 'Enter') return;
                event.preventDefault();
                await applyFromTopBar();
            });

            openDrawerButton.addEventListener('click', () => openDrawer());
            resetTopButton.addEventListener('click', resetAllFilters);

            // Applied summary click -> open drawer at section
            appliedSummaryEl.addEventListener('click', (event) => {
                const btn = event.target.closest('.js-open-drawer-section');
                if (!btn) return;
                openDrawer(btn.getAttribute('data-section'));
            });

            // Drawer close / cancel / backdrop / Escape
            drawerCloseBtn.addEventListener('click', closeDrawerAndDiscard);
            drawerCancelBtn.addEventListener('click', closeDrawerAndDiscard);
            drawerBackdrop.addEventListener('click', closeDrawerAndDiscard);

            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && drawerOpen) {
                    const anyOpenDropdown = SELECTOR_TYPES.some((t) => selectorState[t].open);
                    if (anyOpenDropdown) {
                        SELECTOR_TYPES.forEach((t) => {
                            selectorState[t].open = false;
                            renderSelectorDropdown(t);
                        });
                        return;
                    }
                    closeDrawerAndDiscard();
                }
            });

            // Drawer Apply / Reset
            drawerApplyBtn.addEventListener('click', async () => {
                const next = cloneCriteria(drawerDraft);
                next.q = searchInput.value || '';
                next.identity = identityInput.value || '';
                next.date_range_enabled = Boolean(dateEnabledCheckbox.checked);
                next.date_from = next.date_range_enabled ? (dateFromInput.value || null) : null;
                next.date_to = next.date_range_enabled ? (dateToInput.value || null) : null;
                await commitAndLoad(next, 'push');
            });

            drawerResetBtn.addEventListener('click', resetAllFilters);

            // Drawer date toggle & inputs
            dateEnabledCheckbox.addEventListener('change', () => {
                drawerDraft.date_range_enabled = Boolean(dateEnabledCheckbox.checked);
                if (drawerDraft.date_range_enabled) {
                    if (!dateFromInput.value && !dateToInput.value) {
                        dateFromInput.value = todayDate;
                        dateToInput.value = todayDate;
                    }
                    drawerDraft.date_from = dateFromInput.value || null;
                    drawerDraft.date_to = dateToInput.value || null;
                }
                syncDateInputsEnabledUI();
            });

            dateFromInput.addEventListener('change', () => {
                drawerDraft.date_from = dateFromInput.value || null;
            });

            dateToInput.addEventListener('change', () => {
                drawerDraft.date_to = dateToInput.value || null;
            });

            // Drawer status checkboxes
            statusCheckboxes.forEach((cb) => {
                cb.addEventListener('change', () => {
                    drawerDraft.status = statusCheckboxes.filter((el) => el.checked).map((el) => el.value);
                    renderDrawerStatusControls();
                });
            });

            statusClearBtn.addEventListener('click', () => {
                drawerDraft.status = [];
                renderDrawerStatusControls();
            });

            // Drawer multi-select option search & checkbox toggling
            SELECTOR_TYPES.forEach((type) => {
                const inputEl = document.getElementById(`pos-selector-input-${type}`);
                const clearBtn = document.getElementById(`pos-selector-clear-${type}`);

                inputEl.addEventListener('focus', () => {
                    if ((inputEl.value || '').trim().length >= 2) {
                        selectorState[type].open = true;
                        renderSelectorDropdown(type);
                    }
                });

                inputEl.addEventListener('input', () => {
                    clearTimeout(selectorState[type].timer);
                    const val = inputEl.value || '';
                    if (val.trim().length < 2) {
                        selectorState[type].open = false;
                        selectorState[type].options = [];
                        renderSelectorDropdown(type);
                        return;
                    }
                    selectorState[type].timer = setTimeout(() => {
                        fetchSelectorOptions(type, val);
                    }, 250);
                });

                clearBtn.addEventListener('click', () => {
                    drawerDraft[SELECTOR_ID_KEY[type]] = [];
                    renderSelectorChips(type);
                    renderSelectorDropdown(type);
                });
            });

            drawerEl.addEventListener('click', (event) => {
                const removeBtn = event.target.closest('.js-remove-selector-chip');
                if (removeBtn) {
                    const type = removeBtn.getAttribute('data-type');
                    const id = Number(removeBtn.getAttribute('data-id') || 0);
                    const key = SELECTOR_ID_KEY[type];
                    if (key) {
                        drawerDraft[key] = (drawerDraft[key] || []).filter((v) => Number(v) !== id);
                        renderSelectorChips(type);
                        renderSelectorDropdown(type);
                    }
                    return;
                }

                const expandBtn = event.target.closest('.js-toggle-chip-expand');
                if (expandBtn) {
                    const type = expandBtn.getAttribute('data-type');
                    if (selectorState[type]) {
                        selectorState[type].expanded = !selectorState[type].expanded;
                        renderSelectorChips(type);
                    }
                    return;
                }

                // Close dropdowns when clicking outside their selector container
                SELECTOR_TYPES.forEach((type) => {
                    const section = drawerEl.querySelector(`[data-selector-type="${type}"]`);
                    if (section && !section.contains(event.target) && selectorState[type].open) {
                        selectorState[type].open = false;
                        renderSelectorDropdown(type);
                    }
                });
            });

            drawerEl.addEventListener('change', (event) => {
                const cb = event.target.closest('.js-selector-option-cb');
                if (!cb) return;
                const type = cb.getAttribute('data-type');
                const id = Number(cb.getAttribute('data-id') || 0);
                const label = cb.getAttribute('data-label') || `#${id}`;
                const key = SELECTOR_ID_KEY[type];
                if (!key || id <= 0) return;

                labelStore[type][id] = { label, missing: false };
                const current = drawerDraft[key] || [];
                if (cb.checked) {
                    if (!current.includes(id)) {
                        drawerDraft[key] = [...current, id];
                    }
                } else {
                    drawerDraft[key] = current.filter((v) => Number(v) !== id);
                }
                renderSelectorChips(type);
            });

            // Table actions, Out-of-range quick nav & Retry button
            tableBody.addEventListener('click', async (event) => {
                const retryBtn = event.target.closest('.js-retry-load');
                if (retryBtn) {
                    await loadRows({ showLoading: true, historyMode: pendingHistoryMode });
                    return;
                }

                const goToPageBtn = event.target.closest('.js-go-to-page');
                if (goToPageBtn) {
                    const target = Number(goToPageBtn.getAttribute('data-page') || 1);
                    if (target >= 1) {
                        page = target;
                        await loadRows({ showLoading: true, historyMode: 'push' });
                    }
                    return;
                }

                const reprintButton = event.target.closest('.js-reprint-transaction');
                if (reprintButton) {
                    const id = Number(reprintButton.getAttribute('data-id') || 0);
                    if (id <= 0) return;
                    window.open(`${transactionsBaseUrl}/${id}/receipt/reprint`, '_blank');
                    return;
                }

                const loadButton = event.target.closest('.js-load-transaction');
                if (loadButton) {
                    const id = Number(loadButton.getAttribute('data-id') || 0);
                    if (id <= 0) return;
                    loadButton.disabled = true;
                    try {
                        await jsonRequest(`${transactionsBaseUrl}/${id}/load`, 'POST', {
                            acknowledge_lifecycle_warning: false,
                        });
                        window.location.href = @json(route('pos.sell'));
                    } catch (error) {
                        const helper = window.BundleLifecycleWarning;
                        if (!helper || typeof helper.resolveLifecycleWarning !== 'function' || typeof helper.buildLifecycleWarningModalHtml !== 'function') {
                            setStatus('Gagal memverifikasi status paket produk: modul peringatan tidak tersedia.', 'danger');
                            return;
                        }
                        const warningData = helper.resolveLifecycleWarning(error);
                        if (warningData && Array.isArray(warningData.items) && warningData.items.length > 0) {
                            const modalHtml = helper.buildLifecycleWarningModalHtml(
                                warningData,
                                'Terdapat perubahan status pada paket produk dalam transaksi ini.',
                                'Apakah Anda ingin melanjutkan memuat dengan komposisi yang tersimpan?'
                            );
                            const result = await Swal.fire({
                                icon: 'warning',
                                title: 'Peringatan Status Paket',
                                html: modalHtml,
                                showCancelButton: true,
                                confirmButtonText: 'Lanjutkan Muat',
                                cancelButtonText: 'Batal',
                            });
                            if (result.isConfirmed) {
                                try {
                                    await jsonRequest(`${transactionsBaseUrl}/${id}/load`, 'POST', {
                                        acknowledge_lifecycle_warning: true,
                                    });
                                    window.location.href = @json(route('pos.sell'));
                                    return;
                                } catch (ackError) {
                                    setStatus(ackError.message || 'Gagal memuat transaksi.', 'danger');
                                }
                            }
                        } else {
                            setStatus(error.message || 'Gagal memuat transaksi.', 'danger');
                        }
                    } finally {
                        loadButton.disabled = false;
                    }
                    return;
                }

                const resetButton = event.target.closest('.js-reset-transaction');
                if (resetButton) {
                    const id = Number(resetButton.getAttribute('data-id') || 0);
                    if (id <= 0 || resetButton.disabled) return;

                    const result = await Swal.fire({
                        title: 'Kembalikan ke Draf?',
                        text: 'Gunakan hanya jika keranjang yang memuat transaksi ini sudah ditinggalkan. Perubahan yang belum disimpan pada keranjang tersebut tidak akan ikut tersimpan.',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Kembalikan',
                        cancelButtonText: 'Tutup',
                    });

                    if (!result.isConfirmed) return;

                    resetButton.disabled = true;
                    try {
                        const response = await jsonRequest(`${transactionsBaseUrl}/${id}/reset-to-draft`, 'POST', {});
                        const successMessage = (response && response.message) || 'Transaksi dikembalikan ke draf.';
                        const refreshed = await loadRows({ showLoading: false, historyMode: 'none' });
                        if (refreshed === false) {
                            setStatus(`${successMessage} Namun daftar transaksi gagal dimuat ulang. Silakan klik Coba Lagi.`, 'danger');
                        } else if (refreshed === true) {
                            setStatus(successMessage, 'success');
                        }
                    } catch (error) {
                        setStatus(error.message || 'Gagal mengembalikan transaksi ke draf.', 'danger');
                    } finally {
                        resetButton.disabled = false;
                    }
                    return;
                }

                const cancelButton = event.target.closest('.js-cancel-transaction');
                if (cancelButton) {
                    const id = Number(cancelButton.getAttribute('data-id') || 0);
                    if (id <= 0) return;

                    try {
                        const pendingRequestId = cancelButton.getAttribute('data-approval-pending');
                        const approvalToken = cancelButton.getAttribute('data-approval-token');

                        if (pendingRequestId) {
                            await checkCancelApproval(cancelButton);
                            return;
                        }

                        if (approvalToken) {
                            const decision = await Swal.fire({
                                title: 'Gunakan Persetujuan Pembatalan?',
                                text: 'Pilih Lanjutkan untuk membatalkan transaksi, atau Buang Persetujuan untuk membatalkan permintaan.',
                                icon: 'question',
                                showCancelButton: true,
                                showDenyButton: true,
                                confirmButtonText: 'Lanjutkan',
                                denyButtonText: 'Buang Persetujuan',
                                cancelButtonText: 'Tutup',
                            });

                            if (decision.isDenied) {
                                await discardCancelApproval(cancelButton);
                                return;
                            }
                            if (!decision.isConfirmed) return;
                        } else {
                            const result = await Swal.fire({
                                title: 'Batalkan Transaksi?',
                                text: 'Pembatalan draft adalah aksi destruktif dan mungkin memerlukan persetujuan supervisor.',
                                icon: 'warning',
                                showCancelButton: true,
                                confirmButtonColor: '#d33',
                                confirmButtonText: 'Lanjutkan',
                                cancelButtonText: 'Tutup',
                            });
                            if (!result.isConfirmed) return;
                        }

                        cancelButton.disabled = true;
                        await jsonRequest(`${transactionsBaseUrl}/${id}/cancel`, 'POST', approvalToken ? {
                            approval_token: approvalToken,
                        } : {});

                        await loadRows({ showLoading: false, historyMode: 'none' });
                        setStatus('Transaksi berhasil dibatalkan.', 'success');
                    } catch (error) {
                        if ((error.message || '') === 'APPROVAL_REQUIRED') {
                            await requestCancelApproval(cancelButton, id);
                        } else {
                            setStatus(error.message || 'Gagal membatalkan transaksi.', 'danger');
                        }
                    } finally {
                        cancelButton.disabled = false;
                    }
                }
            });

            // Pagination uses committedRequest (ignores draft edits in inputs)
            prevButton.addEventListener('click', async () => {
                if (!pagination) return;
                const currentPage = Number(pagination.current_page || 1);
                const lastPage = Math.max(1, Number(pagination.last_page || 1));
                if (currentPage <= 1) return;
                page = currentPage > lastPage ? lastPage : currentPage - 1;
                await loadRows({ showLoading: true, historyMode: 'push' });
            });

            nextButton.addEventListener('click', async () => {
                if (!pagination || Number(pagination.current_page || 1) >= Number(pagination.last_page || 1)) return;
                page = Number(pagination.current_page) + 1;
                await loadRows({ showLoading: true, historyMode: 'push' });
            });

            pageNumbersEl.addEventListener('click', async (event) => {
                const btn = event.target.closest('.js-page-number');
                if (!btn || btn.disabled) return;
                const target = Number(btn.getAttribute('data-page') || 0);
                if (target < 1 || target === Number(pagination?.current_page || 0)) return;
                page = target;
                await loadRows({ showLoading: true, historyMode: 'push' });
            });

            const submitPageJump = async () => {
                clearPageJumpError();
                const total = Number(pagination?.total || 0);
                const lastPage = Math.max(1, Number(pagination?.last_page || 1));
                if (total <= 0) {
                    showPageJumpError('Tidak ada halaman untuk dituju.');
                    return;
                }
                const raw = (pageJumpInput.value || '').trim();
                if (raw === '' || !/^\d+$/.test(raw)) {
                    showPageJumpError(`Masukkan nomor halaman antara 1 sampai ${lastPage}.`);
                    return;
                }
                const target = Number(raw);
                if (!Number.isInteger(target) || target < 1 || target > lastPage) {
                    showPageJumpError(`Halaman harus antara 1 sampai ${lastPage}.`);
                    return;
                }
                pageJumpInput.value = '';
                page = target;
                await loadRows({ showLoading: true, historyMode: 'push' });
            };

            pageJumpButton.addEventListener('click', submitPageJump);
            pageJumpInput.addEventListener('keydown', async (event) => {
                if (event.key !== 'Enter') return;
                event.preventDefault();
                await submitPageJump();
            });

            perPageSelect.addEventListener('change', async () => {
                const nextPerPage = normalizePerPage(perPageSelect.value);
                if (nextPerPage === perPage) return;
                perPage = nextPerPage;
                page = 1;
                pageJumpInput.value = '';
                clearPageJumpError();
                await loadRows({ showLoading: true, historyMode: 'push' });
            });

            // Browser Back/Forward restoration
            window.addEventListener('popstate', async () => {
                pendingHistoryMode = 'none';
                clearPageJumpError();
                const restored = await parseCriteriaFromUrl();
                committedRequest = restored.criteria;
                page = restored.page;
                perPage = restored.perPage;
                perPageSelect.value = String(perPage);
                syncTopInputsFromCriteria(committedRequest);
                if (drawerOpen) {
                    closeDrawerAndDiscard();
                }
                await loadRows({ showLoading: true, historyMode: 'none' });
            });

            // Initial bootstrap
            perPageSelect.value = String(perPage);
            syncTopInputsFromCriteria(committedRequest);
            dateEnabledCheckbox.checked = Boolean(committedRequest.date_range_enabled);
            syncDateInputsEnabledUI();
            renderAppliedSummary();
            setStatus(defaultStatusMessage, 'muted');

            if (initialBootstrap && initialBootstrap.bootstrap_error) {
                renderErrorState(initialBootstrap.bootstrap_error);
                setStatus(initialBootstrap.bootstrap_error, 'danger');
            } else {
                loadRows();
            }
        })();
    </script>
@endpush
