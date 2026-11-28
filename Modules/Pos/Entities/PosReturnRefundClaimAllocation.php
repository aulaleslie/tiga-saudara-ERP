<?php

namespace Modules\Pos\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\SalesReturn\Entities\SaleReturn;

class PosReturnRefundClaimAllocation extends Model
{
    protected $table = 'pos_return_refund_claim_allocations';

    protected $fillable = [
        'pos_return_refund_claim_id',
        'pos_return_id',
        'sale_return_id',
        'sale_id',
        'owner_setting_id',
        'refund_amount',
        'refund_amount_minor',
        'debt_reduction_amount',
        'debt_reduction_minor',
        'metadata',
    ];

    protected $casts = [
        'refund_amount' => 'decimal:2',
        'refund_amount_minor' => 'integer',
        'debt_reduction_amount' => 'decimal:2',
        'debt_reduction_minor' => 'integer',
        'metadata' => 'array',
    ];

    public function claim(): BelongsTo
    {
        return $this->belongsTo(PosReturnRefundClaim::class, 'pos_return_refund_claim_id');
    }

    public function posReturn(): BelongsTo
    {
        return $this->belongsTo(PosReturn::class, 'pos_return_id');
    }

    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class, 'sale_return_id');
    }

    public function payoutAllocation(): HasOne
    {
        return $this->hasOne(PosReturnRefundPayoutAllocation::class, 'pos_return_refund_claim_allocation_id');
    }
}
