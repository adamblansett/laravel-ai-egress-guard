# laravel-ai-egress-guard

Outbound AI/LLM egress guard for Laravel applications. Automatically detects and redacts (or blocks) secrets, PII, and Luhn-validated payment cards before prompts leave your app, enforces per-tenant daily and monthly token/USD budget caps in Laravel Cache, and plugs straight into `Http::withMiddleware(...)` or Guzzle stacks.

> **Important AI Egress Disclaimer (No Guarantee of Complete Redaction):**
> `laravel-ai-egress-guard` is an automated outbound LLM egress guard for Laravel provided **"as is"**, without warranty of any kind, under the MIT License. Redaction rules and budget caps **do not guarantee complete PII/secret detection, regulatory compliance, or production readiness**; validate egress policies and provider data-handling terms independently before production use.
> **AI & Automated Output Notice:** AI models and automated tools can make mistakes—outputs may be inaccurate, incomplete, outdated, or hallucinated and do not constitute financial, investment, accounting, tax, legal, or other professional advice. Always verify results independently with a qualified professional before acting or relying on them.
> **No Liability (Use at Your Own Risk):** Neither the author nor any contributors shall be held liable for any direct, indirect, incidental, consequential, financial, or other damages, losses, penalties, or decisions arising from the use of or reliance on this software or its outputs.

## Features

- **Secret & PII Redaction (`SecretRedactor`)**: Detects and scrubs emails, US SSNs, Luhn-validated credit cards (leaving non-Luhn numeric IDs intact), AWS keys (`AKIA...`), OpenAI (`sk-...`), Anthropic (`sk-ant-...`), Stripe (`sk_live_...`), GitHub (`ghp_...`), Bearer tokens, and PEM private keys across recursive arrays and JSON payloads.
- **Redact or Block Mode (`AiEgressGuard`)**: Run in `redact` mode to sanitize outbound payloads transparently, or `block` mode to abort with `AiEgressBlockedException` when sensitive data is detected.
- **Per-Tenant Token & USD Budget Caps (`TenantBudgetGuard`)**: Tracks daily and monthly token and USD spend per tenant in Laravel Cache with configurable model pricing and per-tenant overrides.
- **Zero-Secret Logging & Laravel Events**: Dispatches `AiSecretRedacted`, `AiEgressBlocked`, and `TenantAiBudgetExceeded`, and logs sanitized metadata only (rule names and counts, never raw secret values).
- **Laravel HTTP Client & Guzzle Middleware (`AiEgressMiddleware`)**: Intercepts outbound JSON request bodies via `Http::withMiddleware(...)` before any request hits the wire.
- **Facade & Artisan CLI (`AiEgress`, `ai:egress:budget`)**: Ergonomic `AiEgress` Laravel facade for direct payload inspection and `php artisan ai:egress:budget` for inspecting per-tenant spend and remaining caps in table or JSON output.

## Installation

```bash
composer require adamblansett/laravel-ai-egress-guard
```

Publish the configuration file:

```bash
php artisan vendor:publish --tag=ai-egress-guard-config
```

## Configuration

`config/ai-egress-guard.php`:

- `mode`: `'redact'` (default) or `'block'`
- `patterns`: Ordered map of regex rules for secrets and PII
- `budget`: Daily/monthly token & USD defaults plus per-tenant overrides under `budget.tenants`
- `pricing`: Per-model USD rates (`input_per_1m`, `output_per_1m`)
- `log_channel`: Optional dedicated Laravel log channel for sanitized audit metadata
- `tenant_header`: Request header used by `AiEgressMiddleware` to resolve tenant IDs (`X-Tenant-ID` by default)

## Usage

### With Laravel `Http::withMiddleware`

```php
use AdamBlansett\AiEgressGuard\Http\AiEgressMiddleware;
use Illuminate\Support\Facades\Http;

$response = Http::withMiddleware(app(AiEgressMiddleware::class))
    ->withHeaders(['X-Tenant-ID' => 'tenant-acme'])
    ->withToken(config('services.openai.key'))
    ->post('https://api.openai.com/v1/chat/completions', [
        'model' => 'gpt-4o-mini',
        'messages' => [
            ['role' => 'user', 'content' => 'Email john@example.com with key sk-proj-abcdefghijklmnopqrstuvwxyz1234'],
        ],
    ]);
```

You can also bind a tenant explicitly or resolve it dynamically:

```php
$middleware = app(AiEgressMiddleware::class)
    ->withTenantId('tenant-acme');

// Or dynamically per request:
$middleware = app(AiEgressMiddleware::class)
    ->withTenantResolver(fn ($request, $options) => auth()->user()?->tenant_id ?? 'default');
```

### Using the `AiEgress` Facade

The package registers the `AiEgress` facade (auto-discovered via `composer.json`):

```php
use AdamBlansett\AiEgressGuard\Facades\AiEgress;

$mode = AiEgress::mode(); // 'redact' or 'block'

$result = AiEgress::inspectAndSanitize(
    tenantId: 'tenant-acme',
    model: 'gpt-4o',
    payload: [
        'messages' => [
            ['role' => 'user', 'content' => 'My SSN is 123-45-6789'],
        ],
    ],
    estimatedInputTokens: 250,
);

// $result->payload['messages'][0]['content'] === 'My SSN is [REDACTED:ssn]'
// $result->redactionCount === 1
// $result->matchedRules === ['ssn']
```

### Direct Service Orchestration

```php
use AdamBlansett\AiEgressGuard\Services\AiEgressGuard;

$result = app(AiEgressGuard::class)->inspectAndSanitize(
    tenantId: 'tenant-acme',
    model: 'gpt-4o',
    payload: [
        'messages' => [
            ['role' => 'user', 'content' => 'My SSN is 123-45-6789'],
        ],
    ],
    estimatedInputTokens: 250,
);
```

### Inspecting Tenant Budgets via Artisan

Check a tenant's current daily and monthly token/USD spend against configured limits:

```bash
php artisan ai:egress:budget tenant-acme
```

Example table output:

```text
AI Egress Budget Status for tenant "tenant-acme" (UTC 2026-12-08)
+----------------+--------+-----------+-----------+-------------+--------+
| Metric         | Used   | Limit     | Remaining | Utilization | Status |
+----------------+--------+-----------+-----------+-------------+--------+
| Daily Tokens   | 1,200  | 250,000   | 248,800   | 0.48%       | OK     |
| Monthly Tokens | 42,500 | 5,000,000 | 4,957,500 | 0.85%       | OK     |
| Daily USD      | $0.003 | $25.00    | $24.997   | 0.01%       | OK     |
| Monthly USD    | $0.106 | $500.00   | $499.894  | 0.02%       | OK     |
+----------------+--------+-----------+-----------+-------------+--------+
```

For scripts, CI checks, or monitoring integrations, pass `--json`:

```bash
php artisan ai:egress:budget tenant-acme --json
```

## Events

Listen to egress guard events in your `EventServiceProvider` or with `Event::listen`:

- `AdamBlansett\AiEgressGuard\Events\AiSecretRedacted` — fired when one or more patterns are redacted in `redact` mode (`$tenantId`, `$model`, `$redactionCount`, `$matchedRules`, `$ruleCounts`).
- `AdamBlansett\AiEgressGuard\Events\AiEgressBlocked` — fired before `AiEgressBlockedException` is thrown in `block` mode (`$tenantId`, `$model`, `$reason`, `$matchedRules`, `$redactionCount`).
- `AdamBlansett\AiEgressGuard\Events\TenantAiBudgetExceeded` — fired before `TenantAiBudgetExceededException` is thrown when a daily/monthly token or USD cap is exceeded (`$tenantId`, `$model`, `$period`, `$metric`, `$currentUsage`, `$projectedUsage`, `$limit`).

## Related Packages

- [ai-stream-guard](https://github.com/adamblansett/ai-stream-guard) — Streaming LLM output validation, SSE chunk guarding, and structured JSON repair.
- [llm-eval-toolkit](https://github.com/adamblansett/llm-eval-toolkit) — Deterministic & rubric-based evaluation harness for LLM prompts and regressions.
- [ai-app-production-auditor](https://github.com/adamblansett/ai-app-production-auditor) — Production-readiness auditing for AI-powered applications.

## License

MIT License. Copyright (c) 2026 Adam Blansett. See [LICENSE](LICENSE).
