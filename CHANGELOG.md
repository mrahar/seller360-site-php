# Changelog

All notable changes to this library are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/), and versions follow
[Semantic Versioning](https://semver.org/).

## [0.2.0] - 2026-12-20

### Added

- Product content requests (`send_content`): `Client::listProductCommands()`
  and `Client::postProductCommandResult()` for the new contract operations
  `listSiteProductCommands` and `postSiteProductCommandResult`.
- `Site` callback `onProductContent($rows)` and `Site::runProductCommand()`:
  under `lock('product_command:<id>')` it posts `done` (key
  `pcmd-result-<id>`) or, on `Refusal`, `refused` (key `pcmd-refused-<id>`);
  `command_closed` counts as success.
- `ContentLimitError`, thrown before sending an answer over 100 products or
  500 variants (the API does not allow splitting one).
- `recover()` answers pending product commands (there is no webhook for them)
  and reports `productCommands` in its counts.
- `declare()` accepts `content`; `spec/site.yaml` updated to the new contract.
- Draft products made on request (`create_product`): `declare()` accepts
  `product_command`; `Site` callback `onCreateProduct($payload, $command)`,
  which must be idempotent per command, returns `['product' => ['group',
  'url'], 'rows' => [['key', 'id']]]` or throws `Refusal`.
  `runProductCommand()` dispatches by `action` (unknown actions are skipped)
  and posts with the same keys (`pcmd-result-<id>`, `pcmd-refused-<id>`);
  `recover()` runs both actions when their callbacks are set.
  `Client::postProductCommandResult()` also takes the `['product' => ...,
  'rows' => ...]` answer as its third argument.

## [0.1.1] - 2026-12-19

### Fixed

- Recovery no longer skips a lost stock notice: only `recover()` moves
  `last_notice` (to each notice it read and applied in order); a notice
  applied from a webhook leaves it alone.
- An order command whose callback succeeded but whose report failed no longer
  calls `onOrderCommand` again: `command_done:<id>` is stored under
  `lock('command:<id>')` after the callback, and a retry only finishes the
  reports with the same keys (`cmd-result-<status>-<id>` for the result).
- Site locks commit what they recorded even when a later step fails, so
  `PdoStore` no longer rolls back an applied version or a finished command
  callback.
- `FileStore` no longer truncates the state file before writing: the state is
  written to a temporary file, synced and renamed over it under a separate
  lock file, so a crash or a failed encode keeps the previous state.
- `PdoStore::lock()` rolls the transaction back when `COMMIT` fails, so the
  connection is not left inside an open transaction; a nested lock on another
  key also locks that key's row on MySQL, MariaDB and PostgreSQL.
- `handleWebhook()` checks for a duplicate, dispatches and marks the event
  seen under `lock('event:<id>')`, so two deliveries of the same event at once
  dispatch it only once.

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
