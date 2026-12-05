# Security Policy

## Reporting a vulnerability

Please do not open a public issue. Report it privately through [GitHub security advisories](https://github.com/Pra-j/laravel-nepal-pay/security/advisories/new).

Include the affected version, the gateway, and steps to reproduce. Do not include real secret keys or customer data. You should get a reply within 72 hours. Fixes for confirmed issues are released as soon as possible and credited in the advisory unless you prefer otherwise.

## Supported versions

Until 1.0, only the latest release gets security fixes.

## Threat model

The package assumes the customer's browser, every request parameter, and the `Host` header may be controlled by an attacker. It trusts only your database, your configuration, and TLS-protected server-to-server responses from the gateways.

| Attack | Defence |
|---|---|
| Forging a "payment successful" redirect | Callback data never changes a payment. Status comes only from the gateway's status/lookup API. |
| Paying less than the order total | eSewa: the amount is covered by the HMAC on the checkout form (eSewa rejects altered forms), the status check asks about the stored amount, and a signed callback must report that same amount. Khalti: the lookup's `total_amount` must equal the stored amount. All comparisons are exact integer paisa. On a mismatch the payment is flagged, never completed automatically, and `PaymentAmountMismatch` is dispatched once. |
| Replaying another payment's callback | eSewa callbacks must be signed and name this payment's `transaction_uuid` and product code. Khalti callbacks must carry this payment's `pidx`. The status lookup uses only stored identifiers. |
| Reusing one gateway transaction for two orders | Unique index on `(gateway, gateway_transaction_id)`. A second payment cannot claim the same transaction. |
| Double fulfilment from concurrent callbacks | Status changes happen in a transaction under `SELECT ... FOR UPDATE`. Events are dispatched after the outermost transaction commits, and not at all if it rolls back. |
| A failing listener losing a paid order | `PaymentCompleted` is dispatched before other events and recorded in `completion_dispatched_at` only after it succeeds. The reconcile command redelivers it otherwise. |
| eSewa signature forgery | HMAC-SHA256 checked with `hash_equals`. The signed field list must cover `transaction_code`, `status`, `total_amount`, `transaction_uuid`, `product_code` and `signed_field_names`. |
| Open redirect through the callback route | Success and failure URLs are validated at checkout. They must be a local path or an absolute URL on `APP_URL`'s host or `redirects.allowed_hosts`. |
| Host header injection | Callback and redirect URLs are built from `APP_URL`. |
| Paying with test money in production | Sandbox mode is off unless enabled, and throws when `APP_ENV=production`. eSewa test credentials are refused in live mode. Each payment records its mode, and a sandbox payment cannot be verified in live mode. |
| Tampering with a payment row through mass assignment | All `Payment` attributes are guarded. |
| Fake `payment_url` from a compromised or spoofed initiate response | Khalti payment URLs must be `https` on `khalti.com` or a subdomain. |
| Callback flooding | Callback routes are rate limited per IP, and unknown payments return 404 before any outbound request. |
| Secret leakage | Secrets are sent only in request headers or signatures. They never appear in exception messages, logs or stored responses. |
| Downgraded TLS | There is no option to disable certificate verification. |

## What the package does not protect against

- **Trusting the client for the amount.** If you pass an amount from the request to `checkout()`, a customer can choose their own price. Always load it from your database.
- **Non-idempotent listeners.** `PaymentCompleted` is delivered at least once: it is redelivered if a listener failed, and queued listeners can be retried. Make fulfilment idempotent.
- **A customer paying twice.** Two checkouts for one order can both complete. Detect this in your listener and refund.
- **Compromised secrets or servers.** Keep keys in environment variables or a secret manager, and rotate them if they leak.
- **Gateway-side bugs or API changes.** The package fails closed on unknown statuses and malformed responses: the payment stays pending, and the error is thrown or logged.
- **Fulfilment before verification.** Do not mark orders paid in your success page based on the URL. Use the event or check `$payment->isPaid()`.

## Hardening checklist for production

- [ ] `NEPAL_PAY_SANDBOX=false` and real merchant credentials set
- [ ] `APP_URL` is the public https URL of the site
- [ ] Amounts passed to `checkout()` come from the database
- [ ] Fulfilment happens in a `PaymentCompleted` listener and is idempotent
- [ ] `nepal-pay:reconcile` is scheduled
- [ ] Alerts are set up for `PaymentAmountMismatch` and for critical log entries
- [ ] `APP_ENV` is exactly `production` on the live server, so the sandbox guard applies
- [ ] The app's trusted proxies are configured, so rate limiting sees real client IPs
