<?php

namespace Modules\Pos\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\SalesReturn\Entities\SaleReturn;
use Modules\SalesReturn\Entities\SaleReturnPayment;

class PosReturnRefundPayoutAllocation extends Model
{
    protected $table = 'pos_return_refund_payout_allocations';

    protected $fillable = [
        'pos_return_refund_payout_id',
        'pos_return_refund_claim_allocation_id',
        'sale_return_id',
        'sale_return_payment_id',
        'owner_setting_id',
        'amount',
        'amount_minor',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_minor' => 'integer',
    ];

    public function payout(): BelongsTo
    {
        return $this->belongsTo(PosReturnRefundPayout::class, 'pos_return_refund_payout_id');
    }

    public function claimAllocation(): BelongsTo
    {
        return $this->belongsTo(PosReturnRefundClaimAllocation::class, 'pos_return_refund_claim_allocation_id');
    }

    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class, 'sale_return_id');
    }

    public function saleReturnPayment(): BelongsTo
    {
        return $this->belongsTo(SaleReturnPayment::class, 'sale_return_payment_id');
    }
}
