# Seller 360 site SDK for PHP

<div dir="rtl">

این کتابخانه سایت فروشگاهی شما را از راه کانال سایت به سلر ۳۶۰ وصل می‌کند: موجودی، رزرو سبد خرید، سفارش‌ها، قیمت‌ها و دستورهای سفارش. راهنمای کامل فارسی و توضیح هر مرحله در [docs.seller360.ir/site](https://docs.seller360.ir/site/) آمده است.

</div>

`seller360-site-php` wraps the Seller 360 **site channel API** (`/v1/site/` on
`https://api.seller360.ir`) and does most of the integration work for you:
keys, idempotency, retries, webhook signatures, stock and price versions,
acknowledgements, recovery and order commands. You wire a few callbacks to
your shop; the full low-level API stays available next to them.

- PHP 7.4 or newer, `ext-curl`, `ext-json`. No other dependency.
- Money is always integer **rials**.
- The API contract is in [`spec/site.yaml`](spec/site.yaml).

> **Server-side only.** The site connection key («کلید اتصال سایت») opens
> your panel's stock, holds and orders. Use it only in server code; never put
> it in JavaScript, HTML, a mobile app or anything a browser can download.

## Install

### With Composer (from GitHub)

```json
{
    "repositories": [
        {"type": "vcs", "url": "https://github.com/mrahar/seller360-site-php"}
    ],
    "require": {
        "mrahar/seller360-site": "^0.2"
    }
}
```

```bash
composer update mrahar/seller360-site
```

### Without Composer

Download the repository (for example as a zip from GitHub), put the
`seller360-site-php` folder next to your code, and:

```php
require 'seller360-site-php/autoload.php';
```

## Quick start

```php
use Seller360Site\Client;

$client = new Client(getenv('S360_SITE_KEY'));

$me = $client->me();                               // site, hold settings, observe mode
$client->declare(['price', 'order_command', 'content'], 'IRT'); // what your site applies, and its currency

$client->putRows([
    ['id' => '1201', 'group' => '120', 'title' => 'Sample product', 'sku' => 'PE1', 'active' => true],
]);
```

Client options: `baseUrl` (default `https://api.seller360.ir`), `timeout`
(seconds, default 15), `maxRetries` (default 3), `transport` (any
`Seller360Site\Transport\Transport`).

Every `POST`/`PUT` (except `availability`) sends an `Idempotency-Key`. Pass
your own as the last argument; without one a random key is made once and
reused for each retry of that call. Network errors, timeouts and HTTP 429,
502, 503 and 504 are retried with backoff (0.5 s, 1 s, 2 s; on 429 the
`Retry-After` value, at most 60 s). A 409 with `Retry-After`
(`idempotency_in_progress`: the same key is still running) waits and repeats
the same key; any other 409 is not retried.

### Errors

| Exception | When |
|---|---|
| `Seller360Site\ApiError` | Any error answer. `getCode()` is the code string (`invalid_rows`, ...), `getMessage()` the Persian message as sent, plus `getStatus()`, `getRequestId()`, `getContext()`, `getDetail()`. |
| `Seller360Site\AuthenticationError` | 401 or 403: wrong or revoked key. |
| `Seller360Site\RateLimitError` | 429 after every retry; `getRetryAfter()`. |
| `Seller360Site\ShortError` | A hold was refused (`short`); `getLines()` has each line's status. |
| `Seller360Site\TransportError` | No answer, or not the API's JSON, after every retry. |
| `Seller360Site\SignatureError` | A webhook failed signature verification. |
| `Seller360Site\ContentLimitError` | A product content answer is over 100 products or 500 variants; thrown before sending. |

All of them extend `Seller360Site\Seller360Error`.

## The `Site` helper

```php
use Seller360Site\Client;
use Seller360Site\Refusal;
use Seller360Site\Site;
use Seller360Site\Store\PdoStore;

$site = new Site(new Client(getenv('S360_SITE_KEY')), new PdoStore($pdo), [
    // Required: write the row's sellable stock.
    'onStock' => function (string $row, int $quantity, int $version) {
        updateStock($row, $quantity);
    },
    // Optional: apply a price. Amounts are rials; null clears the field.
    'onPrice' => function (string $row, array $price, int $version) {
        updatePrice(
            $row,
            Site::toSiteCurrency($price['regularPrice'], 'IRT'),
            Site::toSiteCurrency($price['salePrice'], 'IRT'),
            $price['saleFrom'],
            $price['saleTo']
        );
    },
    // Optional: the panel's Shipped («ارسال شد») and Cancel («لغو») commands.
    'onOrderCommand' => function (array $command) {
        // $command = ['command' => 'cmd_…', 'order' => '1001', 'action' => 'ship'|'cancel', 'lines' => [...]|null]
        if (orderIsCancelled($command['order'])) {
            throw new Refusal('این سفارش پیش‌تر در سایت لغو شده است.');
        }
        setOrderStatus($command['order'], $command['action'] === 'ship' ? 'completed' : 'cancelled');
    },
    // Optional: a paid order had a stock shortfall.
    'onOrderShort' => function (array $event) {
        notifySeller($event['order'], $event['lines']);
    },
    // Optional: the panel's product content requests (declare `content`).
    'onProductContent' => function (array $rows) {
        return productContent($rows); // see "Product content requests"
    },
], [
    'availabilityTtl' => 0, // seconds to cache available(); 0 = off
]);
```

What the helper does:

| Method | Work |
|---|---|
| `syncRows($rows)` | Any iterable of rows, sent 500 per call; returns `{written, paired, conflict, unpaired, suggested}`: `written` summed over the calls, the other four for the whole site after the last call. |
| `available($rows)` | Map `row => int\|null` (null: unknown, unpaired or independent stock). |
| `holdCart($cart, $lines)` / `holdCheckout($cart, $lines)` | Holds; throws `ShortError`. In observe mode the answer has `observe: true`. |
| `confirm($cart, $order, $lines, $amounts)` | Payment confirmation with key `confirm-<order>`, so a doubled payment callback never confirms twice. |
| `ship($order, $ref, $lines)` / `returnUnits(...)` | Keys `ship-<order>-<ref>` / `return-<order>-<ref>`. |
| `cancel($order, $lines = null, $key = null)` | Pass a stable key (your own cancellation id). Without one a random key is used, so a retried partial cancellation could be applied twice. |
| `handleWebhook($rawBody, $signature, $secret)` | Verifies, then under `lock('event:<id>')` skips a duplicate, dispatches and marks the id seen (only after success), so two deliveries at once dispatch once. Returns the event. |
| `applyStock($notice)` / `applyPrice($data)` | Applies only a newer version (under a lock), then acknowledges. Does not move `last_notice`; only `recover()` does. |
| `runCommand($command)` | Under `lock('command:<id>')`: calls `onOrderCommand` once (stores `command_done:<id>`), reports the shipped or cancelled units, posts the result (key `cmd-result-<status>-<id>`). A retry after a failed report only finishes the reports. |
| `runProductCommand($command)` | Dispatches by `action`; unknown actions are skipped. Under `lock('product_command:<id>')`: calls `onProductContent` with the rows (`send_content`; checks the limits of 100 products and 500 variants) or `onCreateProduct` with the payload and command ID (`create_product`), posts `done` (key `pcmd-result-<id>`) or `refused` on `Refusal` (key `pcmd-refused-<id>`). Returns the server's answer with `outcome`. |
| `recover()` | Catches up on missed stock notices, prices and commands, and answers pending product commands. |
| `pushOrderHistory($orders)` | Past orders in calls of at most 50 orders and 500 lines. |

`toSiteCurrency($rials, $currency)` converts rials: IRR ×1, IRT ÷10,
IRHR ÷1000, IRHT ÷10000, with integer division that rounds down (12,345
rials is 1,234 toman).

## Webhook endpoint (plain PHP)

```php
<?php
require 'seller360-site-php/autoload.php';
$site = require 'site.php'; // builds the Site as above

$rawBody = file_get_contents('php://input'); // raw bytes, never re-encoded
$signature = $_SERVER['HTTP_S360_SIGNATURE'] ?? '';

try {
    $site->handleWebhook($rawBody, $signature, getenv('S360_WEBHOOK_SECRET'));
    http_response_code(200);
} catch (Seller360Site\SignatureError $e) {
    http_response_code(400);
} catch (Throwable $e) {
    error_log($e->getMessage());
    http_response_code(500); // Seller 360 delivers again later
}
```

The signature (`S360-Signature: t=…,v1=…`) is checked against every `v1`
(two during a secret rotation) with a 300-second tolerance. Each event id is
handled once; an event whose callback threw is not marked as handled, so the
next delivery tries again.

## Cron recovery

Webhooks can be missed (downtime, a deploy). Run `recover()` every few
minutes:

```php
<?php
// crontab: */5 * * * * php /path/to/recover.php
require 'seller360-site-php/autoload.php';
$site = require 'site.php';
$counts = $site->recover(); // ['stock' => 3, 'prices' => 0, 'commands' => 1, 'productCommands' => 0]
```

It reads stock notices after `last_notice` and moves `last_notice` after each
notice it applied (only `recover()` moves it, never a webhook, so a lost
earlier notice is still fetched; re-reading one already applied is harmless:
its version is stale, so it is only acknowledged again), reads **all** pending price
pages before acknowledging any (acknowledging shrinks the pending list),
runs pending order commands, and (with `onProductContent` or
`onCreateProduct`) answers pending product commands of those actions.

## Product content requests

In the panel the seller can ask for the full content of some of the site's
products («درخواست دریافت اطلاعات»). Declare `content` to receive these
requests. There is no webhook for them: `recover()` polls
`GET /v1/site/product-commands` and answers each pending one, so the cron
above is all you need.

```php
$site = new Site($client, $store, [
    'onStock' => $onStock,
    'onProductContent' => function (array $rows): array {
        // $rows: the requested row ids. Return one entry per product.
        if (!catalogueAvailable()) {
            throw new Refusal('اطلاعات کالاها در حال حاضر در دسترس نیست.');
        }
        return [
            // A simple product: `group` is the row's own id; no variants.
            ['group' => '77', 'title' => 'چسب برق', 'brand' => 'برند نمونه',
             'images' => ['https://shop.example.ir/77.jpg'], 'weight' => 40,
             'url' => 'https://shop.example.ir/product/77'],
            // A variable product: `group` is the product id, each variant a row.
            ['group' => '120', 'title' => 'کلید کولر', 'categories' => [['لوازم برقی', 'کلید و پریز']],
             'dimensions' => ['length' => 12, 'width' => 8, 'height' => 4],
             'variants' => [
                 ['id' => '1201', 'title' => 'کلید کولر سفید', 'sku' => 'PE1', 'attributes' => ['رنگ' => 'سفید']],
                 ['id' => '1202', 'title' => 'کلید کولر مشکی', 'sku' => 'PE2', 'attributes' => ['رنگ' => 'مشکی']],
             ]],
        ];
    },
]);
$client->declare(['price', 'order_command', 'content']);
```

One answer holds at most 100 products and 500 variants (and 30 images per
product), and the API does not allow splitting it: over the limits,
`runProductCommand()` throws `ContentLimitError` before sending anything;
refuse such a request instead. The answer's `outcome` lists the rows
`collected`, the rows `missing`, and the fields `dropped` per row.

## Creating products from Seller 360

The seller can move a product from Seller 360 to the site («انتقال کالا»): the
site makes it as a **draft** (never published), one variant per item of
`$payload['variants']`. Declare `product_command` to receive these requests;
they arrive only while observe mode is off and editing the site from Seller
360 («ویرایش سایت از سلر ۳۶۰») is on, and they do not expire. Like content
requests they have no webhook: `recover()` polls for them.

```php
$site = new Site($client, $store, [
    'onStock' => $onStock,
    'onCreateProduct' => function (array $payload, string $command): array {
        // IDEMPOTENT PER COMMAND: a request read again after a lost answer must be
        // answered with the product already made for it, never a second product.
        $existing = findProductByMeta('_s360_command', $command);
        if ($existing !== null) {
            return $existing;
        }
        if (!canCreateProducts()) {
            throw new Refusal('ساخت کالا در این سایت امکان‌پذیر نیست.');
        }
        $p = $payload['product'];
        $productId = createDraftProduct([
            'title' => $p['title'], 'description' => $p['description'], 'brand' => $p['brand'],
            'categories' => $p['categories'], // paths, top down
            'images' => $p['images'],         // full URLs, the first is the main one
            'meta' => ['_s360_command' => $command], // keep the command ID on what you make
        ]);
        $rows = [];
        foreach ($payload['variants'] as $v) {
            $variantId = addVariant($productId, [
                'title' => $v['title'], 'sku' => $v['sku'], 'barcode' => $v['barcode'],
                'attributes' => $v['attributes'], 'image' => $v['image'],
                'weight' => $v['weight'], 'dimensions' => $v['dimensions'],
                // rials -> shop currency; null stays null
                'price' => Site::toSiteCurrency($v['regular_price'], 'IRT'),
            ]);
            $rows[] = ['key' => $v['key'], 'id' => $variantId]; // key: the Seller 360 variant code (SV)
        }
        return ['product' => ['group' => $productId, 'url' => editUrl($productId)], 'rows' => $rows];
    },
]);
$client->declare(['price', 'order_command', 'content', 'product_command']);
```

**The callback must be idempotent per `$command`.** Keep the command ID on the
product you make (a meta field, a column) and look it up first: if the answer
was lost and the same request is read again, return the product already made.
The helper runs the callback under `lock('product_command:<id>')` and answers
with key `pcmd-result-<id>` (`refused`: `pcmd-refused-<id>`), so two runs at
once do not overlap and the same answer gives the same result.

Return `['product' => ['group' => ..., 'url' => ...], 'rows' => [['key' => ...,
'id' => ...]]]`: `group` is the made product's ID (the group of its rows),
`url` its address (a draft's edit page), and one row per variant `key`.
Seller 360 pairs each row with its variant; the answer's `outcome` lists
`paired` rows, `held` rows (their variant was paired with another row
meanwhile, left for the seller) and the `product`. A `key` that was not asked
for is ignored. `regular_price` is in rials (or null): convert it with
`Site::toSiteCurrency()`. The raw call is
`$client->postProductCommandResult($command, 'done', ['product' => ..., 'rows' => ...], $key)`.

## Checkout: hold and confirm

```php
use Seller360Site\ShortError;

// Buyer enters checkout.
try {
    $answer = $site->holdCheckout($cartKey, [['row' => '1201', 'quantity' => 2]]);
    // $answer['observe'] === true in observe mode: nothing held, nothing refused.
} catch (ShortError $e) {
    foreach ($e->getLines() as $line) {
        // $line['row'], $line['available'], $line['why'] ('short', 'unpaired', ...)
    }
}

// Payment gateway callback (safe to run twice).
$answer = $site->confirm($cartKey, $orderNumber, [
    ['row' => '1201', 'quantity' => 2, 'unit_price' => 12500000], // rials
], ['total' => 26000000, 'shipping_total' => 1000000, 'payment_method' => 'zarinpal']);

// Later, when it leaves the warehouse.
$site->ship($orderNumber, 'ship-' . $orderNumber . '-1', [['row' => '1201', 'quantity' => 2]]);
```

## A note for WooCommerce-style shops

If you run WooCommerce, the ready-made Seller 360 WooCommerce plugin already
does all of this; use the SDK for custom shops. In a WooCommerce-style shop:
the row id is the variation id (or the product id when it has no
variations) and `group` is the parent product; call `holdCheckout()` when the
checkout page opens and `confirm()` on the `payment_complete` hook; set the
panel's checkout hold time equal to or longer than the shop's own unpaid
order hold time, otherwise a late payment can become a stock shortfall; map
`ship` commands to "completed" and `cancel` to "cancelled", and refuse a
command that names only some lines if your shop can only complete or cancel
whole orders.

## Stores: writing your own

The helper keeps a little state: the last applied version of each row's
stock and price, the recovery cursor `last_notice`, finished order commands
(`command_done:<id>`), and handled webhook event ids.
Built in:

- `MemoryStore`: tests and single-process scripts.
- `FileStore($dir)`: one JSON file with `flock`; one machine only. A change is
  written to a temporary file, synced and renamed over the state file, so a
  crash never leaves a truncated state. `flock` locks are released by the
  operating system when a process dies, so they are never stale.
- `PdoStore($pdo, 's360_state')`: MySQL/MariaDB (`SELECT … FOR UPDATE`),
  SQLite (`BEGIN IMMEDIATE`) or PostgreSQL; creates its table. A failed
  `COMMIT` is rolled back before the error is thrown.

To keep the state in your shop's own database, implement
`Seller360Site\Store\Store`:

```php
interface Store
{
    public function get(string $key): ?int;
    public function set(string $key, int $value): void;
    public function lock(string $key, callable $fn); // exclusive across processes; returns $fn()
    public function seen(string $eventId): bool;
    public function markSeen(string $eventId): void; // keep 7 days (or the last 1000)
}
```

`lock()` must exclude other PHP workers and cron runs, for example with a
database row lock or MySQL `GET_LOCK`, and must allow a different key to be
locked inside it: the webhook lock `event:<id>` holds `stock:<row>`,
`price:<row>` or `command:<id>` inside it (MySQL 5.7+ allows several
`GET_LOCK` names at once). See
[`examples/custom-store.php`](examples/custom-store.php) for a WordPress
`$wpdb` version.

## Low-level API

Every operation of the contract is a `Client` method:

`me()`, `declare($accepts, $currency)`, `listRows($status, $page, $size)`,
`putRows($rows)`, `availabilityRaw($rows)`, `getCart($cart)`,
`holdRaw($cart, $stage, $lines)`, `release($cart, $rows)`,
`confirmRaw($cart, $body)`, `getOrder($ref)`, `shipRaw($order, $ref, $lines)`,
`returnRaw($order, $ref, $lines)`, `cancelRaw($order, $lines)`,
`listStockNotices($after, $limit)` → `['data', 'hasMore']`,
`ackStock($row, $version)`, `disconnect()`,
`listPrices($pending, $page, $size)` → `['data', 'pager']`,
`ackPrice($row, $version)`, `putOrderHistory($orders)`,
`listOrderCommands($state)`, `postCommandResult($command, $status, $reason)`,
`listProductCommands($state)`,
`postProductCommandResult($command, $status, $productsOrReason)`.

Write methods take an optional idempotency key as their last argument. Or
call any path directly with `$client->request($method, $path, $query, $body, $key)`.

## Tests

```bash
php tests/run.php
```

The tests use a fake transport and a fake sleeper: no network, no waiting.

## Licence

MIT, © Seller 360.
