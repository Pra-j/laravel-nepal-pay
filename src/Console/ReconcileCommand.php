<?php

namespace NepalPay\Console;

use Illuminate\Console\Command;
use NepalPay\Exceptions\NepalPayException;
use NepalPay\Models\Payment;
use NepalPay\NepalPay;
use NepalPay\PaymentStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Customers close the tab, lose signal, or never come back from the
 * gateway, and listeners sometimes fail. Schedule this command so those
 * payments still get settled and PaymentCompleted still gets delivered.
 */
#[AsCommand(name: 'nepal-pay:reconcile')]
final class ReconcileCommand extends Command
{
    protected $signature = 'nepal-pay:reconcile
        {--older-than=10 : Only check payments created at least this many minutes ago}
        {--max-age=2880 : Skip payments created more than this many minutes ago}
        {--limit=100 : Maximum number of payments to check}';

    protected $description = 'Check unsettled payments with their gateway and redeliver missed PaymentCompleted events';

    public function handle(NepalPay $nepalPay): int
    {
        $livemode = ! $nepalPay->isSandbox();
        $limit = (int) $this->option('limit');
        $errors = $this->redeliverCompletions($nepalPay, $livemode, $limit);

        // Expired is included because, for eSewa, it is our own guess after a
        // NOT_FOUND, and a payment completed late must still be picked up.
        $payments = Payment::query()
            ->withStatus(PaymentStatus::Pending, PaymentStatus::Expired)
            ->where('livemode', $livemode)
            ->whereNull('amount_mismatch_at')
            ->where('created_at', '<=', now()->subMinutes((int) $this->option('older-than')))
            ->where('created_at', '>=', now()->subMinutes((int) $this->option('max-age')))
            // Least recently checked first, so payments that never settle cannot starve the rest.
            ->orderByRaw('CASE WHEN verified_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('verified_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $counts = [];

        foreach ($payments as $payment) {
            try {
                $status = $nepalPay->verify($payment)->status->value;
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            } catch (NepalPayException $e) {
                $errors++;
                $nepalPay->log()->warning('Could not reconcile a payment.', [
                    'payment' => $payment->uuid,
                    'gateway' => $payment->gateway,
                    'reason' => $e->getMessage(),
                ]);
            } catch (Throwable $e) {
                $errors++;
                report($e);
            }
        }

        $this->info("Checked {$payments->count()} unsettled payment(s).");

        foreach ($counts as $status => $count) {
            $this->line("  {$status}: {$count}");
        }

        if ($errors > 0) {
            $this->warn("  errors: {$errors} (see the log)");
        }

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Dispatch PaymentCompleted again for completed payments whose listeners
     * failed. Waits five minutes so it does not race the original dispatch.
     */
    private function redeliverCompletions(NepalPay $nepalPay, bool $livemode, int $limit): int
    {
        $errors = 0;

        $payments = Payment::query()
            ->withStatus(PaymentStatus::Completed)
            ->where('livemode', $livemode)
            ->whereNull('completion_dispatched_at')
            ->where('completed_at', '<=', now()->subMinutes(5))
            ->orderBy('completed_at')
            ->limit($limit)
            ->get();

        foreach ($payments as $payment) {
            try {
                $nepalPay->deliverCompletion($payment);
            } catch (Throwable $e) {
                $errors++;
                report($e);
            }
        }

        if ($payments->isNotEmpty()) {
            $this->info("Redelivered PaymentCompleted for {$payments->count()} payment(s).");
        }

        return $errors;
    }
}
