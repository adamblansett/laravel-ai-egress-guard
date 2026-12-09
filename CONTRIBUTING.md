# Contributing to laravel-ai-egress-guard

Thank you for your interest in contributing to `adamblansett/laravel-ai-egress-guard`!

## Getting Started

1. Fork the repository and create a feature branch from `main`.
2. Install dependencies:
   ```bash
   composer install
   ```
3. Run the syntax check and test suite before making changes:
   ```bash
   find src tests config -name '*.php' -print0 | xargs -0 -n1 php -l
   vendor/bin/phpunit --testdox
   ```

## Coding Standards

- Target **PHP 8.2+** with `declare(strict_types=1);` at the top of every PHP file.
- Follow **PSR-12** formatting and include accurate PHPDoc array shapes/generics where helpful for static analysis and IDE support.
- Never log, return, or commit raw secret/PII values in audit metadata or test fixtures (use clearly synthetic dummy patterns such as `sk-proj-...`, `AKIAIOSFODNN7EXAMPLE`, or RFC 2606 domains like `example.com`).

## Submitting Changes

1. Add or update unit and feature tests in `tests/Unit` and `tests/Feature` using Orchestra Testbench.
2. Update `README.md` and `CHANGELOG.md` if your change introduces or alters public APIs, Artisan commands, or configuration keys.
3. Ensure `composer validate --strict`, `php -l`, and `vendor/bin/phpunit` all pass cleanly.
4. Open a pull request with a concise description of the motivation and behavior change.
