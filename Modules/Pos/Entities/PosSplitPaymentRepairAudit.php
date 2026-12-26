<?php

namespace Modules\Pos\Entities;

use App\Models\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Setting\Entities\Setting;

class PosSplitPaymentRepairAudit extends BaseModel
{
    public const STATUS_APPLIED = 'APPLIED';

    public const FINGERPRINT_VERSION = 'v1';

    public const INVALIDATION_SOURCE = 'POS_SPLIT_PAYMENT_REPAIR';

    protected bool $uppercaseAllText = false;

    protected $table = 'pos_split_payment_repair_audits';

    protected $fillable = [
        'setting_id',
        'pos_transaction_id',
        'pos_checkout_id',
        'actor_id',
        'reason',
        'status',
        'fingerprint_version',
        'evidence_fingerprint',
        'affected_sale_ids',
        'invalidated_payment_ids',
        'retained_payment_ids',
        'evidence_payload',
        'before_values',
        'after_values',
    ];

    protected $casts = [
        'affected_sale_ids' => 'array',
        'invalidated_payment_ids' => 'array',
        'retained_payment_ids' => 'array',
        'evidence_payload' => 'array',
        'before_values' => 'array',
        'after_values' => 'array',
    ];

    public function setting(): BelongsTo
    {
        return $this->belongsTo(Setting::class, 'setting_id');
    }

    public function posTransaction(): BelongsTo
    {
        return $this->belongsTo(PosTransaction::class, 'pos_transaction_id');
    }

    public function posCheckout(): BelongsTo
    {
        return $this->belongsTo(PosCheckout::class, 'pos_checkout_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
