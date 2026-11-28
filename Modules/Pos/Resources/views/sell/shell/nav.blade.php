                <div class="pos-area pos-area-nav">
                    <div class="card pos-card pos-thin-card">
                        <div class="card-body">
                            <div class="pos-nav-strip">
                                <div class="pos-nav-label">Navigation</div>
                                <div class="pos-nav-actions">
                                    <a href="{{ route('home') }}" class="btn btn-outline-dark">Kembali</a>
                                    @can('pos.kasBon.collect')
                                        <button type="button" id="pos-btn-bayar-kas-bon" class="btn btn-outline-warning font-weight-bold">
                                            <i class="bi bi-wallet2 mr-1"></i> Bayar Kas Bon
                                        </button>
                                    @endcan
                                    @if(auth()->user()->canAny(['pos.returns.payout', 'pos.returns.payout.request']))
                                        <button type="button" id="pos-btn-pembayaran-retur" class="btn btn-outline-success font-weight-bold" data-toggle="modal" data-target="#posReturnCashPayoutModal">
                                            <i class="bi bi-cash-coin mr-1"></i> Pembayaran Retur
                                        </button>
                                    @endif
                                    <div class="dropdown">
                                        <button class="btn btn-secondary dropdown-toggle" type="button" id="pos-nav-menu-dropdown" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                            Menu
                                        </button>
                                        <div class="dropdown-menu dropdown-menu-right" aria-labelledby="pos-nav-menu-dropdown"
                                             data-session-id="{{ $activeSession->id }}"
                                             data-terminal-code="{{ $activeSession->terminal->code ?? '-' }}"
                                             data-terminal-name="{{ $activeSession->terminal->name ?? '-' }}"
                                             data-cashier-name="{{ $activeSession->cashier->name ?? '-' }}"
                                             data-can-view-expected-cash="{{ auth()->user()?->can('pos.sessions.viewExpectedCash') ? '1' : '0' }}">
                                            <button type="button" id="pos-shortcut-reprint" class="dropdown-item" disabled>Reprint</button>
                                            @can('pos.kasBon.collect')
                                                <button type="button" id="pos-menu-bayar-kas-bon" class="dropdown-item">Bayar Kas Bon</button>
                                            @endcan

                                            @can('pos.reports.access')
                                                <a href="{{ route('pos.reports.index') }}" class="dropdown-item">Lap. Sales</a>
                                            @endcan
                                            @can('saleReturns.access')
                                                <a href="{{ route('sale-returns.index') }}" class="dropdown-item">Retur</a>
                                            @endcan

                                            @if(auth()->user()->canAny(['pos.sessions.view', 'pos.reconciliation.access', 'pos.terminals.access']))
                                                <div class="dropdown-divider"></div>
                                            @endif

                                            @can('pos.sessions.view')
                                                <a class="dropdown-item" href="{{ route('pos.sessions.index') }}">Sesi POS</a>
                                            @endcan
                                            @if($posTransactionsEnabled && auth()->user()->can('pos.transactions.view'))
                                                <a class="dropdown-item" href="{{ route('pos.transactions.index') }}">Transaksi POS</a>
                                            @endif
                                            @can('pos.reconciliation.access')
                                                <a class="dropdown-item" href="{{ route('pos.reconciliation.index') }}">Rekonsiliasi</a>
                                            @endcan
                                            @can('pos.terminals.access')
                                                <a class="dropdown-item" href="{{ route('pos.terminals.index') }}">Kelola Terminal</a>
                                            @endcan
                                            @can('pos.supervisor.approval')
                                                <a class="dropdown-item" href="{{ route('pos.supervisor.approval-requests.index') }}">Antrian Persetujuan</a>
                                            @endcan
                                            <div class="dropdown-divider"></div>
                                            @if(auth()->user()->canAny(['pos.sessions.close', 'pos.sessions.close-admin']))
                                                <button type="button" id="pos-close-session-btn" class="dropdown-item">Tutup Sesi</button>
                                            @endif
                                            <button type="button" id="pos-cash-pickup-btn" class="dropdown-item">Pengambilan Kas</button>
                                        </div>
                                    </div>
                                </div>
                                <span id="pos-shell-posting-note" class="pos-nav-note"></span>
                            </div>
                        </div>
                    </div>
                </div>
