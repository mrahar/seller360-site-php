<?php

declare(strict_types=1);

namespace Seller360Site;

use Seller360Site\Store\Store;

/**
 * The integration helper: wire a few callbacks to your shop and the helper
 * does the rest (chunking, idempotency keys, webhook signatures and
 * duplicates, stock and price versions, acknowledgements, recovery, order
 * commands, product content requests and draft products made on request).
 *
 * Callbacks (all optional except `onStock`):
 * - `onStock(string $row, int $quantity, int $version)`: write the row's stock.
 * - `onPrice(string $row, array $price, int $version)`: `$price` has
 *   `regularPrice`, `salePrice` (rials or null = clear), `saleFrom`, `saleTo`
 *   (ISO 8601 or null). Convert with `Site::toSiteCurrency()`.
 * - `onOrderCommand(array $command)`: `command`, `order`, `action`
 *   (`ship` | `cancel`), `lines` (list or null = every remaining unit).
 *   Change the order's status; return for done, or throw `Refusal`.
 * - `onOrderShort(array $event)`: notify the seller or buyer of a shortfall.
 * - `onProductContent(array $rows)`: `$rows` are the row ids of a product
 *   content request; return the products' content (`SiteProductContent`
 *   arrays: `group`, `title`, `description`, `brand`, `categories`,
 *   `images`, `attributes`, `weight`, `dimensions`, `url`, `variants`), or
 *   throw `Refusal`. Declare `content` (`Client::declare()`) to receive them.
 * - `onCreateProduct(array $payload, string $command)`: make one draft
 *   product from `$payload` (`product`: title, description, brand,
 *   categories, images, status `draft`; `variants`: key, title, sku,
 *   barcode, attributes, image, weight, dimensions, regular_price in rials
 *   or null) and return `['product' => ['group' => ..., 'url' => ...],
 *   'rows' => [['key' => ..., 'id' => ...]]]`: the made product and the row
 *   made for each variant `key`; or throw `Refusal`. IT MUST BE IDEMPOTENT
 *   PER `$command` (the command ID): keep the ID on what you make and, when
 *   a product was already made for it, return that product instead of
 *   making another. Declare `product_command` to receive them.
 */
class Site
{
    /** Rows per `putRows` and `availabilityRaw` call. */
    public const ROW_CHUNK = 500;

    /** Orders per `putOrderHistory` call. */
    public const HISTORY_ORDERS = 50;

    /** Lines per `putOrderHistory` call. */
    public const HISTORY_LINES = 500;

    /** Stock notices read per recovery call. */
    public const NOTICE_PAGE = 200;

    /** Products per product content answer (the API does not allow splitting). */
    public const CONTENT_PRODUCTS = 100;

    /** Variants per product content answer, summed over the products. */
    public const CONTENT_VARIANTS = 500;

    /** @var Client */
    private $client;

    /** @var Store */
    private $store;

    /** @var callable */
    private $onStock;

    /** @var callable|null */
    private $onPrice;

    /** @var callable|null */
    private $onOrderCommand;

    /** @var callable|null */
    private $onOrderShort;

    /** @var callable|null */
    private $onProductContent;

    /** @var callable|null */
    private $onCreateProduct;

    /** @var int */
    private $availabilityTtl;

    /** @var int */
    private $tolerance;

    /** @var callable */
    private $clock;

    /** @var array<string, array{0: int|null, 1: int}> row => [available, expires at] */
    private $cache = [];

    /**
     * @param Client               $client    The core client.
     * @param Store                $store     Where versions and event ids are kept.
     * @param array<string, mixed> $callbacks `onStock` (required), `onPrice`,
     *                                        `onOrderCommand`, `onOrderShort`,
     *                                        `onProductContent`, `onCreateProduct`.
     * @param array<string, mixed> $options   `availabilityTtl` (seconds, default 0 = no
     *                                        cache), `tolerance` (webhook seconds, default
     *                                        300), `clock` (callable returning unix time, tests).
     */
    public function __construct(Client $client, Store $store, array $callbacks, array $options = [])
    {
        if (!isset($callbacks['onStock']) || !is_callable($callbacks['onStock'])) {
            throw new \InvalidArgumentException('The onStock callback is required.');
        }
        foreach (['onPrice', 'onOrderCommand', 'onOrderShort', 'onProductContent', 'onCreateProduct'] as $name) {
            if (isset($callbacks[$name]) && !is_callable($callbacks[$name])) {
                throw new \InvalidArgumentException('The ' . $name . ' callback is not callable.');
            }
        }
        $this->client = $client;
        $this->store = $store;
        $this->onStock = $callbacks['onStock'];
        $this->onPrice = isset($callbacks['onPrice']) ? $callbacks['onPrice'] : null;
        $this->onOrderCommand = isset($callbacks['onOrderCommand']) ? $callbacks['onOrderCommand'] : null;
        $this->onOrderShort = isset($callbacks['onOrderShort']) ? $callbacks['onOrderShort'] : null;
        $this->onProductContent = isset($callbacks['onProductContent']) ? $callbacks['onProductContent'] : null;
        $this->onCreateProduct = isset($callbacks['onCreateProduct']) ? $callbacks['onCreateProduct'] : null;
        $this->availabilityTtl = isset($options['availabilityTtl']) ? max(0, (int) $options['availabilityTtl']) : 0;
        $this->tolerance = isset($options['tolerance']) ? (int) $options['tolerance'] : Webhook::TOLERANCE;
        $this->clock = isset($options['clock']) && is_callable($options['clock'])
            ? $options['clock']
            : static function (): int {
                return time();
            };
    }

    /**
     * The core client, for any low-level call.
     *
     * @return Client
     */
    public function client(): Client
    {
        return $this->client;
    }

    /**
     * Rials to the shop currency (IRR ×1, IRT ÷10, IRHR ÷1000, IRHT ÷10000),
     * rounding down. Null stays null.
     *
     * @param int|null $rials    Amount in rials.
     * @param string   $currency IRR, IRT, IRHR or IRHT.
     * @return int|null
     */
    public static function toSiteCurrency(?int $rials, string $currency): ?int
    {
        return Currency::toSite($rials, $currency);
    }

    // --- Rows and availability ------------------------------------------------------------------

    /**
     * Registers any number of rows, 500 per call.
     *
     * Returns `written` summed over the calls; `paired`, `conflict`,
     * `unpaired` and `suggested` describe all of the site's rows, so they are
     * taken from the last call's answer.
     *
     * @param iterable<array<string, mixed>> $rows Rows (`id`, `group`, `title`, `sku`, `image`, `active`, `price`).
     * @return array{written: int, paired: int, conflict: int, unpaired: int, suggested: int}
     */
    public function syncRows(iterable $rows): array
    {
        $sum = ['written' => 0, 'paired' => 0, 'conflict' => 0, 'unpaired' => 0, 'suggested' => 0];
        foreach (self::chunks($rows, self::ROW_CHUNK) as $chunk) {
            $answer = $this->client->putRows($chunk);
            foreach ($sum as $name => $value) {
                // `written` counts this call's rows; the others are the whole site's
                // after each call, so the last answer's are kept, never summed.
                $now = isset($answer[$name]) ? (int) $answer[$name] : 0;
                $sum[$name] = $name === 'written' ? $value + $now : $now;
            }
        }
        return $sum;
    }

    /**
     * Sellable units of each row, 500 rows per call.
     *
     * A row maps to null when it is unknown, unpaired, or has independent
     * stock («موجودی مستقل»): then the shop's own stock decides. Note that
     * PHP turns numeric row ids into integer array keys; `$map['1201']`
     * still works.
     *
     * @param iterable<string|int> $rows Row ids.
     * @return array<string|int, int|null> Row => units or null.
     */
    public function available(iterable $rows): array
    {
        $now = ($this->clock)();
        $out = [];
        $ask = [];
        foreach ($rows as $row) {
            $row = (string) $row;
            if (array_key_exists($row, $out) || isset($ask[$row])) {
                continue;
            }
            if ($this->availabilityTtl > 0 && isset($this->cache[$row]) && $this->cache[$row][1] > $now) {
                $out[$row] = $this->cache[$row][0];
                continue;
            }
            $ask[$row] = true;
            $out[$row] = null;
        }
        foreach (self::chunks(array_map('strval', array_keys($ask)), self::ROW_CHUNK) as $chunk) {
            foreach ($this->client->availabilityRaw($chunk) as $item) {
                if (!is_array($item) || !isset($item['row'])) {
                    continue;
                }
                $row = (string) $item['row'];
                $value = null;
                if (!empty($item['known']) && !empty($item['paired']) && isset($item['available'])) {
                    $value = (int) $item['available'];
                }
                $out[$row] = $value;
                if ($this->availabilityTtl > 0) {
                    $this->cache[$row] = [$value, $now + $this->availabilityTtl];
                }
            }
        }
        return $out;
    }

    // --- Carts ----------------------------------------------------------------------------------

    /**
     * Holds a checkout (`stage: checkout`).
     *
     * @param string                           $cart  The cart's key on your site.
     * @param array<int, array<string, mixed>> $lines Lines `{row, quantity}`.
     * @return array<string, mixed> The hold answer; `observe: true` in observe mode.
     * @throws ShortError When a line is short; `getLines()` has each line's status.
     */
    public function holdCheckout(string $cart, array $lines): array
    {
        return $this->client->holdRaw($cart, 'checkout', $lines);
    }

    /**
     * Holds a cart (`stage: cart`, on add to cart).
     *
     * @param string                           $cart  The cart's key on your site.
     * @param array<int, array<string, mixed>> $lines Lines `{row, quantity}`.
     * @return array<string, mixed> The hold answer; `observe: true` in observe mode.
     * @throws ShortError When a line is short.
     */
    public function holdCart(string $cart, array $lines): array
    {
        return $this->client->holdRaw($cart, 'cart', $lines);
    }

    /**
     * Records a successful payment. The idempotency key is `confirm-<order>`,
     * so a doubled payment callback never confirms twice.
     *
     * @param string                           $cart    The cart's key on your site.
     * @param string                           $order   Order number.
     * @param array<int, array<string, mixed>> $lines   Lines `{row, quantity, unit_price}` (rials).
     * @param array<string, mixed>             $amounts `total`, `subtotal`, ... in rials, and methods.
     * @return array<string, mixed> `order` and `lines`; a line with `short: true` had no stock.
     */
    public function confirm(string $cart, string $order, array $lines, array $amounts = []): array
    {
        $body = ['order' => $order, 'lines' => array_values($lines)];
        if ($amounts) {
            $body['amounts'] = $amounts;
        }
        return $this->client->confirmRaw($cart, $body, 'confirm-' . $order);
    }

    // --- Orders ---------------------------------------------------------------------------------

    /**
     * Ships units; key `ship-<order>-<ref>`.
     *
     * @param string                           $order Order number.
     * @param string                           $ref   Your id for this shipment.
     * @param array<int, array<string, mixed>> $lines Lines `{row, quantity}`.
     * @return array<string, string>
     */
    public function ship(string $order, string $ref, array $lines): array
    {
        return $this->client->shipRaw($order, $ref, $lines, 'ship-' . $order . '-' . $ref);
    }

    /**
     * Returns shipped units to stock; key `return-<order>-<ref>`.
     *
     * @param string                           $order Order number.
     * @param string                           $ref   Your id for this return.
     * @param array<int, array<string, mixed>> $lines Lines `{row, quantity}`.
     * @return array<string, string>
     */
    public function returnUnits(string $order, string $ref, array $lines): array
    {
        return $this->client->returnRaw($order, $ref, $lines, 'return-' . $order . '-' . $ref);
    }

    /**
     * Cancels unshipped units. Pass a stable key (for example your own
     * cancellation id): without one a random key is used, so a retried
     * cancellation of some lines could cancel twice.
     *
     * @param string                                $order Order number.
     * @param array<int, array<string, mixed>>|null $lines Lines, or null for every unshipped unit.
     * @param string|null                           $key   Stable idempotency key.
     * @return array<string, mixed>
     */
    public function cancel(string $order, ?array $lines = null, ?string $key = null): array
    {
        return $this->client->cancelRaw($order, $lines, $key);
    }

    // --- Webhooks -------------------------------------------------------------------------------

    /**
     * Verifies and handles one webhook delivery, then returns the event.
     *
     * An event id already handled is skipped. Answer the HTTP request with
     * 2xx after this returns, 400 on `SignatureError`, and 5xx on any other
     * exception (Seller 360 then delivers again).
     *
     * The duplicate check, the dispatch and marking the id seen run under
     * `store->lock('event:<id>')`, so two deliveries of the same event at
     * once dispatch it only once. The id is marked seen only after the
     * dispatch succeeded, so a failed handler is retried on the next delivery.
     *
     * @param string $rawBody         Raw body (`file_get_contents('php://input')`).
     * @param string $signatureHeader The `S360-Signature` header.
     * @param string $secret          Webhook signing secret.
     * @return array<string, mixed> The decoded event.
     * @throws SignatureError When the signature does not verify.
     */
    public function handleWebhook(string $rawBody, string $signatureHeader, string $secret): array
    {
        Webhook::verify($rawBody, $signatureHeader, $secret, $this->tolerance, (int) ($this->clock)());
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new SignatureError('The webhook body is not a JSON object.');
        }
        $id = isset($event['id']) ? (string) $event['id'] : '';
        if ($id === '') {
            $this->dispatch($event);
            return $event;
        }
        $this->locked('event:' . $id, function () use ($id, $event): void {
            if ($this->store->seen($id)) {
                return;
            }
            $this->dispatch($event);
            $this->store->markSeen($id);
        });
        return $event;
    }

    /**
     * Calls the handler for the event's type.
     *
     * @param array<string, mixed> $event The decoded event.
     * @return void
     */
    private function dispatch(array $event): void
    {
        $type = isset($event['type']) ? (string) $event['type'] : '';
        $data = isset($event['data']) && is_array($event['data']) ? $event['data'] : [];
        switch ($type) {
            case 'site.stock':
                $this->applyStock($data);
                break;
            case 'site.price':
                $this->applyPrice($data);
                break;
            case 'site.order_command':
                $this->runCommand($data);
                break;
            case 'site.order_short':
                if ($this->onOrderShort !== null) {
                    ($this->onOrderShort)($data);
                }
                break;
            default:
                // site.ping and unknown types: nothing to do (forward compatible).
                break;
        }
    }

    /**
     * Runs `$fn` under `store->lock($key)` and throws its error only after
     * the lock is released.
     *
     * A transactional store (`PdoStore`, a database store of your own) rolls
     * back what `$fn` wrote when `$fn` throws. The values written here record
     * work already done on the shop (an applied version, a command whose
     * callback ran), so they must stay: the error is carried out of the lock,
     * which then commits, and thrown afterwards.
     *
     * @param string   $key Lock key.
     * @param callable $fn  Work to run.
     * @return mixed `$fn`'s result.
     */
    private function locked(string $key, callable $fn)
    {
        $failure = null;
        $result = $this->store->lock($key, static function () use ($fn, &$failure) {
            try {
                return $fn();
            } catch (\Throwable $error) {
                $failure = $error;
                return null;
            }
        });
        if ($failure !== null) {
            throw $failure;
        }
        return $result;
    }

    /**
     * Applies one stock notice (webhook `data` or a recovery item).
     *
     * Under the row's lock, a version newer than the stored one calls
     * `onStock` and is stored; then the version is acknowledged (also when
     * stale: harmless).
     *
     * It does not move `last_notice`: only `recover()` does, after it applied
     * a notice it read in order. A webhook may arrive while an earlier notice
     * was lost; moving the cursor past it would make `recover()` skip it.
     *
     * @param array<string, mixed> $notice `row`, `version`, `quantity`, `notice_id`.
     * @return bool Whether `onStock` was called.
     */
    public function applyStock(array $notice): bool
    {
        $row = (string) $notice['row'];
        $version = (int) $notice['version'];
        $quantity = (int) $notice['quantity'];
        $key = 'stock:' . $row;
        $applied = (bool) $this->store->lock($key, function () use ($key, $row, $quantity, $version): bool {
            $current = $this->store->get($key);
            if ($current !== null && $version <= $current) {
                return false;
            }
            ($this->onStock)($row, $quantity, $version);
            $this->store->set($key, $version);
            return true;
        });
        $this->client->ackStock($row, $version);
        return $applied;
    }

    /**
     * Raises `last_notice` to `$noticeId` if it is larger.
     *
     * @param int $noticeId Notice id just applied by `recover()`.
     * @return void
     */
    private function advanceLastNotice(int $noticeId): void
    {
        $this->store->lock('last_notice', function () use ($noticeId): void {
            $last = $this->store->get('last_notice');
            if ($last === null || $noticeId > $last) {
                $this->store->set('last_notice', $noticeId);
            }
        });
    }

    /**
     * Applies one price (webhook `data` or a recovery item): same pattern as
     * `applyStock` with `price:<row>`, `onPrice` and `ackPrice`. Without an
     * `onPrice` callback nothing is applied or acknowledged.
     *
     * @param array<string, mixed> $data `row`, `version`, `regular_price`, `sale_price`, `sale_from`, `sale_to`.
     * @return bool Whether `onPrice` was called.
     */
    public function applyPrice(array $data): bool
    {
        if ($this->onPrice === null) {
            return false;
        }
        $row = (string) $data['row'];
        $version = (int) $data['version'];
        $price = [
            'regularPrice' => isset($data['regular_price']) ? (int) $data['regular_price'] : null,
            'salePrice' => isset($data['sale_price']) ? (int) $data['sale_price'] : null,
            'saleFrom' => isset($data['sale_from']) ? (string) $data['sale_from'] : null,
            'saleTo' => isset($data['sale_to']) ? (string) $data['sale_to'] : null,
        ];
        $key = 'price:' . $row;
        $applied = (bool) $this->store->lock($key, function () use ($key, $row, $price, $version): bool {
            $current = $this->store->get($key);
            if ($current !== null && $version <= $current) {
                return false;
            }
            ($this->onPrice)($row, $price, $version);
            $this->store->set($key, $version);
            return true;
        });
        $this->client->ackPrice($row, $version);
        return $applied;
    }

    /**
     * Runs one order command (webhook `data` or a recovery item).
     *
     * Calls `onOrderCommand`; a `Refusal` posts `refused` with its reason.
     * Otherwise reports the units: `ship` ships the given lines, or each
     * line's remaining `quantity - shipped - cancelled` when `lines` is null
     * (ref `cmd-<command>`, key `cmd-ship-<command>`); `cancel` cancels the
     * lines or all (key `cmd-cancel-<command>`). Then posts `done`. A
     * `command_closed` answer counts as success. Without an
     * `onOrderCommand` callback nothing is done.
     *
     * The whole command runs under `store->lock('command:<id>')`. Once the
     * callback returned, `command_done:<id>` is stored; a later run (webhook
     * retry or `recover()`) after a failed report skips the callback and only
     * finishes the reports with the same idempotency keys (`cmd-ship-<id>`,
     * `cmd-cancel-<id>`, `cmd-result-<status>-<id>`).
     *
     * @param array<string, mixed> $command `command`, `order`, `action`, `lines`.
     * @return string `done`, `refused` or `skipped`.
     */
    public function runCommand(array $command): string
    {
        if ($this->onOrderCommand === null) {
            return 'skipped';
        }
        $id = (string) $command['command'];
        $order = (string) $command['order'];
        $action = (string) $command['action'];
        $lines = isset($command['lines']) && is_array($command['lines']) && $command['lines']
            ? array_values($command['lines'])
            : null;
        $payload = ['command' => $id, 'order' => $order, 'action' => $action, 'lines' => $lines];

        return (string) $this->locked('command:' . $id, function () use ($payload, $id, $order, $action, $lines): string {
            $doneKey = 'command_done:' . $id;
            if ($this->store->get($doneKey) === null) {
                try {
                    ($this->onOrderCommand)($payload);
                } catch (Refusal $refusal) {
                    $this->postResult($id, 'refused', self::cut($refusal->getReason(), 300));
                    return 'refused';
                }
                $this->store->set($doneKey, 1);
            }

            if ($action === 'ship') {
                $toShip = $lines !== null ? $lines : $this->remaining($order);
                if ($toShip) {
                    $this->client->shipRaw($order, 'cmd-' . $id, $toShip, 'cmd-ship-' . $id);
                }
            } elseif ($action === 'cancel') {
                $this->client->cancelRaw($order, $lines, 'cmd-cancel-' . $id);
            }
            $this->postResult($id, 'done', null);
            return 'done';
        });
    }

    // --- Product commands -----------------------------------------------------------------------

    /**
     * Answers one product command (an item of `Client::listProductCommands()`),
     * by its `action` (absent = `send_content`); any other action (a newer
     * API's) is skipped.
     *
     * `send_content`: under `store->lock('product_command:<id>')`, calls
     * `onProductContent` with the command's `rows` and posts `done` with the
     * returned products (key `pcmd-result-<id>`); a `Refusal` posts `refused`
     * with its reason (key `pcmd-refused-<id>`). Before sending, only the
     * hard limits are checked: more than 100 products or 500 variants throws
     * `ContentLimitError` and nothing is sent (the API does not allow
     * splitting an answer).
     *
     * `create_product`: under the same lock, calls `onCreateProduct($payload,
     * $id)` and posts `done` with the returned `product` and `rows` (key
     * `pcmd-result-<id>`), or `refused` on a `Refusal` (key
     * `pcmd-refused-<id>`). The callback must be idempotent per command: a
     * command read again after a lost answer must return the product already
     * made for it. A return without `product.group` throws
     * `\UnexpectedValueException` and nothing is sent.
     *
     * A `command_closed` answer counts as success. There are no product
     * command webhooks: `recover()` polls for them.
     *
     * @param array<string, mixed> $command `command`, `action`, `rows`, `payload`.
     * @return array<string, mixed>|null The server's command row (with
     *                                   `outcome` after `done`), or null when
     *                                   skipped (unknown action or no callback)
     *                                   or the command was already closed.
     * @throws ContentLimitError When a content answer is over the limits.
     */
    public function runProductCommand(array $command): ?array
    {
        $action = self::actionOf($command);
        if ($action === 'send_content') {
            return $this->sendContent($command);
        }
        if ($action === 'create_product') {
            return $this->createProduct($command);
        }
        return null;
    }

    /**
     * Answers a `send_content` command with `onProductContent`.
     *
     * @param array<string, mixed> $command Command row.
     * @return array<string, mixed>|null
     */
    private function sendContent(array $command): ?array
    {
        if ($this->onProductContent === null) {
            return null;
        }
        $id = (string) $command['command'];
        $rows = [];
        foreach (isset($command['rows']) && is_array($command['rows']) ? $command['rows'] : [] as $row) {
            $rows[] = (string) $row;
        }

        return $this->locked('product_command:' . $id, function () use ($id, $rows): ?array {
            try {
                $products = ($this->onProductContent)($rows);
            } catch (Refusal $refusal) {
                return $this->postProductResult($id, 'refused', self::cut($refusal->getReason(), 300), 'pcmd-refused-' . $id);
            }
            $products = is_array($products) ? array_values($products) : [];
            self::checkContentLimits($products);
            return $this->postProductResult($id, 'done', $products, 'pcmd-result-' . $id);
        });
    }

    /**
     * Answers a `create_product` command with `onCreateProduct`.
     *
     * @param array<string, mixed> $command Command row.
     * @return array<string, mixed>|null
     */
    private function createProduct(array $command): ?array
    {
        if ($this->onCreateProduct === null) {
            return null;
        }
        $id = (string) $command['command'];
        $payload = isset($command['payload']) && is_array($command['payload']) ? $command['payload'] : [];

        return $this->locked('product_command:' . $id, function () use ($id, $payload): ?array {
            try {
                $made = ($this->onCreateProduct)($payload, $id);
            } catch (Refusal $refusal) {
                return $this->postProductResult($id, 'refused', self::cut($refusal->getReason(), 300), 'pcmd-refused-' . $id);
            }
            return $this->postProductResult($id, 'done', self::createdAnswer($made), 'pcmd-result-' . $id);
        });
    }

    /**
     * Normalises what `onCreateProduct` returned into the `done` answer
     * `['product' => ['group', 'url'?], 'rows' => [['key', 'id']]]`, IDs as strings.
     *
     * @param mixed $made The callback's return.
     * @return array{product: array<string, string>, rows: array<int, array{key: string, id: string}>}
     * @throws \UnexpectedValueException When `product.group` is missing.
     */
    private static function createdAnswer($made): array
    {
        $group = is_array($made) && isset($made['product']['group']) ? $made['product']['group'] : null;
        if ($group === null || $group === '') {
            throw new \UnexpectedValueException(
                "onCreateProduct must return ['product' => ['group' => ..., 'url' => ...], 'rows' => [['key' => ..., 'id' => ...]]];"
                . ' product.group is missing.'
            );
        }
        $product = ['group' => (string) $group];
        if (isset($made['product']['url'])) {
            $product['url'] = (string) $made['product']['url'];
        }
        $rows = [];
        foreach (isset($made['rows']) && is_array($made['rows']) ? $made['rows'] : [] as $row) {
            $rows[] = ['key' => (string) $row['key'], 'id' => (string) $row['id']];
        }
        return ['product' => $product, 'rows' => $rows];
    }

    /**
     * A product command's action (`send_content` when `action` is absent).
     *
     * @param array<string, mixed> $command Command row.
     * @return string
     */
    private static function actionOf(array $command): string
    {
        return isset($command['action']) ? (string) $command['action'] : 'send_content';
    }

    /**
     * Whether this site answers the command's action (its callback is set).
     *
     * @param array<string, mixed> $command Command row.
     * @return bool
     */
    private function answers(array $command): bool
    {
        $action = self::actionOf($command);
        if ($action === 'send_content') {
            return $this->onProductContent !== null;
        }
        if ($action === 'create_product') {
            return $this->onCreateProduct !== null;
        }
        return false;
    }

    /**
     * Throws `ContentLimitError` when products are over 100 or variants over 500.
     *
     * @param array<int, mixed> $products Products about to be sent.
     * @return void
     * @throws ContentLimitError
     */
    private static function checkContentLimits(array $products): void
    {
        $variants = 0;
        foreach ($products as $product) {
            // A product without variants is one variant (its own row), as the server counts it.
            $own = is_array($product) && isset($product['variants']) && is_array($product['variants'])
                ? count($product['variants']) : 0;
            $variants += $own > 0 ? $own : 1;
        }
        $count = count($products);
        if ($count > self::CONTENT_PRODUCTS) {
            throw new ContentLimitError(
                'A product content answer holds at most ' . self::CONTENT_PRODUCTS . ' products; this one has '
                . $count . '. The API does not allow splitting it: refuse the request or send fewer products.',
                $count,
                $variants
            );
        }
        if ($variants > self::CONTENT_VARIANTS) {
            throw new ContentLimitError(
                'A product content answer holds at most ' . self::CONTENT_VARIANTS . ' variants; this one has '
                . $variants . '. The API does not allow splitting it: refuse the request or send fewer products.',
                $count,
                $variants
            );
        }
    }

    /**
     * Posts a product command answer; `command_closed` counts as success.
     *
     * @param string                                  $id      Command id.
     * @param string                                  $status  `done` or `refused`.
     * @param array<int|string, mixed>|string        $payload Products, the created answer, or the reason.
     * @param string                                  $key     Idempotency key.
     * @return array<string, mixed>|null The command row, or null when already closed.
     */
    private function postProductResult(string $id, string $status, $payload, string $key): ?array
    {
        try {
            return $this->client->postProductCommandResult($id, $status, $payload, $key);
        } catch (ApiError $error) {
            if ($error->getErrorCode() !== 'command_closed') {
                throw $error;
            }
            return null;
        }
    }

    // --- Recovery -------------------------------------------------------------------------------

    /**
     * Catches up on anything the webhooks missed; run it from cron every few
     * minutes.
     *
     * - stock: notices after `last_notice`, 200 at a time, until no more;
     *   `last_notice` moves to each notice's id once it is applied (only
     *   here, never from a webhook);
     * - prices (with `onPrice`): all pages of `listPrices(pending)` are read
     *   first, then applied (acknowledging shrinks the pending list);
     * - commands (with `onOrderCommand`): every pending command is run;
     * - product commands (with `onProductContent` or `onCreateProduct`): every
     *   pending product command of the actions whose callbacks are set is
     *   answered (they have no webhook; this is how they arrive).
     *
     * @return array{stock: int, prices: int, commands: int, productCommands: int} How many items were processed.
     */
    public function recover(): array
    {
        $counts = ['stock' => 0, 'prices' => 0, 'commands' => 0, 'productCommands' => 0];

        $after = (int) $this->store->get('last_notice');
        while (true) {
            $page = $this->client->listStockNotices($after, self::NOTICE_PAGE);
            foreach ($page['data'] as $notice) {
                $this->applyStock($notice);
                $counts['stock']++;
                $noticeId = isset($notice['notice_id']) ? (int) $notice['notice_id'] : 0;
                if ($noticeId > $after) {
                    $after = $noticeId;
                    $this->advanceLastNotice($noticeId);
                }
            }
            if (!$page['hasMore'] || !$page['data']) {
                break;
            }
        }

        if ($this->onPrice !== null) {
            $prices = [];
            $number = 1;
            while (true) {
                $page = $this->client->listPrices(true, $number, 500);
                foreach ($page['data'] as $item) {
                    $prices[] = $item;
                }
                $total = isset($page['pager']['total_pages']) ? (int) $page['pager']['total_pages'] : 1;
                if (!$page['data'] || $number >= $total) {
                    break;
                }
                $number++;
            }
            foreach ($prices as $item) {
                $this->applyPrice($item);
                $counts['prices']++;
            }
        }

        if ($this->onOrderCommand !== null) {
            foreach ($this->client->listOrderCommands('pending') as $command) {
                if (isset($command['state']) && $command['state'] !== 'pending') {
                    continue;
                }
                $this->runCommand($command);
                $counts['commands']++;
            }
        }

        if ($this->onProductContent !== null || $this->onCreateProduct !== null) {
            foreach ($this->client->listProductCommands('pending') as $command) {
                if ((isset($command['state']) && $command['state'] !== 'pending') || !$this->answers($command)) {
                    continue;
                }
                $this->runProductCommand($command);
                $counts['productCommands']++;
            }
        }

        return $counts;
    }

    // --- Order history --------------------------------------------------------------------------

    /**
     * Imports past orders in calls of at most 50 orders and 500 lines.
     *
     * @param iterable<array<string, mixed>> $orders Past order snapshots (`SitePastOrder`).
     * @return array{orders: array<int, array<string, mixed>>, counts: array<string, int>}
     */
    public function pushOrderHistory(iterable $orders): array
    {
        $merged = ['orders' => [], 'counts' => []];
        $batch = [];
        $lines = 0;
        $send = function () use (&$batch, &$lines, &$merged): void {
            if (!$batch) {
                return;
            }
            $answer = $this->client->putOrderHistory($batch);
            foreach (isset($answer['orders']) ? $answer['orders'] : [] as $result) {
                $merged['orders'][] = $result;
            }
            foreach (isset($answer['counts']) ? $answer['counts'] : [] as $name => $count) {
                $merged['counts'][$name] = (isset($merged['counts'][$name]) ? $merged['counts'][$name] : 0) + (int) $count;
            }
            $batch = [];
            $lines = 0;
        };
        foreach ($orders as $order) {
            $count = isset($order['lines']) && is_array($order['lines']) ? count($order['lines']) : 0;
            if ($batch && (count($batch) >= self::HISTORY_ORDERS || $lines + $count > self::HISTORY_LINES)) {
                $send();
            }
            $batch[] = $order;
            $lines += $count;
        }
        $send();
        return $merged;
    }

    // --- Internals ------------------------------------------------------------------------------

    /**
     * Each line's units still to ship: `quantity - shipped - cancelled` (> 0).
     *
     * @param string $order Order number.
     * @return array<int, array{row: string, quantity: int}>
     */
    private function remaining(string $order): array
    {
        $answer = $this->client->getOrder($order);
        $out = [];
        foreach (isset($answer['lines']) ? $answer['lines'] : [] as $line) {
            if (!isset($line['quantity'])) {
                continue;
            }
            $left = (int) $line['quantity']
                - (isset($line['shipped']) ? (int) $line['shipped'] : 0)
                - (isset($line['cancelled']) ? (int) $line['cancelled'] : 0);
            if ($left > 0) {
                $out[] = ['row' => (string) $line['row'], 'quantity' => $left];
            }
        }
        return $out;
    }

    /**
     * Posts a command result; `command_closed` counts as success.
     *
     * @param string      $id     Command id.
     * @param string      $status `done` or `refused`.
     * @param string|null $reason Reason for `refused`.
     * @return void
     */
    private function postResult(string $id, string $status, ?string $reason): void
    {
        try {
            $this->client->postCommandResult($id, $status, $reason, 'cmd-result-' . $status . '-' . $id);
        } catch (ApiError $error) {
            if ($error->getErrorCode() !== 'command_closed') {
                throw $error;
            }
        }
    }

    /**
     * Cuts text to a number of characters (UTF-8 aware).
     *
     * @param string $text  Text.
     * @param int    $limit Characters.
     * @return string
     */
    private static function cut(string $text, int $limit): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $limit, 'UTF-8');
        }
        return (string) preg_replace('/^(.{' . $limit . '}).*$/su', '$1', $text);
    }

    /**
     * Splits any iterable into lists of at most `$size` items.
     *
     * @param iterable<mixed> $items Items.
     * @param int             $size  Chunk size.
     * @return \Generator<int, array<int, mixed>>
     */
    private static function chunks(iterable $items, int $size): \Generator
    {
        $chunk = [];
        foreach ($items as $item) {
            $chunk[] = $item;
            if (count($chunk) >= $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ($chunk) {
            yield $chunk;
        }
    }
}
