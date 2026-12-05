<?php

namespace NepalPay;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use NepalPay\Contracts\Gateway;
use NepalPay\Events\PaymentAmountMismatch;
use NepalPay\Events\PaymentCompleted;
use NepalPay\Events\PaymentStatusChanged;
use NepalPay\Exceptions\ConfigurationException;
use NepalPay\Exceptions\GatewayException;
use NepalPay\Gateways\EsewaGateway;
use NepalPay\Gateways\KhaltiGateway;
use NepalPay\Models\Payment;
use Psr\Log\LoggerInterface;
use Throwable;

final class NepalPay
{
    public const GATEWAYS = ['esewa', 'khalti'];

    public function __construct(
        private readonly Repository $config,
        private readonly Factory $http,
        private readonly Dispatcher $events,
        private readonly UrlGenerator $url,
    ) {}

    /**
     * Create a pending payment and get the response that sends the customer
     * to the gateway.
     *
     * @param  int  $amount  Amount in paisa (Rs. 150 = 15000).
     * @param  string|null  $successUrl  Where to send the customer after a confirmed payment.
     *                                   A path, or an absolute URL on an allowed host.
     * @param  string|null  $failureUrl  Where to send the customer otherwise.
     * @param  array<string, mixed>  $meta  Your own data, stored on the payment.
     *
     * @throws GatewayException
     * @throws ConfigurationException
     */
    public function checkout(
        string $gateway,
        int $amount,
        string $description,
        ?Model $payable = null,
        ?string $successUrl = null,
        ?string $failureUrl = null,
        array $meta = [],
    ): Checkout {
        $sandbox = $this->isSandbox();
        $driver = $this->gateway($gateway, $sandbox);

        if ($amount < $driver->minimumAmount()) {
            throw new InvalidArgumentException("The minimum {$gateway} payment is {$driver->minimumAmount()} paisa.");
        }

        if (trim($description) === '' || mb_strlen($description) > 255) {
            throw new InvalidArgumentException('The description must be 1 to 255 characters.');
        }

        if ($payable !== null && ! $payable->exists) {
            throw new InvalidArgumentException('Save the payable model before starting a payment for it.');
        }

        $this->assertSafeRedirect($successUrl);
        $this->assertSafeRedirect($failureUrl);

        $payment = new Payment;
        $payment->forceFill([
            'uuid' => (string) Str::uuid7(),
            'gateway' => $gateway,
            'livemode' => ! $sandbox,
            'amount' => $amount,
            'status' => PaymentStatus::Pending,
            'description' => $description,
            'payable_type' => $payable?->getMorphClass(),
            'payable_id' => $payable?->getKey(),
            'success_url' => $successUrl,
            'failure_url' => $failureUrl,
            'meta' => $meta === [] ? null : $meta,
        ])->save();

        try {
            $checkout = $driver->initiate($payment, $this->callbackUrl($payment, 'return'), $this->callbackUrl($payment, 'cancel'));
        } catch (Throwable $e) {
            $payment->forceFill(['status' => PaymentStatus::Failed])->save();

            throw $e instanceof GatewayException ? $e : new GatewayException('Could not start the payment.', previous: $e);
        }

        if ($checkout->gatewayToken !== null) {
            $payment->forceFill(['gateway_token' => $checkout->gatewayToken])->save();
        }

        return $checkout;
    }

    /**
     * Ask the gateway for the payment's real status and record it.
     *
     * Safe to call any number of times and from concurrent requests: the
     * status change happens under a row lock and its events are dispatched
     * only after the outermost transaction commits.
     *
     * @throws GatewayException
     * @throws ConfigurationException
     */
    public function verify(Payment $payment): Payment
    {
        if ($payment->livemode === $this->isSandbox()) {
            throw new ConfigurationException(sprintf(
                'Payment %s was made in %s mode but NepalPay is in %s mode.',
                $payment->uuid,
                $payment->livemode ? 'live' : 'sandbox',
                $payment->livemode ? 'sandbox' : 'live',
            ));
        }

        // Amount mismatches need a person to look at them; checking again changes nothing.
        if ($payment->amount_mismatch_at !== null) {
            return $payment;
        }

        // The network call happens outside the transaction so no row lock is held while waiting on the gateway.
        $result = $this->gateway($payment->gateway, ! $payment->livemode)->verify($payment);

        try {
            $fresh = $this->record($payment, $result);
        } catch (UniqueConstraintViolationException $e) {
            throw new GatewayException('The gateway transaction is already attached to another payment.', previous: $e);
        }

        $payment->setRawAttributes($fresh->getAttributes(), true);

        return $payment;
    }

    /**
     * Dispatch PaymentCompleted and record that it was delivered.
     *
     * If a listener throws, the payment is not marked as delivered and the
     * reconcile command dispatches the event again later. Delivery is
     * therefore at least once: make your listener idempotent.
     */
    public function deliverCompletion(Payment $payment): void
    {
        if (! $payment->isPaid() || $payment->completion_dispatched_at !== null) {
            return;
        }

        $this->events->dispatch(new PaymentCompleted($payment));

        $now = now();
        Payment::query()->whereKey($payment->getKey())->whereNull('completion_dispatched_at')->update(['completion_dispatched_at' => $now]);
        $payment->forceFill(['completion_dispatched_at' => $now])->syncOriginalAttribute('completion_dispatched_at');
    }

    /**
     * Take a payment out of automatic processing because the gateway reports
     * a different amount. verify() and reconcile leave it alone from then on.
     */
    public function flagAmountMismatch(Payment $payment, ?int $reportedAmount): void
    {
        $flagged = Payment::query()
            ->whereKey($payment->getKey())
            ->whereNull('amount_mismatch_at')
            ->update(['amount_mismatch_at' => now()]);

        $payment->refresh();

        if ($flagged === 1) {
            $this->alertAmountMismatch($payment, $reportedAmount);
        }
    }

    private function alertAmountMismatch(Payment $payment, ?int $reportedAmount): void
    {
        $this->log()->critical('Gateway reported a different amount than requested; payment needs manual review.', [
            'payment' => $payment->uuid,
            'gateway' => $payment->gateway,
            'expected' => $payment->amount,
            'reported' => $reportedAmount,
        ]);

        $this->events->dispatch(new PaymentAmountMismatch($payment, $reportedAmount));
    }

    /**
     * Apply a verification result under a row lock.
     */
    private function record(Payment $payment, Verification $result): Payment
    {
        $connection = $payment->getConnection();

        return $connection->transaction(function () use ($payment, $result, $connection) {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            $events = [];
            $mismatch = false;

            $locked->forceFill([
                'verified_at' => now(),
                'gateway_response' => $result->raw,
            ]);

            if ($result->status === PaymentStatus::Completed && $result->amount !== $locked->amount) {
                $mismatch = $locked->amount_mismatch_at === null;
                $locked->amount_mismatch_at ??= now();
            } elseif ($from->canTransitionTo($result->status)) {
                $locked->status = $result->status;
                $locked->gateway_transaction_id ??= $result->transactionId;

                if ($result->status === PaymentStatus::Completed) {
                    $locked->completed_at = now();
                }

                $events[] = new PaymentStatusChanged($locked, $from);
            }

            $locked->save();

            // Runs after the outermost transaction commits, and never if it rolls back,
            // so an app calling verify() inside its own transaction cannot get duplicate events.
            $connection->afterCommit(function () use ($locked, $events, $from, $result, $mismatch) {
                if ($mismatch) {
                    $this->alertAmountMismatch($locked, $result->amount);

                    return;
                }

                // PaymentCompleted goes first: it is the event that must not be lost.
                if ($locked->isPaid() && ! $from->isPaid()) {
                    $this->deliverCompletion($locked);
                }

                foreach ($events as $event) {
                    $this->events->dispatch($event);
                }
            });

            return $locked;
        });
    }

    /**
     * Where the customer goes after the callback: the payment's own success
     * or failure URL, else the configured default, with ?payment={uuid}.
     */
    public function redirectUrl(Payment $payment): string
    {
        $target = $payment->isPaid()
            ? ($payment->success_url ?? (string) $this->config->get('nepal-pay.redirects.success', '/'))
            : ($payment->failure_url ?? (string) $this->config->get('nepal-pay.redirects.failure', '/'));

        if (str_starts_with($target, '/') && ! str_starts_with($target, '//')) {
            $target = rtrim((string) $this->config->get('app.url'), '/').$target;
        }

        $parts = explode('#', $target, 2);
        $base = $parts[0];
        $fragment = $parts[1] ?? null;
        $base .= (str_contains($base, '?') ? '&' : '?').'payment='.$payment->uuid;

        return $fragment === null ? $base : $base.'#'.$fragment;
    }

    public function gateway(string $name, ?bool $sandbox = null): Gateway
    {
        $sandbox ??= $this->isSandbox();
        $config = (array) $this->config->get("nepal-pay.gateways.{$name}", []);
        $httpOptions = [
            'timeout' => max(1, (int) $this->config->get('nepal-pay.http.timeout', 15)),
            'retries' => max(0, (int) $this->config->get('nepal-pay.http.retries', 2)),
        ];

        return match ($name) {
            'esewa' => new EsewaGateway($config, $this->http, $sandbox, $httpOptions, (int) $this->config->get('nepal-pay.pending_expiry_minutes', 60)),
            'khalti' => new KhaltiGateway($config, $this->http, $sandbox, $httpOptions),
            default => throw new InvalidArgumentException("Unsupported gateway [{$name}]. Use one of: ".implode(', ', self::GATEWAYS).'.'),
        };
    }

    /**
     * @throws ConfigurationException
     */
    public function isSandbox(): bool
    {
        $sandbox = (bool) $this->config->get('nepal-pay.sandbox', false);

        if ($sandbox && $this->config->get('app.env') === 'production' && ! $this->config->get('nepal-pay.allow_sandbox_in_production')) {
            throw new ConfigurationException('NepalPay is in sandbox mode while APP_ENV is production. Set NEPAL_PAY_SANDBOX=false.');
        }

        return $sandbox;
    }

    public function log(): LoggerInterface
    {
        return Log::channel($this->config->get('nepal-pay.log_channel'));
    }

    private function callbackUrl(Payment $payment, string $outcome): string
    {
        // Built from APP_URL, never the request's Host header, so a spoofed
        // Host cannot send the customer (and the gateway's reply) elsewhere.
        return rtrim((string) $this->config->get('app.url'), '/').$this->url->route('nepal-pay.callback', [
            'gateway' => $payment->gateway,
            'payment' => $payment->uuid,
            'outcome' => $outcome,
        ], false);
    }

    /**
     * Allow a path on this site, or an absolute http(s) URL on APP_URL's
     * host or an allowed host. Anything else could turn the callback route
     * into an open redirect.
     */
    private function assertSafeRedirect(?string $url): void
    {
        if ($url === null) {
            return;
        }

        if (preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            throw new InvalidArgumentException('Redirect URLs cannot contain whitespace, control characters or backslashes.');
        }

        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        $allowed = array_map('strtolower', array_filter([
            parse_url((string) $this->config->get('app.url'), PHP_URL_HOST),
            ...(array) $this->config->get('nepal-pay.redirects.allowed_hosts', []),
        ]));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || ! in_array($host, $allowed, true)) {
            throw new InvalidArgumentException("Redirect URL [{$url}] is not on an allowed host. Add the host to nepal-pay.redirects.allowed_hosts.");
        }
    }
}
