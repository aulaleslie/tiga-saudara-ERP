<?php

namespace Modules\Pos\Entities;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PosReturnRefundClaim extends Model
{
    public const POLICY_DEFERRED_CASH_PAYOUT_V1 = 'deferred_cash_payout_v1';

    public const STATUS_UNPAID = 'unpaid';
    public const STATUS_PAID = 'paid';
    public const STATUS_INVALIDATED = 'invalidated';

    protected $table = 'pos_return_refund_claims';

    protected $fillable = [
        'pos_return_id',
        'setting_id',
        'amount',
        'amount_minor',
        'debt_reduction_amount',
        'debt_reduction_minor',
        'policy_version',
        'version',
        'status',
        'approved_by',
        'approved_at',
        'paid_at',
        'metadata',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_minor' => 'integer',
        'debt_reduction_amount' => 'decimal:2',
        'debt_reduction_minor' => 'integer',
        'version' => 'integer',
        'approved_at' => 'datetime',
        'paid_at' => 'datetime',
        'metadata' => 'array',
    ];

    public static function toMinorUnits(float|int|string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function fromMinorUnits(int $minorUnits): float
    {
        return round($minorUnits / 100, 2);
    }

    public function posReturn(): BelongsTo
    {
        return $this->belongsTo(PosReturn::class, 'pos_return_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PosReturnRefundClaimAllocation::class, 'pos_return_refund_claim_id');
    }

    public function payout(): HasOne
    {
        return $this->hasOne(PosReturnRefundPayout::class, 'pos_return_refund_claim_id');
    }

    public function isUnpaid(): bool
    {
        return $this->status === self::STATUS_UNPAID;
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function allocationsSumMinor(): int
    {
        $allocations = $this->relationLoaded('allocations')
            ? $this->allocations
            : $this->allocations()->get();

        return (int) $allocations->sum('refund_amount_minor');
    }

    public function allocationsMatchClaimTotal(): bool
    {
        return $this->allocationsSumMinor() === (int) $this->amount_minor;
    }
}
