# Changelog

All notable changes to this library are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/), and versions follow
[Semantic Versioning](https://semver.org/).

## [0.1.0] - 2026-12-19

### Added

- `Client`: the core client of the site channel API (`/v1/site/`) with bearer
  authentication, automatic `Idempotency-Key` on every write (reused across
  retries), retries with backoff on network errors, 429, 502, 503 and 504
  (`Retry-After` honoured, capped at 60 s), and typed errors (`ApiError`,
  `AuthenticationError`, `RateLimitError`, `ShortError`, `TransportError`).
- One method per operation of `spec/site.yaml` (21 operations).
- `Site`: the integration helper (row sync, availability, holds, payment
  confirmation, shipments, returns, cancellations, webhooks with signature
  check and duplicate detection, versioned stock and price application with
  acknowledgements, order commands, recovery, order history import).
- `Webhook`: `S360-Signature` verification with secret rotation support.
- Stores: `MemoryStore`, `FileStore`, `PdoStore` (MySQL/MariaDB, SQLite,
  PostgreSQL).
- `CurlTransport` and the `Transport` interface; `autoload.php` for hosts
  without Composer.
