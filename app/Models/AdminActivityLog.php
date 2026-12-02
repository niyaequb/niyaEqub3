<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a back-office user did in the admin website. Written by
 * App\Support\Audit\ActivityLogger and never changed afterwards.
 */
class AdminActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'user_name',
        'user_phone',
        'role',
        'action',
        'event',
        'subject_type',
        'subject_id',
        'subject_label',
        'description',
        'changes',
        'amount',
        'ip',
        'user_agent',
        'url',
        'method',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    /** Label and badge colour for each action. */
    public const ACTIONS = [
        'created' => ['Created', 'success'],
        'updated' => ['Updated', 'info'],
        'deleted' => ['Deleted', 'danger'],
        'approved' => ['Approved', 'success'],
        'rejected' => ['Rejected', 'danger'],
        'banned' => ['Banned', 'danger'],
        'unbanned' => ['Ban lifted', 'warning'],
        'feedback' => ['Feedback / call', 'primary'],
        'login' => ['Signed in', 'gray'],
        'logout' => ['Signed out', 'gray'],
        'login_failed' => ['Failed sign-in', 'danger'],
        'exported' => ['Exported', 'warning'],
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actionLabel(): string
    {
        return self::ACTIONS[$this->action][0] ?? ucfirst((string) $this->action);
    }

    public function actionColor(): string
    {
        return self::ACTIONS[$this->action][1] ?? 'gray';
    }

    /** "EqubPayment" → "Equb payment". */
    public function subjectTypeLabel(): string
    {
        if (blank($this->subject_type)) {
            return '—';
        }

        $base = class_basename($this->subject_type);

        return ucfirst(strtolower(trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $base))));
    }
}
