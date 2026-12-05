# Contributing

Thanks for helping. Bug fixes, new gateways (Fonepay is next) and docs improvements are all welcome.

## Setup

```bash
git clone https://github.com/Pra-j/laravel-nepal-pay.git
cd laravel-nepal-pay
composer install
composer test
```

## Before opening a pull request

- `composer test`, `composer analyse` and `vendor/bin/pint --test` pass.
- New behaviour has tests. Anything touching verification, amounts or callbacks needs a test for the attack it prevents, not only the happy path.
- Gateway changes link to the gateway's documentation.
- The CHANGELOG has an entry under "Unreleased".

## Rules for payment code

- The gateway's server-to-server response is the only thing that may change a payment's status.
- Amounts are integers in paisa. Never use floats for money.
- Fail closed. Unknown statuses or unexpected responses throw, and the payment stays as it was.
- Never put secrets or full gateway responses in exception messages or logs.

Security problems go through [private reporting](SECURITY.md), not pull requests.
