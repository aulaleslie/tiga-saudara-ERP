<?php

namespace Modules\Pos\Entities;

use App\Models\BaseModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosSupervisorOtpState extends BaseModel
{
    protected $table = 'pos_supervisor_otp_states';

    protected $fillable = [
        'supervisor_id',
        'enrollment_fingerprint',
        'last_accepted_step',
        'last_accepted_at',
    ];

    protected array $uppercaseExcept = ['enrollment_fingerprint'];

    protected $casts = [
        'supervisor_id' => 'integer',
        'last_accepted_step' => 'integer',
        'last_accepted_at' => 'datetime',
    ];

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }
}
