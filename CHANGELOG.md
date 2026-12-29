# Changelog

All notable changes to `adamblansett/laravel-ai-egress-guard` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-12-29

### Added

- Added `.github/workflows/release-verify.yml` to run strict `composer validate`, PHP syntax linting, and PHPUnit across PHP 8.2, 8.3, and 8.4 on published releases and manual dispatch.

### Changed

- Tagged `v0.2.0` release for Packagist version synchronization (no `version` key in `composer.json`).

## [0.1.0] - 2026-12-08

### Added

- `SecretRedactor` service with recursive array/JSON sanitization, Luhn credit card validation, and built-in patterns for PEM private keys, Anthropic keys, OpenAI keys, Stripe keys, GitHub tokens, AWS access keys, Bearer tokens, US SSNs, and email addresses.
- `AiEgressGuard` orchestration service supporting `redact` and `block` enforcement modes, zero-secret metadata audit logging, and event dispatch.
- `AiEgress` Laravel facade (`AdamBlansett\AiEgressGuard\Facades\AiEgress`) and Laravel package auto-discovery alias.
- `TenantBudgetGuard` service enforcing daily and monthly token and USD spend caps in Laravel Cache with per-tenant overrides, configurable model pricing, remaining-budget calculation (`getRemainingBudget`), and full budget status reporting (`getBudgetStatus`).
- `AiEgressMiddleware` for Guzzle and Laravel `Http::withMiddleware(...)` outbound JSON request inspection and sanitization.
- `ai:egress:budget` Artisan command (`php artisan ai:egress:budget {tenant} {--json}`) for inspecting per-tenant token and USD spend against configured caps in table or JSON format.
- Laravel events (`AiSecretRedacted`, `AiEgressBlocked`, `TenantAiBudgetExceeded`) and typed exceptions (`AiEgressBlockedException`, `TenantAiBudgetExceededException`).
- Publishable configuration (`config/ai-egress-guard.php`) and Orchestra Testbench test suite.
