<?php

namespace Modules\Sale\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Sale\Entities\Sale;
use Modules\Sale\Entities\SalePayment;
use Modules\Sale\Services\GlobalSalePaymentService;
use Modules\Sale\Services\SaleSerialDisplayResolver;
use Modules\Sale\DataTables\SalePaymentsDataTable;
use Modules\Setting\Entities\PaymentMethod;

class GlobalSalePaymentController extends Controller
{
    /**
     * 3.1 Index: List all eligible sales globally across settings
     * 3.2 Protected by salePayments.global.access
     */
    public function index()
    {
        abort_if(Gate::denies('salePayments.global.access'), 403);

        return view('sale::global-payments.index');
    }

    /**
     * 3.4 Show: Dedicated cross-setting read-only detail
     * Renders the canonical sale detail template with globalMode context
     */
    public function show($sale_id, SalePaymentsDataTable $dataTable)
    {
        abort_if(Gate::denies('salePayments.global.access'), 403);

        $sale = Sale::globalPaymentEligible()
            ->whereNull('archived_at')
            ->findOrFail($sale_id);

        $sale->load([
            'saleDetails.bundleItems',
            'bundleItems', // Standalone bundle items
            'saleDetails.tax',
            'saleDispatches.details',
            'saleDispatches.details.product',
            'saleDispatches.details.location',
            'salePayments.paymentMethod',
            'reportingDateAudits.actor',
            'dueDateAudits.actor',
        ]);

        $customer = \Modules\People\Entities\Customer::findOrFail($sale->customer_id);
        $dispatches = $sale->saleDispatches;

        app(\Modules\Sale\Services\SaleSerialDisplayResolver::class)->annotateDispatchesForSale($sale);

        // Load sale's actual setting for company presentation
        $setting = $sale->tenantSetting;
        $detailActions = app(\Modules\Sale\Support\SaleDetailActionResolver::class)->resolve(auth()->user(), $sale, 'global_payment');

        return $dataTable
            ->with(['sale_id' => $sale->id, 'globalMode' => true])
            ->render('sale::show', [
                'sale' => $sale,
                'customer' => $customer,
                'dispatches' => $dispatches,
                'globalMode' => true,
                'detailContext' => 'global_payment',
                'setting' => $setting,
                'detailActions' => $detailActions,
            ]);
    }

    /**
     * 3.5 History: Adapt the sale-payment history view for global routing
     * Payment-only actions while preserving normal history behavior
     */
    public function history($sale_id, SalePaymentsDataTable $dataTable)
    {
        abort_if(Gate::denies('salePayments.global.access'), 403);

        $sale = Sale::globalPaymentEligible()
            ->whereNull('archived_at')
            ->findOrFail($sale_id);

        return $dataTable->with([
            'sale_id' => $sale_id,
            'globalMode' => true
        ])->render('sale::global-payments.history', compact('sale'));
    }

    /**
     * 3.3 Create: Show allocation form with eligible candidates
     * Candidate loading across all settings for exact customer and approved-up eligibility
     */
    public function create($sale_id)
    {
        abort_if(Gate::denies('salePayments.global.access') || Gate::denies('salePayments.create'), 403);

        $startingSale = Sale::globalPaymentEligible()
            ->whereNull('archived_at')
            ->with(['customer', 'tenantSetting'])
            ->findOrFail($sale_id);

        // Enforce starting-sale eligibility: must have positive live due amount (payable)
        if ($startingSale->live_due_amount <= 0) {
            toast('Penjualan ini tidak memiliki saldo tagihan yang positif.', 'error');
            return redirect()->route('sales.global-payments.index');
        }

        // Load all candidates with same customer, global-payment-eligible status, positive live due (payable)
        $candidates = Sale::where('customer_id', $startingSale->customer_id)
            ->globalPaymentEligible()
            ->whereNull('archived_at')
            ->whereLiveDueAmountGreaterThan(0)
            ->with(['customer', 'tenantSetting', 'posCheckout.transactions', 'checkoutSale.checkout.transactions'])
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [(int) $startingSale->id])
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($candidates->isEmpty()) {
            toast('Tidak ada penjualan yang memenuhi syarat untuk pembayaran.', 'error');
            return redirect()->route('sales.global-payments.index');
        }

        $paymentMethods = PaymentMethod::all();

        return view('sale::global-payments.create', compact('startingSale', 'candidates', 'paymentMethods'));
    }

    /**
     * 3.2 Store: Submit atomic global payment
     * Protected by salePayments.global.access + salePayments.create
     * Uses idempotency middleware for mutations
     */
    public function store(Request $request, $sale_id, GlobalSalePaymentService $service)
    {
        abort_if(Gate::denies('salePayments.global.access') || Gate::denies('salePayments.create'), 403);

        $startingSale = Sale::globalPaymentEligible()
            ->whereNull('archived_at')
            ->findOrFail($sale_id);

        // Enforce starting-sale eligibility: must have positive live due amount
        if ($startingSale->live_due_amount <= 0) {
            throw ValidationException::withMessages([
                'sale_id' => 'Penjualan ini tidak memiliki saldo tagihan yang positif.',
            ]);
        }

        $request->validate([
            'reference' => 'required|string|max:255',
            'date' => 'required|date',
            'payment_method_id' => 'required|integer|exists:payment_methods,id',
            'note' => 'nullable|string|max:1000',
            'attachment' => 'nullable|string',
            'allocations' => 'required|array',
            'allocations.*' => 'numeric|min:0',
        ]);

        $attachmentPath = null;
        if ($request->attachment) {
            $basename = basename($request->attachment);
            $attachmentPath = \Illuminate\Support\Facades\Storage::path('temp/dropzone/' . $basename);
        }

        try {
            $service->storeMultiPayment($startingSale->customer_id, array_merge(
                $request->only(['reference', 'date', 'payment_method_id', 'note', 'allocations']),
                ['attachment' => $attachmentPath]
            ));

            toast('Pembayaran Global berhasil dibuat!', 'success');
            $returnContext = \App\Support\Documents\DetailReturnContext::fromRequest($request);
            $redirectUrl = \App\Support\Documents\DetailReturnContext::resolveRedirectUrl(
                $returnContext,
                'sale',
                route('sales.global-payments.index')
            );
            return redirect()->to($redirectUrl);
        } finally {
            // Always clean up temp file after transaction completes (success or failure)
            if ($attachmentPath && file_exists($attachmentPath)) {
                @unlink($attachmentPath);
            }
        }
    }

    public function editMonetary($sale_id)
    {
        abort_unless(
            Gate::allows('salePayments.global.access') &&
            Gate::allows('sales.edit') &&
            Gate::allows('sales.dispatched.monetary.edit'),
            403
        );

        $sale = Sale::globalPaymentEligible()
            ->whereNull('archived_at')
            ->findOrFail($sale_id);

        abort_unless($sale->resolveEditMode() === Sale::EDIT_MODE_MONETARY_ONLY, 403);

        $editMode = Sale::EDIT_MODE_MONETARY_ONLY;

        return view('sale::edit', [
            'sale' => $sale,
            'editMode' => $editMode,
            'globalMode' => true,
        ]);
    }

    public function updateDateAdjustment(Request $request, $sale_id)
    {
        abort_if(Gate::denies('salePayments.global.access'), 403);

        $sale = Sale::globalPaymentEligible()
            ->whereNull('archived_at')
            ->findOrFail($sale_id);

        $validated = $request->validate([
            'reporting_action' => 'sometimes|string|in:keep,set,clear',
            'reporting_date' => 'nullable|date',
            'due_date_action' => 'sometimes|string|in:keep,set',
            'due_date' => 'nullable|date',
            'reason' => 'required|string|min:1|max:255',
        ]);

        $command = \App\DTOs\DateAdjustmentCommand::fromArray($validated);

        try {
            $result = app(\App\Services\DocumentDateAdjustmentService::class)->adjustDates(
                $sale,
                $command,
                auth()->user(),
                authorize: true,
                isGlobal: true
            );

            return response()->json([
                'success' => true,
                'message' => 'Penyesuaian tanggal berhasil disimpan',
                'effective_date' => $result->document->effective_date,
                'due_date' => $result->document->due_date,
                'reporting_audit' => $result->reportingAudit,
                'due_date_audit' => $result->dueDateAudit,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
