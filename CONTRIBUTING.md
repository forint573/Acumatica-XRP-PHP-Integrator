# Contributing

Thanks for your interest in improving the Acumatica XRP PHP Integrator! 🙌
Contributions of all kinds are welcome — bug reports, fixes, new helpers, docs.

## Getting started

```bash
git clone https://github.com/forint573/Acumatica-XRP-PHP-Integrator.git
cd Acumatica-XRP-PHP-Integrator
composer install
composer test
```

## Pull requests

1. Fork the repo and create a branch: `git checkout -b feature/my-improvement`.
2. Keep the library **framework-agnostic** — no dependencies on any specific
   framework or e-commerce platform. Pure PHP + `ext-curl` / `ext-json` only.
3. Add or update tests under `tests/` for anything you change (the HMAC and
   payload helpers are fully unit-testable without a network).
4. Make sure `composer test` is green and code targets **PHP 8.1+**.
5. Open a PR describing the change. CI runs the test suite on PHP 8.1–8.4.

## Scope

This package is the **portable core**: the Acumatica REST client and webhook
signing/verification. Platform-specific glue (controllers, models, admin UIs,
field mapping for a particular shop) belongs in your own application, wired to
the `ErpConnector` interface.

## Reporting issues

Please include: PHP version, a minimal reproduction, and (for API errors) the
HTTP status and the `responseBody` from `AcumaticaException` — with any secrets
redacted.

## Code of conduct

Be kind and constructive. We're all here to build something useful together.
