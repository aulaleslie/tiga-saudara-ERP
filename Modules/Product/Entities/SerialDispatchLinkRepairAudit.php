<?php

namespace Modules\Product\Entities;

use App\Models\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SerialDispatchLinkRepairAudit extends BaseModel
{
    protected $table = 'serial_dispatch_link_repair_audits';

    protected array $uppercaseExcept = [
        'supporting_source_type',
        'actor_identifier',
        'reason',
        'before_snapshot',
        'after_snapshot',
    ];

    protected $fillable = [
        'product_serial_number_id',
        'serial_number',
        'old_dispatch_detail_id',
        'new_dispatch_detail_id',
        'supporting_source_type',
        'supporting_source_id',
        'supporting_history_id',
        'before_snapshot',
        'after_snapshot',
        'actor_id',
        'actor_identifier',
        'reason',
        'repaired_at',
    ];

    protected $casts = [
        'before_snapshot' => 'array',
        'after_snapshot' => 'array',
        'repaired_at' => 'datetime',
    ];

    public function serialNumber(): BelongsTo
    {
        return $this->belongsTo(ProductSerialNumber::class, 'product_serial_number_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
