<?php

namespace Modules\Pos\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Modules\Pos\Services\PosReturnLookupService;
use Modules\Pos\Services\PosReturnSubmissionService;
use Modules\Pos\Services\PosReturnLifecycleService;
use Modules\Pos\Services\PosReturnApprovalPreviewPlannerService;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnLine;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PosReturnController extends Controller
{
    protected $lookupService;
    protected $submissionService;
    protected $lifecycleService;
    protected $snapshotService;
    protected $approvalPreviewPlanner;

    public function __construct(
        PosReturnLookupService $lookupService,
        PosReturnSubmissionService $submissionService,
        PosReturnLifecycleService $lifecycleService,
        \Modules\Pos\Services\PosReturnSnapshotService $snapshotService,
        PosReturnApprovalPreviewPlannerService $approvalPreviewPlanner
    ) {
        $this->lookupService = $lookupService;
        $this->submissionService = $submissionService;
        $this->lifecycleService = $lifecycleService;
        $this->snapshotService = $snapshotService;
        $this->approvalPreviewPlanner = $approvalPreviewPlanner;
    }

    public function index()
    {
        return view('pos::returns.index');
    }

    public function create()
    {
        return view('pos::returns.create');
    }

    public function lookup(Request $request)
    {
        $identifier = $request->get('identifier');
        $result = $this->lookupService->lookup($identifier);
        
        if ($result) {
            $result['snapshot'] = $this->snapshotService->build($result['pos_transaction_id']);
            return response()->json([
                'success' => true,
                'data' => $result
            ]);
        }
        
        return response()->json([
            'success' => false,
            'message' => 'Transaksi tidak ditemukan atau belum diposting.'
        ], 404);
    }

    public function store(Request $request)
    {
        abort_if(Gate::denies('pos.returns.create'), 403);
        
        $posReturn = $this->submissionService->store($request->all());
        
        toast('Retur POS berhasil disimpan.', 'success');
        
        return redirect()->route('pos.returns.show', $posReturn->id);
    }

    public function show(PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.view'), 403);
        
        $return->load([
            'lines.product',
            'lines.returnedSerial',
            'lines.replacementSerial',
            'lines.saleReturn',
            'lines.saleReturnDetail.saleReturn',
            'posTransaction',
            'posCheckout',
            'approvedBy',
            'rejectedBy',
            'receivedBy',
            'settledBy',
            'saleReturns.location',
            'saleReturns.saleReturnDetails.product',
        ]);

        $detailView = $this->buildReadonlyDetailView($return);
        
        return view('pos::returns.show', compact('return', 'detailView'));
    }

    public function edit(PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.edit'), 403);
        
        if (!$return->isRevisionEditable()) {
            abort(403, 'Hanya retur draft atau ditolak yang dapat diubah.');
        }
        
        return view('pos::returns.edit', compact('return'));
    }

    public function update(Request $request, PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.edit'), 403);
        
        if (!$return->isRevisionEditable()) {
            abort(403, 'Hanya retur draft atau ditolak yang dapat diubah.');
        }
        
        // Update logic will be implemented in submission service or here
        // For now, redirect to index or back
        return redirect()->route('pos.returns.index');
    }

    public function destroy(Request $request, PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.delete'), 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'delete_reason' => ['nullable', 'string', 'max:1000'],
        ]);
        
        if ($return->isHardDeletable()) {
            DB::transaction(function () use ($return) {
                $return->lines()->forceDelete();
                $return->forceDelete();
            });

            app(\App\Services\Notification\DocumentNotificationService::class)->resolveApproval($return);
            app(\App\Services\Notification\DocumentNotificationService::class)->resolveRevision($return);

            toast('Retur POS draft berhasil dihapus permanen.', 'success');
        } elseif ($return->isRejectedSoftDeletable()) {
            $reason = $data['delete_reason'] ?? $data['reason'] ?? null;

            DB::transaction(function () use ($return, $reason) {
                $return->forceFill([
                    'deleted_by' => Auth::id(),
                    'delete_reason' => $reason,
                    'updated_by' => Auth::id(),
                ])->save();

                $return->delete();
            });

            app(\App\Services\Notification\DocumentNotificationService::class)->resolveApproval($return);
            app(\App\Services\Notification\DocumentNotificationService::class)->resolveRevision($return);

            toast('Retur POS ditolak berhasil dihapus.', 'success');
        } else {
            abort(403, 'Retur POS pada status ini tidak dapat dihapus.');
        }
        
        return redirect()->route('pos.returns.index');
    }

    public function submitDraft(PosReturn $return)
    {
        $this->authorizeDraftAuthoring();

        try {
            $this->submissionService->submitDraftForApproval($return);

            app(\App\Services\Notification\DocumentNotificationService::class)->notifyApprovalNeeded($return, $return->reference ?? 'Retur POS', $return->setting_id);

            toast('Retur POS draft berhasil diajukan untuk persetujuan.', 'success');
        } catch (\Throwable $throwable) {
            report($throwable);
            toast($throwable->getMessage(), 'error');
        }

        return redirect()->route('pos.returns.index');
    }

    public function approvalPreview(PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.approve'), 403);

        if (! $this->isApprovalPreviewable($return)) {
            toast('Preview persetujuan hanya tersedia untuk retur POS yang masih menunggu persetujuan.', 'error');

            return redirect()->route('pos.returns.show', $return);
        }

        $return->load([
            'lines.product',
            'lines.returnedSerial',
            'lines.replacementSerial',
            'lines.saleReturn',
            'lines.saleReturnDetail.saleReturn',
            'posTransaction',
            'posCheckout',
            'saleReturns.location',
            'saleReturns.saleReturnDetails.product',
        ]);

        $detailView = $this->buildReadonlyDetailView($return);
        $previewPlan = $this->approvalPreviewPlanner->plan($return);

        return view('pos::returns.approval-preview', compact('return', 'detailView', 'previewPlan'));
    }

    public function approve(Request $request, PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.approve'), 403);

        if (! $this->isApprovalPreviewable($return)) {
            toast('Persetujuan final hanya tersedia untuk retur POS yang masih menunggu persetujuan.', 'error');

            return redirect()->route('pos.returns.show', $return);
        }

        $previewPlan = $this->approvalPreviewPlanner->plan($return->fresh());

        if (! empty($previewPlan['blockers'])) {
            toast('Persetujuan final diblokir. Tinjau ulang preview persetujuan terbaru sebelum melanjutkan.', 'error');

            return redirect()->route('pos.returns.approval-preview', $return);
        }

        if (! empty($previewPlan['warnings'])) {
            toast('Persetujuan final tidak dapat dijalankan selama preview masih memiliki peringatan.', 'warning');

            return redirect()->route('pos.returns.approval-preview', $return);
        }

        try {
            $this->lifecycleService->executeApprovalFromPreview($return->id, $request->input('return_option'), $previewPlan);

            app(\App\Services\Notification\DocumentNotificationService::class)->resolveApproval($return);
            app(\App\Services\Notification\DocumentNotificationService::class)->resolveRevision($return);

            toast('Persetujuan final retur POS berhasil dijalankan.', 'success');
        } catch (\Throwable $throwable) {
            report($throwable);
            toast($throwable->getMessage(), 'error');

            return redirect()->route('pos.returns.approval-preview', $return);
        }

        return redirect()->route('pos.returns.show', $return);
    }

    public function reject(Request $request, PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.approve'), 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->lifecycleService->reject($return->id, $data['reason'] ?? null);

            app(\App\Services\Notification\DocumentNotificationService::class)->resolveApproval($return);
            app(\App\Services\Notification\DocumentNotificationService::class)->notifyRevisionNeeded($return, $return->reference ?? 'Retur POS', $return->setting_id, $data['reason'] ?? '');

            toast('Retur POS berhasil ditolak.', 'warning');
        } catch (\Throwable $throwable) {
            report($throwable);
            toast($throwable->getMessage(), 'error');
        }

        return back();
    }

    public function acceptMonetaryReview(Request $request, PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.approve') && Gate::denies('pos.returns.edit'), 403);

        try {
            $this->lifecycleService->acceptRenewedMonetaryReview($return->id, Auth::id());
            toast('Peninjauan ulang nilai moneter berhasil diterima.', 'success');
        } catch (\Throwable $throwable) {
            report($throwable);
            toast($throwable->getMessage(), 'error');
        }

        return redirect()->route('pos.returns.approval-preview', $return);
    }

    public function receive(PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.receive'), 403);

        try {
            $this->lifecycleService->receive($return->id);
            toast('Retur POS berhasil diterima.', 'success');
        } catch (\Throwable $throwable) {
            report($throwable);
            toast($throwable->getMessage(), 'error');
        }

        return back();
    }

    public function settle(PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.settle'), 403);

        if ($return->refundClaim()->exists()) {
            toast('Retur POS ini harus dibayarkan melalui menu Pembayaran Retur di POS.', 'error');
            return back();
        }

        if ($return->return_option !== PosReturn::OPTION_CASH_RETURN) {
            toast('Penyelesaian tunai hanya tersedia untuk retur dengan opsi kembali uang.', 'error');
            return back();
        }

        try {
            $this->lifecycleService->settlePaymentReturn($return->id);
            toast('Retur POS berhasil diselesaikan dengan pengembalian tunai.', 'success');
        } catch (\Throwable $throwable) {
            report($throwable);
            toast($throwable->getMessage(), 'error');
        }

        return back();
    }

    public function dispatch(PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.dispatch'), 403);

        if ($return->return_option !== PosReturn::OPTION_PRODUCT_REPLACEMENT) {
            toast('Pengiriman pengganti hanya tersedia untuk retur dengan opsi ganti produk.', 'error');
            return back();
        }

        try {
            $this->lifecycleService->dispatchReplacement($return->id);
            toast('Pengiriman pengganti berhasil diproses.', 'success');
        } catch (\Throwable $throwable) {
            report($throwable);
            toast($throwable->getMessage(), 'error');
        }

        return back();
    }

    public function archive(Request $request, PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.delete'), 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->lifecycleService->archive($return->id, $data['reason'] ?? null);

            app(\App\Services\Notification\DocumentNotificationService::class)->resolveApproval($return);
            app(\App\Services\Notification\DocumentNotificationService::class)->resolveRevision($return);

            toast('Retur POS berhasil diarsipkan.', 'warning');
        } catch (\Throwable $throwable) {
            report($throwable);
            toast($throwable->getMessage(), 'error');
        }

        return back();
    }

    public function cancel(Request $request, PosReturn $return)
    {
        abort_if(Gate::denies('pos.returns.delete'), 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->lifecycleService->cancel($return->id, $data['reason'] ?? null);

            app(\App\Services\Notification\DocumentNotificationService::class)->resolveApproval($return);
            app(\App\Services\Notification\DocumentNotificationService::class)->resolveRevision($return);

            toast('Retur POS berhasil dibatalkan.', 'warning');
        } catch (\Throwable $throwable) {
            report($throwable);
            toast($throwable->getMessage(), 'error');
        }

        return back();
    }

    protected function buildReadonlyDetailView(PosReturn $return): array
    {
        $snapshot = is_array($return->source_snapshot) ? $return->source_snapshot : [];
        $snapshotLines = collect($snapshot['lines'] ?? [])->filter(fn ($line) => is_array($line))->values();
        $snapshotLookup = $snapshotLines->mapWithKeys(fn (array $line) => [$this->buildSnapshotLineKey($line) => $line]);
        $actionableLines = $return->lines->filter(function (PosReturnLine $line) {
            return in_array((string) $line->resolution, [
                PosReturnLine::RESOLUTION_CASH_RETURN,
                PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            ], true);
        })->values();

        return [
            'transaction' => [
                'receipt_number' => $return->receipt_number ?: data_get($snapshot, 'header.receipt_number'),
                'transaction_code' => $return->transaction_code ?: data_get($snapshot, 'header.transaction_code'),
                'customer_name' => $return->customer_name ?: data_get($snapshot, 'header.customer_name') ?: 'Guest',
                'date' => data_get($snapshot, 'header.date'),
                'grand_total' => (float) (data_get($snapshot, 'header.grand_total') ?? 0),
            ],
            'payments' => collect($snapshot['payments'] ?? [])->filter(fn ($payment) => is_array($payment))->values()->all(),
            'linked_sale_returns' => $return->saleReturns
                ->map(function ($saleReturn) {
                    return [
                        'reference' => $saleReturn->reference,
                        'status' => $saleReturn->status,
                        'sale_reference' => $saleReturn->sale_reference,
                        'location_name' => optional($saleReturn->location)->name,
                    ];
                })
                ->values()
                ->all(),
            'groups' => $this->buildReadonlyGroups($actionableLines, $snapshotLookup),
            'actionable_count' => $actionableLines->count(),
            'total_cash_return' => (float) $actionableLines->sum(fn (PosReturnLine $line) => (float) ($line->expected_cash_amount ?? 0)),
            'audit' => [
                'snapshot_hash' => $return->source_snapshot_hash,
                'receipt_number' => $return->receipt_number,
                'transaction_code' => $return->transaction_code,
                'pos_checkout_id' => $return->pos_checkout_id,
                'pos_transaction_id' => $return->pos_transaction_id,
                'source_setting_ids' => $return->lines->pluck('source_setting_id')->filter()->unique()->values()->all(),
                'source_location_ids' => $return->lines->pluck('source_location_id')->filter()->unique()->values()->all(),
                'sale_ids' => $return->lines->pluck('sale_id')->filter()->unique()->values()->all(),
                'sale_detail_ids' => $return->lines->pluck('sale_detail_id')->filter()->unique()->values()->all(),
            ],
            'snapshot_context' => [
                'available' => $snapshotLines->isNotEmpty(),
                'groups' => $this->buildSnapshotContextGroups($snapshotLines, $actionableLines),
            ],
        ];
    }

    protected function authorizeDraftAuthoring(): void
    {
        abort_unless(Gate::allows('pos.returns.create') || Gate::allows('pos.returns.edit'), 403);
    }

    protected function isApprovalPreviewable(PosReturn $return): bool
    {
        return $return->status === PosReturn::STATUS_PENDING_APPROVAL
            && $return->approval_status === PosReturn::APPROVAL_STATUS_PENDING;
    }

    protected function buildReadonlyGroups(Collection $lines, Collection $snapshotLookup): array
    {
        $groups = [];

        foreach ($lines->sortBy([
            ['pos_transaction_line_id', 'asc'],
            ['sale_detail_id', 'asc'],
            ['id', 'asc'],
        ]) as $line) {
            $snapshotLine = $snapshotLookup->get($this->buildReturnLineSnapshotKey($line));
            $groupKey = $line->pos_transaction_line_id ?: ($line->bundle_group_key ?: $line->sale_detail_id ?: $line->id);
            $isTracked = $line->returned_serial_id !== null;

            $scopeLabel = match ($line->bundle_return_scope) {
                PosReturnLine::BUNDLE_RETURN_SCOPE_WHOLE_BUNDLE => 'Seluruh Paket',
                PosReturnLine::BUNDLE_RETURN_SCOPE_PARENT_ONLY => 'Produk Utama Saja',
                default => null,
            };

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'product_name' => $line->product_name,
                    'product_code' => $line->product_code,
                    'unit_price' => (float) $line->unit_price,
                    'is_bundle' => ! empty($line->bundle_group_key)
                        || ! empty(data_get($snapshotLine, 'is_bundle'))
                        || ! empty(data_get($line->line_meta, 'bundle_trace')),
                    'bundle_return_scope' => $line->bundle_return_scope,
                    'bundle_return_scope_label' => $scopeLabel,
                    'is_tracked' => $isTracked,
                    'bundle_trace' => $this->buildBundleTrace($line, $snapshotLine),
                    'serial_rows' => [],
                    'non_serial_rows' => [],
                ];
            } elseif (empty($groups[$groupKey]['bundle_return_scope']) && ! empty($line->bundle_return_scope)) {
                $groups[$groupKey]['bundle_return_scope'] = $line->bundle_return_scope;
                $groups[$groupKey]['bundle_return_scope_label'] = $scopeLabel;
            }

            $execution = $this->buildExecutionLinkage($line);
            $resolution = $this->resolutionMeta((string) $line->resolution);
            $row = [
                'resolution_label' => $resolution['label'],
                'resolution_badge' => $resolution['badge'],
                'bundle_return_scope' => $line->bundle_return_scope,
                'bundle_return_scope_label' => $scopeLabel,
                'quantity' => (float) $line->quantity,
                'cash_amount' => (float) ($line->expected_cash_amount ?? 0),
                'line_total' => (float) $line->line_total,
                'returned_serial' => optional($line->returnedSerial)->serial_number
                    ?: $this->findSnapshotSerialLabel($snapshotLine, $line->returned_serial_id),
                'replacement_serial' => optional($line->replacementSerial)->serial_number,
                'execution_label' => $execution['label'],
                'execution_meta' => $execution['meta'],
                // Corrections/4: surface replacement_reason and execution_mode
                // from line_meta for preview/detail/audit readability.
                'execution_mode' => data_get($line->line_meta, 'execution_mode'),
                'replacement_reason' => data_get($line->line_meta, 'replacement_reason'),
            ];

            if ($isTracked) {
                $groups[$groupKey]['serial_rows'][] = $row;
                continue;
            }

            $groups[$groupKey]['non_serial_rows'][] = $row;
        }

        return array_values($groups);
    }

    protected function buildSnapshotContextGroups(Collection $snapshotLines, Collection $returnLines): array
    {
        $returnedQuantities = $returnLines->groupBy(function (PosReturnLine $line) {
            return $this->buildReturnLineSnapshotKey($line);
        })->map(fn (Collection $group) => (float) $group->sum('quantity'));

        $groups = [];

        foreach ($snapshotLines as $snapshotLine) {
            $groupKey = $snapshotLine['pos_transaction_line_id'] ?? $snapshotLine['sale_detail_id'];

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'product_name' => $snapshotLine['product_name'] ?? '-',
                    'product_code' => $snapshotLine['product_code'] ?? '-',
                    'is_bundle' => ! empty($snapshotLine['is_bundle']),
                    'is_tracked' => ! empty($snapshotLine['is_tracked']),
                    'rows' => [],
                ];
            }

            $snapshotKey = $this->buildSnapshotLineKey($snapshotLine);
            $returnedQuantity = (float) ($returnedQuantities->get($snapshotKey) ?? 0);
            $originalQuantity = (float) ($snapshotLine['original_quantity'] ?? 0);
            $status = $this->snapshotStatusMeta($originalQuantity, $returnedQuantity, ! empty($snapshotLine['is_tracked']));

            $groups[$groupKey]['rows'][] = [
                'serial_label' => $this->findSnapshotSerialLabel($snapshotLine, data_get($snapshotLine, 'serial_number_ids.0')),
                'original_quantity' => $originalQuantity,
                'returned_quantity' => min($originalQuantity, $returnedQuantity),
                'status_label' => $status['label'],
                'status_badge' => $status['badge'],
            ];
        }

        return array_values($groups);
    }

    protected function buildBundleTrace(PosReturnLine $line, ?array $snapshotLine): array
    {
        $bundleTrace = collect(data_get($line->line_meta, 'bundle_trace', []));
        $snapshotBundleItems = collect(data_get($snapshotLine, 'bundle_items', []))->keyBy('product_id');

        if ($bundleTrace->isEmpty()) {
            return $snapshotBundleItems->map(function ($item) {
                return [
                    'product_name' => $item['product_name'] ?? $item['name'] ?? '-',
                    'product_code' => $item['product_code'] ?? null,
                    'quantity_per_bundle' => (float) ($item['quantity'] ?? $item['quantity_per_bundle'] ?? 0),
                    'total_component_quantity' => (float) ($item['quantity'] ?? $item['quantity_per_bundle'] ?? 0),
                ];
            })->values()->all();
        }

        return $bundleTrace->map(function ($trace) use ($snapshotBundleItems) {
            $bundleItem = $snapshotBundleItems->get($trace['product_id'] ?? null, []);

            return [
                'product_name' => $bundleItem['product_name'] ?? $bundleItem['name'] ?? ('Produk #' . ($trace['product_id'] ?? '-')),
                'product_code' => $bundleItem['product_code'] ?? null,
                'quantity_per_bundle' => (float) ($trace['quantity_per_bundle'] ?? 0),
                'total_component_quantity' => (float) ($trace['total_component_quantity'] ?? 0),
            ];
        })->values()->all();
    }

    protected function buildExecutionLinkage(PosReturnLine $line): array
    {
        $saleReturn = optional($line->saleReturnDetail)->saleReturn ?: $line->saleReturn;

        if (! $saleReturn) {
            return [
                'label' => 'Belum dieksekusi ke Sales Return',
                'meta' => null,
            ];
        }

        return [
            'label' => $saleReturn->reference,
            'meta' => trim(implode(' • ', array_filter([
                $saleReturn->status,
                $saleReturn->sale_reference,
                $line->sale_return_detail_id ? 'Detail #' . $line->sale_return_detail_id : null,
            ]))),
        ];
    }

    protected function buildSnapshotLineKey(array $line): string
    {
        if (! empty($line['is_tracked']) && ! empty($line['serial_number_ids'])) {
            $prefix = $line['pos_transaction_line_id'] ?? $line['sale_detail_id'];

            return $prefix . '-' . $line['serial_number_ids'][0];
        }

        return (string) ($line['sale_detail_id'] ?? '');
    }

    protected function buildReturnLineSnapshotKey(PosReturnLine $line): string
    {
        if ($line->returned_serial_id) {
            $prefix = $line->pos_transaction_line_id ?: $line->sale_detail_id;

            return $prefix . '-' . $line->returned_serial_id;
        }

        return (string) $line->sale_detail_id;
    }

    protected function findSnapshotSerialLabel(?array $snapshotLine, ?int $serialId): ?string
    {
        if (! $snapshotLine || ! $serialId) {
            return null;
        }

        foreach ($snapshotLine['serial_numbers'] ?? [] as $serialNumber) {
            if ((int) ($serialNumber['id'] ?? 0) === $serialId) {
                return $serialNumber['serial_number'] ?? null;
            }
        }

        return null;
    }

    protected function resolutionMeta(string $resolution): array
    {
        return match ($resolution) {
            PosReturnLine::RESOLUTION_CASH_RETURN => ['label' => 'Tunai', 'badge' => 'bg-success'],
            PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT => ['label' => 'Ganti Produk', 'badge' => 'bg-info text-dark'],
            default => ['label' => 'Tidak Ada Aksi', 'badge' => 'bg-secondary'],
        };
    }

    protected function snapshotStatusMeta(float $originalQuantity, float $returnedQuantity, bool $isTracked): array
    {
        if ($isTracked) {
            return $returnedQuantity > 0
                ? ['label' => 'Diretur', 'badge' => 'bg-success']
                : ['label' => 'Tidak Diretur', 'badge' => 'bg-secondary'];
        }

        if ($returnedQuantity <= 0) {
            return ['label' => 'Tidak Diretur', 'badge' => 'bg-secondary'];
        }

        if ($returnedQuantity < $originalQuantity) {
            return ['label' => 'Diretur Sebagian', 'badge' => 'bg-warning text-dark'];
        }

        return ['label' => 'Diretur', 'badge' => 'bg-success'];
    }
}
