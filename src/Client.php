<?php

declare(strict_types=1);

namespace Seller360Site;

use Seller360Site\Transport\CurlTransport;
use Seller360Site\Transport\Response;
use Seller360Site\Transport\Transport;

/**
 * The core client of the Seller 360 site channel API (`/v1/site/`).
 *
 * Layer 1 is `request()`: bearer key, JSON, idempotency keys, retries with
 * backoff and typed errors. Layer 2 is one method per API operation
 * (`me()`, `putRows()`, `holdRaw()`, ...), each a thin call over `request()`.
 * For the integration work itself (webhooks, recovery, order and product
 * commands) use
 * the `Site` helper on top of this client.
 *
 * Server-side only: the site connection key must never reach a browser.
 */
class Client
{
    /** Library version. */
    public const VERSION = '0.2.0';

    /** Default API address. */
    public const DEFAULT_BASE_URL = 'https://api.seller360.ir';

    /** @var string */
    private $key;

    /** @var string */
    private $baseUrl;

    /** @var float */
    private $timeout;

    /** @var int */
    private $maxRetries;

    /** @var Transport */
    private $transport;

    /** @var Sleeper */
    private $sleeper;

    /**
     * @param string               $key     The site connection key («کلید اتصال سایت»).
     * @param array<string, mixed> $options `baseUrl` (default https://api.seller360.ir),
     *                                      `timeout` (seconds, default 15), `maxRetries`
     *                                      (default 3), `transport` (a Transport),
     *                                      `sleeper` (a Sleeper, for tests).
     */
    public function __construct(string $key, array $options = [])
    {
        if (trim($key) === '') {
            throw new \InvalidArgumentException('The site connection key is empty.');
        }
        $this->key = $key;
        $this->baseUrl = rtrim(isset($options['baseUrl']) ? (string) $options['baseUrl'] : self::DEFAULT_BASE_URL, '/');
        $this->timeout = isset($options['timeout']) ? (float) $options['timeout'] : 15.0;
        $this->maxRetries = isset($options['maxRetries']) ? max(0, (int) $options['maxRetries']) : 3;
        $this->transport = isset($options['transport']) && $options['transport'] instanceof Transport
            ? $options['transport']
            : new CurlTransport();
        $this->sleeper = isset($options['sleeper']) && $options['sleeper'] instanceof Sleeper
            ? $options['sleeper']
            : new SystemSleeper();
    }

    // --- Layer 1: request ---------------------------------------------------------------------

    /**
     * Sends one API call and returns its `data`.
     *
     * When the answer also carries `has_more` or `pager`, returns
     * `['data' => ..., 'hasMore' => bool]` or `['data' => ..., 'pager' => [...]]`.
     *
     * Every POST and PUT except `POST /v1/site/availability` sends an
     * `Idempotency-Key`; when none is given, one random key is made and
     * reused for every retry of this call. Network errors, timeouts and
     * HTTP 429/502/503/504 are retried up to `maxRetries` times.
     *
     * @param string                    $method         GET, POST or PUT.
     * @param string                    $path           Path such as `/v1/site/me`.
     * @param array<string, mixed>|null $query          Query parameters (null values are dropped).
     * @param mixed                     $body           JSON-encodable body, or null for none.
     * @param string|null               $idempotencyKey Key for this change, or null to generate one.
     * @return mixed
     * @throws ApiError       On an error answer (see its subclasses).
     * @throws TransportError On a network failure or a non-JSON answer after every retry.
     */
    public function request(string $method, string $path, ?array $query = null, $body = null, ?string $idempotencyKey = null)
    {
        $method = strtoupper($method);
        $url = $this->baseUrl . $path;
        if ($query) {
            $query = array_filter($query, static function ($value): bool {
                return $value !== null;
            });
            if ($query) {
                $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->key,
            'Accept' => 'application/json',
            'User-Agent' => 'seller360-site-php/' . self::VERSION,
        ];
        $raw = null;
        if ($body !== null) {
            $raw = self::encode($body);
            $headers['Content-Type'] = 'application/json';
        }
        if (self::needsKey($method, $path)) {
            $headers['Idempotency-Key'] = $idempotencyKey !== null && $idempotencyKey !== ''
                ? $idempotencyKey
                : self::newKey();
        }

        $attempt = 0;
        while (true) {
            $response = null;
            $failure = null;
            try {
                $response = $this->transport->send($method, $url, $headers, $raw, $this->timeout);
            } catch (TransportError $error) {
                $failure = $error;
            }

            $status = $response !== null ? $response->getStatus() : 0;
            // A 409 with Retry-After is `idempotency_in_progress`: the same key still runs.
            $busy = $status === 409 && $response !== null && $response->getHeader('retry-after') !== null;
            $retryable = $response === null || $busy || in_array($status, [429, 502, 503, 504], true);
            if ($retryable && $attempt < $this->maxRetries) {
                $this->sleeper->sleep($this->delay($attempt, $response));
                $attempt++;
                continue;
            }
            if ($response === null) {
                throw $failure !== null ? $failure : new TransportError('No answer from the server.');
            }
            return $this->answer($response);
        }
    }

    // --- Layer 2: one method per operation ------------------------------------------------------

    /**
     * The site's settings, hold settings, observe mode, counts (`GET /v1/site/me`).
     *
     * @return array<string, mixed>
     */
    public function me(): array
    {
        return $this->request('GET', '/v1/site/me');
    }

    /**
     * Declares what the site applies (`PUT /v1/site/me`): `price`, `order_command`,
     * `content` (the site answers product content requests) and/or
     * `product_command` (it makes draft products on request).
     *
     * @param string[]    $accepts  Capabilities, such as `['price', 'order_command', 'content']`.
     * @param string|null $currency Shop currency (IRR, IRT, IRHR, IRHT); null keeps the
     *                              previous one, an empty string clears it.
     * @param string|null $key      Idempotency key, or null for a random one.
     * @return array<string, mixed> The site (`SiteMe`), with `not_accepted` reasons.
     */
    public function declare(array $accepts, ?string $currency = null, ?string $key = null): array
    {
        $body = ['accepts' => array_values($accepts)];
        if ($currency !== null) {
            $body['currency'] = $currency;
        }
        return $this->request('PUT', '/v1/site/me', null, $body, $key);
    }

    /**
     * Registered rows with link status and confirmed stock (`GET /v1/site/rows`).
     *
     * @param string|null $status `paired` or `unpaired`, or null for all.
     * @param int|null    $page   Page number (from 1).
     * @param int|null    $size   Rows per page (1 to 500).
     * @return array{data: array<int, array<string, mixed>>, pager: array<string, int>|null}
     */
    public function listRows(?string $status = null, ?int $page = null, ?int $size = null): array
    {
        return self::withPager($this->request('GET', '/v1/site/rows', [
            'status' => $status,
            'page' => $page,
            'size' => $size,
        ]));
    }

    /**
     * Registers or updates up to 500 rows (`PUT /v1/site/rows`). For any
     * number of rows use `Site::syncRows()`.
     *
     * @param array<int, array<string, mixed>> $rows Rows (`id`, `group`, `title`, `sku`, `image`, `active`, `price`).
     * @param string|null                      $key  Idempotency key, or null for a random one.
     * @return array<string, int> `written`, `paired`, `conflict`, `unpaired`, `suggested`.
     */
    public function putRows(array $rows, ?string $key = null): array
    {
        return $this->request('PUT', '/v1/site/rows', null, ['rows' => array_values($rows)], $key);
    }

    /**
     * Sellable allocation of up to 500 rows (`POST /v1/site/availability`).
     * Read only; no idempotency key is sent.
     *
     * @param array<int, string|int> $rows Row ids.
     * @return array<int, array<string, mixed>> Items `{row, known, paired, available, independent?}`.
     */
    public function availabilityRaw(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (string) $row;
        }
        return $this->request('POST', '/v1/site/availability', null, ['rows' => $ids]);
    }

    /**
     * A cart's holds as they are now (`GET /v1/site/carts/{cart}`).
     *
     * @param string $cart The cart's key on your site.
     * @return array<string, mixed>
     */
    public function getCart(string $cart): array
    {
        return $this->request('GET', '/v1/site/carts/' . rawurlencode($cart));
    }

    /**
     * Holds a cart or checkout (`POST /v1/site/carts/{cart}/hold`).
     *
     * @param string                           $cart  The cart's key on your site.
     * @param string                           $stage `cart` or `checkout`.
     * @param array<int, array<string, mixed>> $lines Lines `{row, quantity}`.
     * @param string|null                      $key   Idempotency key, or null for a random one.
     * @return array<string, mixed> `held`, `expires_at`, `lines`, and `observe` in observe mode.
     * @throws ShortError When a line is short; nothing is held.
     */
    public function holdRaw(string $cart, string $stage, array $lines, ?string $key = null): array
    {
        return $this->request('POST', '/v1/site/carts/' . rawurlencode($cart) . '/hold', null, [
            'stage' => $stage,
            'lines' => self::lines($lines),
        ], $key);
    }

    /**
     * Releases some or all of a cart's holds (`POST /v1/site/carts/{cart}/release`).
     *
     * @param string                      $cart The cart's key on your site.
     * @param array<int, string|int>|null $rows Rows to release, or null for all.
     * @param string|null                 $key  Idempotency key, or null for a random one.
     * @return array<string, int> `released`.
     */
    public function release(string $cart, ?array $rows = null, ?string $key = null): array
    {
        $body = new \stdClass();
        if ($rows !== null) {
            $body->rows = array_map('strval', array_values($rows));
        }
        return $this->request('POST', '/v1/site/carts/' . rawurlencode($cart) . '/release', null, $body, $key);
    }

    /**
     * Records a cart's payment with its order number (`POST /v1/site/carts/{cart}/confirm`).
     * Prefer `Site::confirm()`, which uses the stable key `confirm-<order>`.
     *
     * @param string               $cart The cart's key on your site.
     * @param array<string, mixed> $body `order`, `lines` (`row`, `quantity`, `unit_price`), `amounts`.
     * @param string|null          $key  Idempotency key, or null for a random one.
     * @return array<string, mixed> `order` and `lines` (with `short`).
     */
    public function confirmRaw(string $cart, array $body, ?string $key = null): array
    {
        if (isset($body['lines']) && is_array($body['lines'])) {
            $body['lines'] = array_values($body['lines']);
        }
        if (array_key_exists('amounts', $body) && is_array($body['amounts']) && !$body['amounts']) {
            $body['amounts'] = new \stdClass();
        }
        return $this->request('POST', '/v1/site/carts/' . rawurlencode($cart) . '/confirm', null, $body, $key);
    }

    /**
     * An order's lines: quantity, shipped, cancelled, returned, short (`GET /v1/site/orders/{ref}`).
     *
     * @param string $ref The order number on your site.
     * @return array<string, mixed>
     */
    public function getOrder(string $ref): array
    {
        return $this->request('GET', '/v1/site/orders/' . rawurlencode($ref));
    }

    /**
     * Ships order units (`POST /v1/site/orders/{ref}/ship`).
     *
     * @param string                           $order The order number (path `ref`).
     * @param string                           $ref   Your id for this shipment (body `ref`).
     * @param array<int, array<string, mixed>> $lines Lines `{row, quantity}`.
     * @param string|null                      $key   Idempotency key, or null for a random one.
     * @return array<string, string> `order`, `ref`, `kind`.
     */
    public function shipRaw(string $order, string $ref, array $lines, ?string $key = null): array
    {
        return $this->request('POST', '/v1/site/orders/' . rawurlencode($order) . '/ship', null, [
            'ref' => $ref,
            'lines' => self::lines($lines),
        ], $key);
    }

    /**
     * Returns shipped units to stock (`POST /v1/site/orders/{ref}/return`).
     *
     * @param string                           $order The order number (path `ref`).
     * @param string                           $ref   Your id for this return (body `ref`).
     * @param array<int, array<string, mixed>> $lines Lines `{row, quantity}`.
     * @param string|null                      $key   Idempotency key, or null for a random one.
     * @return array<string, string> `order`, `ref`, `kind`.
     */
    public function returnRaw(string $order, string $ref, array $lines, ?string $key = null): array
    {
        return $this->request('POST', '/v1/site/orders/' . rawurlencode($order) . '/return', null, [
            'ref' => $ref,
            'lines' => self::lines($lines),
        ], $key);
    }

    /**
     * Cancels unshipped units (`POST /v1/site/orders/{ref}/cancel`).
     *
     * @param string                                $order The order number.
     * @param array<int, array<string, mixed>>|null $lines Lines `{row, quantity}`, or null for every unshipped unit.
     * @param string|null                           $key   Idempotency key, or null for a random one.
     * @return array<string, mixed> `order` and `cancelled` (row => units).
     */
    public function cancelRaw(string $order, ?array $lines = null, ?string $key = null): array
    {
        $body = new \stdClass();
        if ($lines !== null) {
            $body->lines = self::lines($lines);
        }
        return $this->request('POST', '/v1/site/orders/' . rawurlencode($order) . '/cancel', null, $body, $key);
    }

    /**
     * Stock notices after a notice id, for recovery (`GET /v1/site/stock-notices`).
     *
     * @param int      $after Largest `notice_id` already seen (0 for the start).
     * @param int|null $limit Notices per call (1 to 500, server default 200).
     * @return array{data: array<int, array<string, mixed>>, hasMore: bool}
     */
    public function listStockNotices(int $after = 0, ?int $limit = null): array
    {
        $answer = $this->request('GET', '/v1/site/stock-notices', ['after' => $after, 'limit' => $limit]);
        if (is_array($answer) && array_key_exists('hasMore', $answer)) {
            return $answer;
        }
        return ['data' => is_array($answer) ? $answer : [], 'hasMore' => false];
    }

    /**
     * Acknowledges that version `version` of a row's stock was applied
     * (`POST /v1/site/stock-notices/ack`).
     *
     * @param string      $row     Row id.
     * @param int         $version Stock version applied.
     * @param string|null $key     Idempotency key, or null for a random one.
     * @return array<string, mixed> `applied`, `current_version`.
     */
    public function ackStock(string $row, int $version, ?string $key = null): array
    {
        return $this->request('POST', '/v1/site/stock-notices/ack', null, ['row' => $row, 'version' => $version], $key);
    }

    /**
     * Disconnects the site; the key stops working afterwards (`POST /v1/site/disconnect`).
     *
     * @param string|null $key Idempotency key, or null for a random one.
     * @return array<string, bool> `disconnected`.
     */
    public function disconnect(?string $key = null): array
    {
        return $this->request('POST', '/v1/site/disconnect', null, new \stdClass(), $key);
    }

    /**
     * Announced price versions (`GET /v1/site/prices`).
     *
     * @param bool|null $pending True for only the unacknowledged ones (`pending=1`).
     * @param int|null  $page    Page number (from 1).
     * @param int|null  $size    Rows per page (1 to 500).
     * @return array{data: array<int, array<string, mixed>>, pager: array<string, int>|null}
     */
    public function listPrices(?bool $pending = null, ?int $page = null, ?int $size = null): array
    {
        return self::withPager($this->request('GET', '/v1/site/prices', [
            'pending' => $pending === null ? null : ($pending ? '1' : '0'),
            'page' => $page,
            'size' => $size,
        ]));
    }

    /**
     * Acknowledges that version `version` of a row's price was applied
     * (`POST /v1/site/prices/ack`).
     *
     * @param string      $row     Row id.
     * @param int         $version Price version applied.
     * @param string|null $key     Idempotency key, or null for a random one.
     * @return array<string, mixed> `applied`, `current_version`.
     */
    public function ackPrice(string $row, int $version, ?string $key = null): array
    {
        return $this->request('POST', '/v1/site/prices/ack', null, ['row' => $row, 'version' => $version], $key);
    }

    /**
     * Imports 1 to 50 past orders, at most 500 lines in total
     * (`PUT /v1/site/order-history`). For any number use `Site::pushOrderHistory()`.
     *
     * @param array<int, array<string, mixed>> $orders Past order snapshots (`SitePastOrder`).
     * @param string|null                      $key    Idempotency key, or null for a random one.
     * @return array<string, mixed> `orders` (per-order results) and `counts`.
     */
    public function putOrderHistory(array $orders, ?string $key = null): array
    {
        return $this->request('PUT', '/v1/site/order-history', null, ['orders' => array_values($orders)], $key);
    }

    /**
     * Order commands whose result has not been reported yet (`GET /v1/site/order-commands`).
     *
     * @param string|null $state `pending` (the only value; the server's default).
     * @return array<int, array<string, mixed>>
     */
    public function listOrderCommands(?string $state = null): array
    {
        return $this->request('GET', '/v1/site/order-commands', ['state' => $state]);
    }

    /**
     * Reports an order command's result (`POST /v1/site/order-commands/{command}/result`).
     *
     * @param string      $command Command id.
     * @param string      $status  `done` or `refused`.
     * @param string|null $reason  Formal Persian reason for `refused` (at most 300 characters).
     * @param string|null $key     Idempotency key, or null for a random one.
     * @return array<string, mixed> The command row.
     */
    public function postCommandResult(string $command, string $status, ?string $reason = null, ?string $key = null): array
    {
        $body = ['status' => $status];
        if ($reason !== null) {
            $body['reason'] = $reason;
        }
        return $this->request(
            'POST',
            '/v1/site/order-commands/' . rawurlencode($command) . '/result',
            null,
            $body,
            $key
        );
    }

    /**
     * Product commands not answered yet (`GET /v1/site/product-commands`).
     * Oldest first. Two actions: `send_content` (the full content of the
     * products of the command's `rows`; for a site that declared `content`)
     * and `create_product` (make one draft product from `payload`; for a site
     * that declared `product_command`, only while observe mode is off and
     * editing the site from Seller 360 is on). There is no webhook, so poll
     * (see `Site::recover()`).
     *
     * @param string|null $state `pending` (the only value; the server's default).
     * @return array<int, array<string, mixed>> Commands `{command, action, rows, payload, state, reason, outcome, created_at}`.
     */
    public function listProductCommands(?string $state = null): array
    {
        return $this->request('GET', '/v1/site/product-commands', ['state' => $state]);
    }

    /**
     * Answers a product command (`POST /v1/site/product-commands/{command}/result`).
     *
     * For `send_content` with `done`, pass the products' content (a list of
     * `SiteProductContent`: `group`, `title`, `description`, `brand`,
     * `categories`, `images`, `attributes`, `weight`, `dimensions`, `url`,
     * `variants`); at most 100 products and 500 variants. For
     * `create_product` with `done`, pass the answer array `['product' =>
     * ['group' => ..., 'url' => ...], 'rows' => [['key' => ..., 'id' => ...]]]`
     * (the made product and the row made for each variant `key`). With
     * `refused`, pass the formal Persian reason. Sending the same answer
     * again with the same key returns the same result.
     *
     * @param string                               $command Command id (`pcmd_...`).
     * @param string                               $status  `done` or `refused`.
     * @param array<int|string, mixed>|string|null $payload Products, or `['product' => ..., 'rows' => ...]`,
     *                                                      for `done`; the reason for `refused`.
     * @param string|null                          $key     Idempotency key, or null for a random one.
     * @return array<string, mixed> The command row, with `outcome` (`collected`, `missing`,
     *                              `dropped`; for `create_product`: `paired`, `held`, `product`).
     */
    public function postProductCommandResult(string $command, string $status, $payload = null, ?string $key = null): array
    {
        $body = ['status' => $status];
        if (is_string($payload)) {
            $body['reason'] = $payload;
        } elseif (is_array($payload) && (array_key_exists('product', $payload) || array_key_exists('rows', $payload))) {
            if (isset($payload['product'])) {
                $body['product'] = $payload['product'];
            }
            if (isset($payload['rows']) && is_array($payload['rows'])) {
                $body['rows'] = array_values($payload['rows']);
            }
        } elseif (is_array($payload)) {
            $body['products'] = array_values($payload);
        }
        return $this->request(
            'POST',
            '/v1/site/product-commands/' . rawurlencode($command) . '/result',
            null,
            $body,
            $key
        );
    }

    // --- Internals ------------------------------------------------------------------------------

    /**
     * Turns an answer into `data`, or throws the right error.
     *
     * @param Response $response The final answer.
     * @return mixed
     */
    private function answer(Response $response)
    {
        $status = $response->getStatus();
        $decoded = json_decode($response->getBody(), true);
        if (!is_array($decoded)) {
            if ($status === 429) {
                throw new RateLimitError('rate_limited', '', 429, '', [], null, '', self::retryAfter($response));
            }
            throw new TransportError(
                'The server answered HTTP ' . $status . ' without the API\'s JSON.'
            );
        }
        if (isset($decoded['status']) && $decoded['status'] === 'error') {
            $error = isset($decoded['error']) && is_array($decoded['error']) ? $decoded['error'] : [];
            throw ApiError::fromAnswer($status, $error, self::retryAfter($response));
        }
        if ($status < 200 || $status >= 300 || !isset($decoded['status']) || $decoded['status'] !== 'ok') {
            throw new ApiError('unexpected_answer', 'Unexpected answer (HTTP ' . $status . ').', $status);
        }
        $data = array_key_exists('data', $decoded) ? $decoded['data'] : null;
        if (array_key_exists('has_more', $decoded)) {
            return ['data' => $data, 'hasMore' => (bool) $decoded['has_more']];
        }
        if (array_key_exists('pager', $decoded)) {
            return ['data' => $data, 'pager' => $decoded['pager']];
        }
        return $data;
    }

    /**
     * Seconds to wait before retry number `$attempt` (0-based).
     *
     * @param int           $attempt  Retries done so far.
     * @param Response|null $response The answer that failed, if any.
     * @return float
     */
    private function delay(int $attempt, ?Response $response): float
    {
        if ($response !== null && in_array($response->getStatus(), [409, 429], true)) {
            $wait = self::retryAfter($response);
            if ($wait !== null) {
                return min($wait, 60.0);
            }
        }
        return 0.5 * (2 ** $attempt) + mt_rand(0, 250) / 1000;
    }

    /**
     * The `Retry-After` header in seconds, or null when absent or not a number.
     *
     * @param Response $response Answer.
     * @return float|null
     */
    private static function retryAfter(Response $response): ?float
    {
        $value = $response->getHeader('Retry-After');
        if ($value === null || !is_numeric(trim($value))) {
            return null;
        }
        return max(0.0, (float) trim($value));
    }

    /**
     * Whether a call sends an `Idempotency-Key`.
     *
     * @param string $method HTTP method.
     * @param string $path   Path.
     * @return bool
     */
    private static function needsKey(string $method, string $path): bool
    {
        if ($method !== 'POST' && $method !== 'PUT') {
            return false;
        }
        return !($method === 'POST' && $path === '/v1/site/availability');
    }

    /**
     * A random UUID4 as 32 hex characters.
     *
     * @return string
     */
    public static function newKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return bin2hex($bytes);
    }

    /**
     * JSON-encodes a body (UTF-8 kept as is).
     *
     * @param mixed $body Body.
     * @return string
     */
    private static function encode($body): string
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \InvalidArgumentException('The request body cannot be JSON-encoded: ' . json_last_error_msg());
        }
        return $json;
    }

    /**
     * Normalises lines into a JSON list of `{row, quantity, ...}` with a string row.
     *
     * @param array<int, array<string, mixed>> $lines Lines.
     * @return array<int, array<string, mixed>>
     */
    private static function lines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (isset($line['row'])) {
                $line['row'] = (string) $line['row'];
            }
            $out[] = $line;
        }
        return $out;
    }

    /**
     * Makes sure a list answer has the `{data, pager}` shape.
     *
     * @param mixed $answer Result of `request()`.
     * @return array{data: array<int, array<string, mixed>>, pager: array<string, int>|null}
     */
    private static function withPager($answer): array
    {
        if (is_array($answer) && array_key_exists('pager', $answer) && array_key_exists('data', $answer)) {
            return $answer;
        }
        return ['data' => is_array($answer) ? $answer : [], 'pager' => null];
    }
}
