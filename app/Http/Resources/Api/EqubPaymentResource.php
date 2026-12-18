<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EqubPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'equb_group_name' => $this->membership?->equbGroup?->name,
            'equb_package_name' => $this->membership?->equbGroup?->package?->name,
            'equb_membership_id' => $this->equb_membership_id,
            // Which Equb to open for this payment. Read through the same
            // membership the two name fields above already load.
            'equb_group_id' => $this->membership?->equb_group_id,
            'amount' => $this->amount,
            'payment_date' => $this->payment_date?->toIso8601String(),
            'payment_method' => $this->payment_method?->value,
            'status' => $this->status?->value,
            'reference' => $this->reference,
            // The charge this contribution was settled in, when it was paid
            // together with other places. The app matches a just-made payment
            // by whichever of the two the bank was sent.
            'batch_reference' => $this->batch_reference,
            // 'membership' => new EqubMembershipResource($this->whenLoaded('membership')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            // For the History tab's "tried at" time and "try again in"
            // countdown. Seconds from NOW, not a clock time, so a phone whose
            // clock is wrong still counts down correctly. Only for an attempt
            // that is still pending; null otherwise.
            'retry_in_seconds' => $this->retryInSeconds(),
        ];
    }

    /**
     * How long until a new payment for this date is normally accepted.
     *
     * The same grace period the payment endpoint uses for an attempt the bank
     * answered "not paid" (PAYMENT_RETRY_GRACE_MINUTES, default 2). It is the
     * usual case and costs no call to the bank. If the bank still cannot be
     * reached, Pay may refuse for longer and says how long; the app shows that.
     */
    protected function retryInSeconds(): ?int
    {
        if ($this->status?->value !== 'pending' || ! $this->created_at) {
            return null;
        }

        $minutes = (int) app(\App\Services\EnvService::class)->get('PAYMENT_RETRY_GRACE_MINUTES', '2');
        $grace = max(1, min(120, $minutes)) * 60;
        $age = max(0, now()->getTimestamp() - $this->created_at->getTimestamp());

        return max(0, $grace - $age);
    }
}
