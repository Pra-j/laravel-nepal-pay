<?php

namespace NepalPay\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use NepalPay\PaymentStatus;

/**
 * Every attribute is guarded. Payments are created by NepalPay::checkout()
 * and only NepalPay::verify() changes their status.
 *
 * @property int $id
 * @property string $uuid
 * @property string $gateway
 * @property bool $livemode
 * @property int $amount Amount in paisa.
 * @property PaymentStatus $status
 * @property string $description
 * @property string|null $payable_type
 * @property int|string|null $payable_id
 * @property string|null $gateway_token
 * @property string|null $gateway_transaction_id
 * @property string|null $success_url
 * @property string|null $failure_url
 * @property array<string, mixed>|null $meta
 * @property array<string, mixed>|null $gateway_response
 * @property Carbon|null $verified_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $completion_dispatched_at When PaymentCompleted was delivered to every listener.
 * @property Carbon|null $amount_mismatch_at When the gateway reported a different amount. Needs manual review.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Payment extends Model
{
    protected $table = 'nepal_pay_payments';

    protected $guarded = ['*'];

    protected $hidden = ['gateway_response'];

    protected function casts(): array
    {
        return [
            'livemode' => 'boolean',
            'amount' => 'integer',
            'status' => PaymentStatus::class,
            'meta' => 'array',
            'gateway_response' => 'array',
            'verified_at' => 'datetime',
            'completed_at' => 'datetime',
            'completion_dispatched_at' => 'datetime',
            'amount_mismatch_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function isPaid(): bool
    {
        return $this->status->isPaid();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeForPayable(Builder $query, Model $payable): void
    {
        $query->where('payable_type', $payable->getMorphClass())->where('payable_id', $payable->getKey());
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeWithStatus(Builder $query, PaymentStatus ...$statuses): void
    {
        $query->whereIn('status', array_map(fn (PaymentStatus $s) => $s->value, $statuses));
    }
}
