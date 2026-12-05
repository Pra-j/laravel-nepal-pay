<?php

namespace NepalPay\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use NepalPay\Exceptions\AmountMismatchException;
use NepalPay\Exceptions\InvalidCallbackException;
use NepalPay\Exceptions\NepalPayException;
use NepalPay\Models\Payment;
use NepalPay\NepalPay;
use NepalPay\PaymentStatus;
use Throwable;

/**
 * The customer lands here from the gateway. Nothing in the request is
 * trusted: it is only checked for belonging to the payment, and the
 * status comes from a server-to-server lookup.
 */
final class CallbackController
{
    public function __invoke(Request $request, NepalPay $nepalPay, string $gateway, string $payment, string $outcome): RedirectResponse
    {
        $model = Payment::query()
            ->where('uuid', $payment)
            ->where('gateway', $gateway)
            ->firstOrFail();

        try {
            $nepalPay->gateway($gateway, ! $model->livemode)->validateCallback($model, $request);
        } catch (AmountMismatchException $e) {
            $nepalPay->flagAmountMismatch($model, $e->reportedAmount);

            abort(400, 'Invalid payment callback.');
        } catch (InvalidCallbackException $e) {
            $nepalPay->log()->warning('Rejected a payment callback.', [
                'payment' => $model->uuid,
                'gateway' => $gateway,
                'reason' => $e->getMessage(),
                'ip' => $request->ip(),
            ]);

            abort(400, 'Invalid payment callback.');
        }

        if (! in_array($model->status, [PaymentStatus::Completed, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded], true)) {
            try {
                $model = $nepalPay->verify($model);
            } catch (NepalPayException $e) {
                // The payment stays as it was. The reconcile command will retry it.
                $nepalPay->log()->warning('Could not verify a payment during its callback.', [
                    'payment' => $model->uuid,
                    'gateway' => $gateway,
                    'reason' => $e->getMessage(),
                ]);
            } catch (Throwable $e) {
                // An app listener failed after the status was committed. The customer
                // still gets redirected; reconcile redelivers PaymentCompleted.
                report($e);
                $model->refresh();
            }
        }

        return redirect()->to($nepalPay->redirectUrl($model));
    }
}
