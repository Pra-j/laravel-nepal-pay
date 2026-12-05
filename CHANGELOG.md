# Changelog

All notable changes to this project are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-05

### Added

- eSewa ePay v2: signed checkout form, signed callback verification, status lookup.
- Khalti ePayment (KPG-2): initiation, lookup, statuses sent with HTTP 400.
- `Payment` model with forward-only statuses, row-locked verification and exact amount checks.
- `PaymentCompleted`, `PaymentStatusChanged` and `PaymentAmountMismatch` events.
- Callback routes with rate limiting and open-redirect protection.
- `nepal-pay:reconcile` command for payments whose customers never returned.
- Opt-in tests against the live eSewa and Khalti sandboxes.
- CI job that installs the package into a fresh Laravel app.

### Fixed

- Installation in Laravel 13 apps that use Guzzle 8: the package no longer pins Guzzle itself.

### Security

- Hardening from the first security review: `PaymentCompleted` is redelivered by reconcile if a listener fails; events are dispatched only after the outermost transaction commits; locally expired eSewa payments are reconciled; signed eSewa callbacks must report the stored amount; amount mismatches are flagged once and taken out of automatic processing; reconcile checks least recently verified payments first; sandbox mode is off by default.

[Unreleased]: https://github.com/Pra-j/laravel-nepal-pay/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/Pra-j/laravel-nepal-pay/releases/tag/v0.1.0
