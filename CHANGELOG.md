# Changelog

All notable changes to this project are documented here. This format is based on
[Keep a Changelog](https://keepachangelog.com/), and the project adheres to
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- **`AcumaticaException::summarize()`** — distils Acumatica's error response body into one
  diagnosable line. Walks `modelState`, per-field `error` properties on a failed contract PUT,
  **nested `innerException` chains** (where HTTP 500s hide the real cause behind a generic
  "Operation failed."), and OAuth `error_description`. Redacts credential-shaped content and
  scrubs invalid UTF-8 before returning. Battle-tested taking a real integration live.
- **`docs/GO_LIVE_TROUBLESHOOTING.md`** — the actual `422`/`500` causes & fixes seen at go-live
  (custom endpoint entity names, customer class existence, AR control accounts, order-numbering
  sequence + document-date range, product-push-as-opt-in).
- **`TRADEMARKS.md`** — Acumatica trademark / non-affiliation notice.

### Changed
- **License: relicensed from MIT to a proprietary MEGZO_tech commercial license** —
  production/commercial use requires a paid license (sold at megzo.biz) and author attribution.
  The package is not published on Packagist; the `0.1.0` MIT draft was never released publicly.
- `AcumaticaClient` now folds `summarize()` into the thrown message on non-2xx responses **and**
  on token-request failures — logged errors name the real reason instead of "failed with HTTP 422".
- `AcumaticaClient::request()` now retries **idempotent GETs** on transient transport/`429`/`5xx`
  failures (bounded, exponential). PUT/POST are never auto-retried (idempotency preserved via
  `findSalesOrder()` dedup).

> A full real-world CodeIgniter 4 reference integration (first order posted live as SalesOrder
> `000010`) is maintained **privately** by MEGZO_tech, not in this public package.

## [0.1.0] - 2026-06-05

Initial public release. 🎉

### Added
- **`AcumaticaClient`** — OAuth2 ROPC REST client with on-disk token caching + transparent refresh:
  - `upsertStockItem()`, `createSalesOrder()`, `upsertCustomer()`
  - `findSalesOrder()` (idempotent order pushes), `getStockItemsModifiedSince()` (reconciliation pulls)
  - `testConnection()`, generic `get()` / `put()` / `delete()`
  - `autoWrap()` / `unwrap()` for Acumatica's `{"field":{"value": …}}` wire format, including detail lines and custom (`Usr-`) fields
- **`Webhook\HmacSigner`** and **`Webhook\HmacVerifier`** — sign and verify HMAC-SHA256 webhook requests (timestamped, replay-bounded, constant-time, multi-key for rotation)
- **`Contracts\ErpConnector`** interface
- PHPUnit tests, runnable examples, and GitHub Actions CI across PHP 8.1–8.4

[0.1.0]: https://github.com/forint573/Acumatica-XRP-PHP-Integrator/releases/tag/v0.1.0
