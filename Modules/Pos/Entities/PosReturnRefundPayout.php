<?php

namespace Modules\Pos\Entities;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PosReturnRefundPayout extends Model
{
    public const AUTH_MODE_DIRECT = 'direct';
    public const AUTH_MODE_SUPERVISOR_APPROVAL = 'supervisor_approval';

    protected $table = 'pos_return_refund_payouts';

    protected $fillable = [
        'reference',
        'pos_return_refund_claim_id',
        'pos_return_id',
        'setting_id',
        'pos_session_id',
        'pos_terminal_id',
        'cashier_id',
        'amount',
        'amount_minor',
        'authorization_mode',
        'authorized_by',
        'pos_action_approval_request_id',
        'pos_action_approval_token_id',
        'pos_session_cash_event_id',
        'idempotency_key',
        'paid_at',
        'notes',
        'metadata',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_minor' => 'integer',
        'paid_at' => 'datetime',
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

    public function session(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(PosTerminal::class, 'pos_terminal_id');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }

    public function approvalRequest(): BelongsTo
    {
        return $this->belongsTo(PosActionApprovalRequest::class, 'pos_action_approval_request_id');
    }

    public function approvalToken(): BelongsTo
    {
        return $this->belongsTo(PosActionApprovalToken::class, 'pos_action_approval_token_id');
    }

    public function cashEvent(): BelongsTo
    {
        return $this->belongsTo(PosSessionCashEvent::class, 'pos_session_cash_event_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PosReturnRefundPayoutAllocation::class, 'pos_return_refund_payout_id');
    }
}
