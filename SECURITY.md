# Security Policy

## Supported Versions

| Version | Supported          |
| ------- | ------------------ |
| 0.1.x   | :white_check_mark: |

## Security Model & Guarantees

`laravel-ai-egress-guard` is designed as a defense-in-depth egress filter for outbound LLM requests:

- **Zero-secret audit logging**: Metadata logged by `AiEgressGuard` includes only tenant identifiers, model names, matched rule names, and redaction counts — never raw matched payloads or secret values.
- **Fail-closed modes**: Configuring `mode => 'block'` aborts outbound requests with `AiEgressBlockedException` before HTTP dispatch when any configured rule matches.
- **Luhn validation**: Payment card detection validates candidates with the Luhn algorithm by default (`validate_credit_card_luhn => true`) to minimize false positives on numeric identifiers while preserving card scrubbing.

## Reporting a Vulnerability

Please **do not** open a public GitHub issue for security vulnerabilities, redaction bypasses, or budget enforcement bypasses.

Instead, please report security issues privately through GitHub Security Advisories on [adamblansett/laravel-ai-egress-guard](https://github.com/adamblansett/laravel-ai-egress-guard/security/advisories/new).

When reporting, please include:

- Package version and Laravel/PHP version
- A minimal reproduction payload or configuration demonstrating the issue
- Expected vs. actual behavior

We aim to acknowledge reports within 48 hours and coordinate a fix and advisory prior to public disclosure.
