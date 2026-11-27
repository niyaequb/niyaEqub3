<?php

namespace App\Services\Equb;

use App\Enums\EqubMembershipStatus;
use App\Models\EqubLeaveRequest;
use App\Models\EqubMembership;
use App\Models\EqubTermination;
use App\Services\EqubMembershipService;
use App\Services\FcmService;
use App\Services\SmsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Leaving an Equb.
 *
 *   Nothing paid yet     leaves straight away (EqubMembershipService::leaveEqub).
 *   Paid, not won        a leave request is opened and waits for an admin. On
 *                        approval the member gets back what they paid, less
 *                        the company fee (5% by default). Until then they are
 *                        out of the draw and are not asked to pay.
 *   Won                  cannot leave. The pot belongs to everyone still
 *                        waiting for their turn.
 */
class EqubLeaveService
{
    public function __construct(
        protected EqubMembershipService $memberships,
    ) {}

    /**
     * @return array{success: bool, pending?: bool, message: string, request?: EqubLeaveRequest}
     */
    public function request(EqubMembership $membership, ?string $reason = null): array
    {
        // Nothing paid: the old instant path, unchanged.
        if ($membership->canExit()) {
            $result = $this->memberships->leaveEqub($membership);

            return [
                'success' => (bool) $result['success'],
                'pending' => false,
                'message' => (string) $result['message'],
            ];
        }

        try {
            return DB::transaction(function () use ($membership, $reason): array {
                /** @var EqubMembership|null $fresh */
                $fresh = EqubMembership::whereKey($membership->getKey())->lockForUpdate()->first();

                if (! $fresh) {
                    return ['success' => false, 'message' => 'That membership no longer exists.'];
                }

                if ($blocked = $fresh->leaveRequestBlockReason()) {
                    return ['success' => false, 'message' => $blocked];
                }

                $preview = $fresh->leavePreview();

                $request = EqubLeaveRequest::create([
                    'equb_membership_id' => $fresh->id,
                    'member_id' => $fresh->payerMemberId(),
                    'equb_group_id' => $fresh->equb_group_id,
                    'status' => EqubLeaveRequest::STATUS_PENDING,
                    'reason' => $reason !== null ? mb_substr(trim($reason), 0, 1000) : null,
                    'paid_amount' => $preview['paid_amount'],
                    'fee_percent' => $preview['fee_percent'],
                    'fee_amount' => $preview['fee_amount'],
                    'refund_amount' => $preview['refund_amount'],
                ]);

                $fresh->forceFill(['termination_requested_at' => now()])->save();

                return [
                    'success' => true,
                    'pending' => true,
                    'request' => $request,
                    'message' => 'Your request to leave has been sent. You will get '
                        .number_format($preview['refund_amount'], 2).' ETB back once an admin approves it.',
                ];
            });
        } catch (\Throwable $e) {
            Log::error("Leave request failed for membership {$membership->id}: ".$e->getMessage());

            return ['success' => false, 'message' => 'Could not send your request. Please try again.'];
        }
    }

    /** @return array{success: bool, message: string} */
    public function approve(EqubLeaveRequest $request, ?int $adminId, ?string $note = null, ?string $refundReference = null): array
    {
        try {
            $ok = DB::transaction(function () use ($request, $adminId, $note, $refundReference): bool {
                /** @var EqubLeaveRequest|null $fresh */
                $fresh = EqubLeaveRequest::whereKey($request->getKey())->lockForUpdate()->first();

                if (! $fresh || ! $fresh->isPending()) {
                    return false;
                }

                $membership = EqubMembership::whereKey($fresh->equb_membership_id)->lockForUpdate()->first();

                // A draw may have landed on them while the request waited.
                if (! $membership || $membership->hasReceivedPayout()) {
                    $fresh->update([
                        'status' => EqubLeaveRequest::STATUS_REJECTED,
                        'reviewed_by' => $adminId,
                        'reviewed_at' => now(),
                        'admin_note' => 'Closed automatically: this place has already won.',
                    ]);

                    return false;
                }

                $fresh->update([
                    'status' => EqubLeaveRequest::STATUS_APPROVED,
                    'reviewed_by' => $adminId,
                    'reviewed_at' => now(),
                    'admin_note' => $note,
                    'refund_reference' => $refundReference,
                    'refunded_at' => $refundReference ? now() : null,
                ]);

                EqubTermination::create([
                    'equb_membership_id' => $membership->id,
                    'member_id' => $membership->payerMemberId(),
                    'terminated_by' => $adminId,
                    'reason' => 'member_request',
                    'note' => trim('Leave request #'.$fresh->id.' approved. Refund '
                        .number_format((float) $fresh->refund_amount, 2).' ETB after '
                        .rtrim(rtrim(number_format((float) $fresh->fee_percent, 2), '0'), '.').'% fee. '.($note ?? '')),
                    'arrears_at_termination' => 0,
                    'paid_at_termination' => $fresh->paid_amount,
                    'days_unpaid' => 0,
                    'had_won' => false,
                ]);

                // Kept, not deleted: the payments it made are real money and
                // the refund has to be traceable to them.
                $membership->update(['status' => EqubMembershipStatus::Cancelled]);

                $group = $membership->equbGroup;
                if ($group && $group->current_members_count > 0) {
                    $group->decrement('current_members_count');
                }

                return true;
            });
        } catch (\Throwable $e) {
            Log::error("Approving leave request {$request->id} failed: ".$e->getMessage());

            return ['success' => false, 'message' => 'Could not approve: '.$e->getMessage()];
        }

        if (! $ok) {
            return ['success' => false, 'message' => 'This request is no longer pending, or the place has already won.'];
        }

        $request->refresh();
        $this->notify($request, true);

        return ['success' => true, 'message' => 'Leave request approved.'];
    }

    /** @return array{success: bool, message: string} */
    public function reject(EqubLeaveRequest $request, ?int $adminId, ?string $note = null): array
    {
        $updated = EqubLeaveRequest::whereKey($request->getKey())
            ->where('status', EqubLeaveRequest::STATUS_PENDING)
            ->update([
                'status' => EqubLeaveRequest::STATUS_REJECTED,
                'reviewed_by' => $adminId,
                'reviewed_at' => now(),
                'admin_note' => $note,
                'updated_at' => now(),
            ]);

        if (! $updated) {
            return ['success' => false, 'message' => 'This request is no longer pending.'];
        }

        EqubMembership::whereKey($request->equb_membership_id)->update(['termination_requested_at' => null]);

        $request->refresh();
        $this->notify($request, false);

        return ['success' => true, 'message' => 'Leave request rejected.'];
    }

    protected function notify(EqubLeaveRequest $request, bool $approved): void
    {
        $membership = $request->membership()->with(['equbGroup', 'member.user', 'sponsor.user'])->first();
        $user = $membership?->payerUser();
        $groupName = $membership?->equbGroup?->name ?? 'your Equb';

        if (! $user) {
            return;
        }

        $refund = number_format((float) $request->refund_amount, 2);
        $title = $approved ? 'Leave request approved' : 'Leave request not approved';
        $body = $approved
            ? "You have left {$groupName}. {$refund} ETB will be refunded to you (after the company fee)."
            : "Your request to leave {$groupName} was not approved.".($request->admin_note ? ' '.$request->admin_note : '').' You can continue paying as usual.';

        try {
            app(FcmService::class)->sendToUser($user->id, [
                'type' => $approved ? 'equb_leave_approved' : 'equb_leave_rejected',
                'equb_membership_id' => (string) $request->equb_membership_id,
                'equb_group_id' => (string) $request->equb_group_id,
            ], $title, $body);
        } catch (\Throwable $e) {
            Log::warning('Leave notification (push) failed: '.$e->getMessage());
        }

        if ($user->phone) {
            try {
                app(SmsService::class)->sendSms($user->phone, $body);
            } catch (\Throwable $e) {
                Log::warning('Leave notification (SMS) failed: '.$e->getMessage());
            }
        }
    }
}
