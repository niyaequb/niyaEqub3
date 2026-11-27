<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member asking to leave an Equb they have already paid into.
 *
 * Leaving with nothing paid is instant (EqubMembershipService::leaveEqub).
 * Once money has gone in, an admin has to approve it, because the refund is
 * real money going back out: what they paid, less the company fee.
 *
 * The amounts are frozen on the row when the request is made, so the figure
 * the member was shown in the app is the figure the admin approves.
 */
class EqubLeaveRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'equb_membership_id',
        'member_id',
        'equb_group_id',
        'status',
        'reason',
        'paid_amount',
        'fee_percent',
        'fee_amount',
        'refund_amount',
        'reviewed_by',
        'reviewed_at',
        'admin_note',
        'refunded_at',
        'refund_reference',
    ];

    protected function casts(): array
    {
        return [
            'paid_amount' => 'decimal:2',
            'fee_percent' => 'decimal:2',
            'fee_amount' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'reviewed_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(EqubMembership::class, 'equb_membership_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function equbGroup(): BelongsTo
    {
        return $this->belongsTo(EqubGroup::class, 'equb_group_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /** @return array<string, mixed> What the app shows. */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'paid_amount' => (float) $this->paid_amount,
            'fee_percent' => (float) $this->fee_percent,
            'fee_amount' => (float) $this->fee_amount,
            'refund_amount' => (float) $this->refund_amount,
            'requested_at' => $this->created_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'admin_note' => $this->admin_note,
        ];
    }
}
