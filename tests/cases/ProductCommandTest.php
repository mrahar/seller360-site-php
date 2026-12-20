<?php

declare(strict_types=1);

use Seller360Site\ApiError;
use Seller360Site\ContentLimitError;
use Seller360Site\Refusal;
use Seller360Site\Site;
use Seller360Site\Store\MemoryStore;
use Seller360Site\Store\Store;
use Seller360Site\Transport\Response;

/**
 * A MemoryStore that records the keys it was locked with.
 */
final class LockRecordingStore implements Store
{
    /** @var MemoryStore */
    private $inner;

    /** @var string[] */
    public $locks = [];

    public function __construct()
    {
        $this->inner = new MemoryStore();
    }

    public function get(string $key): ?int
    {
        return $this->inner->get($key);
    }

    public function set(string $key, int $value): void
    {
        $this->inner->set($key, $value);
    }

    public function lock(string $key, callable $fn)
    {
        $this->locks[] = $key;
        return $this->inner->lock($key, $fn);
    }

    public function seen(string $eventId): bool
    {
        return $this->inner->seen($eventId);
    }

    public function markSeen(string $eventId): void
    {
        $this->inner->markSeen($eventId);
    }
}

/**
 * A Site with only onStock and onProductContent, on a fake transport.
 *
 * @param FakeTransport $transport Transport.
 * @param callable      $content   The onProductContent callback.
 * @param Store|null    $store     Store.
 * @return Site
 */
function contentSite(FakeTransport $transport, callable $content, ?Store $store = null): Site
{
    return new Site(fakeClient($transport), $store !== null ? $store : new MemoryStore(), [
        'onStock' => static function (): void {
        },
        'onProductContent' => $content,
    ]);
}

/**
 * The server's answer to a `done` result.
 *
 * @param string   $id        Command id.
 * @param string[] $rows      Requested rows.
 * @param string[] $collected Rows whose content arrived.
 * @return Response
 */
function contentDone(string $id, array $rows, array $collected): Response
{
    return FakeTransport::ok([
        'command' => $id,
        'action' => 'send_content',
        'rows' => $rows,
        'state' => 'done',
        'reason' => null,
        'outcome' => ['collected' => $collected, 'missing' => array_values(array_diff($rows, $collected)), 'dropped' => new stdClass()],
        'created_at' => '2026-12-20T10:02:11+03:30',
    ]);
}

test('listProductCommands: GET /v1/site/product-commands with an optional state', function (): void {
    $row = ['command' => 'pcmd_1', 'action' => 'send_content', 'rows' => ['1201'], 'state' => 'pending',
        'reason' => null, 'outcome' => null, 'created_at' => '2026-12-20T10:02:11+03:30'];
    $t = (new FakeTransport())->push(FakeTransport::ok([$row]))->push(FakeTransport::ok([]));
    $c = fakeClient($t);
    Assert::same([$row], $c->listProductCommands());
    $c->listProductCommands('pending');
    Assert::same('GET', $t->requests[0]['method']);
    Assert::same('/v1/site/product-commands', $t->requests[0]['path']);
    Assert::same([], $t->requests[0]['query']);
    Assert::same(['state' => 'pending'], $t->requests[1]['query']);
    Assert::true(!isset($t->requests[0]['headers']['Idempotency-Key']), 'no key on a read');
});

test('postProductCommandResult: done sends products, refused sends the reason, keys as given', function (): void {
    $t = (new FakeTransport())->push(FakeTransport::ok([]))->push(FakeTransport::ok([]))->push(FakeTransport::ok([]));
    $c = fakeClient($t);
    $c->postProductCommandResult('pcmd/1', 'done', [5 => ['group' => '120', 'title' => 'کلید']], 'k-done');
    $c->postProductCommandResult('pcmd_2', 'refused', 'اطلاعات این کالاها در سایت موجود نیست.', 'k-refused');
    $c->postProductCommandResult('pcmd_3', 'done', []);
    Assert::same('POST', $t->requests[0]['method']);
    Assert::same('/v1/site/product-commands/pcmd%2F1/result', $t->requests[0]['rawPath']);
    Assert::same(['status' => 'done', 'products' => [['group' => '120', 'title' => 'کلید']]], $t->requests[0]['body']);
    Assert::same('k-done', $t->requests[0]['headers']['Idempotency-Key']);
    Assert::same(['status' => 'refused', 'reason' => 'اطلاعات این کالاها در سایت موجود نیست.'], $t->requests[1]['body']);
    Assert::same('k-refused', $t->requests[1]['headers']['Idempotency-Key']);
    Assert::same('{"status":"done","products":[]}', $t->requests[2]['rawBody']);
    Assert::true((bool) preg_match('/^[0-9a-f]{32}$/', $t->requests[2]['headers']['Idempotency-Key']), 'random key');
});

test('runProductCommand: simple and variable products are posted done with key pcmd-result-<id>', function (): void {
    $t = new FakeTransport();
    $t->on('POST', '/v1/site/product-commands/pcmd_a/result', static function (): Response {
        return contentDone('pcmd_a', ['77', '1201', '1202'], ['77', '1201', '1202']);
    });
    $store = new LockRecordingStore();
    $seen = [];
    $products = [
        ['group' => '77', 'title' => 'چسب برق', 'images' => ['https://shop.example.ir/77.jpg'], 'weight' => 40],
        ['group' => '120', 'title' => 'کلید کولر', 'categories' => [['لوازم برقی', 'کلید و پریز']],
            'dimensions' => ['length' => 12, 'width' => 8, 'height' => 4],
            'variants' => [
                ['id' => '1201', 'title' => 'سفید', 'attributes' => ['رنگ' => 'سفید']],
                ['id' => '1202', 'title' => 'مشکی', 'attributes' => ['رنگ' => 'مشکی']],
            ]],
    ];
    $site = contentSite($t, static function (array $rows) use (&$seen, $products): array {
        $seen[] = $rows;
        return $products;
    }, $store);
    $answer = $site->runProductCommand(['command' => 'pcmd_a', 'action' => 'send_content', 'rows' => ['77', 1201, '1202'], 'state' => 'pending']);
    Assert::same([['77', '1201', '1202']], $seen, 'rows passed as strings');
    Assert::same(['product_command:pcmd_a'], $store->locks);
    $posts = $t->to('POST', '/v1/site/product-commands/pcmd_a/result');
    Assert::same(1, count($posts));
    Assert::same(['status' => 'done', 'products' => $products], $posts[0]['body']);
    Assert::same('pcmd-result-pcmd_a', $posts[0]['headers']['Idempotency-Key']);
    Assert::same('done', $answer['state']);
    Assert::same(['77', '1201', '1202'], $answer['outcome']['collected']);
});

test('runProductCommand: Refusal posts refused with key pcmd-refused-<id>, cut to 300 characters', function (): void {
    $t = new FakeTransport();
    $t->on('POST', '/v1/site/product-commands/pcmd_r/result', static function (): Response {
        return FakeTransport::ok(['command' => 'pcmd_r', 'state' => 'refused', 'reason' => 'x', 'outcome' => null]);
    });
    $site = contentSite($t, static function (): array {
        throw new Refusal(str_repeat('ک', 320));
    });
    $answer = $site->runProductCommand(['command' => 'pcmd_r', 'action' => 'send_content', 'rows' => ['1']]);
    $post = $t->to('POST', '/v1/site/product-commands/pcmd_r/result')[0];
    Assert::same(['status' => 'refused', 'reason' => str_repeat('ک', 300)], $post['body']);
    Assert::same('pcmd-refused-pcmd_r', $post['headers']['Idempotency-Key']);
    Assert::same('refused', $answer['state']);
});

test('runProductCommand: command_closed is success; other errors propagate', function (): void {
    $t = new FakeTransport();
    $t->on('POST', '/v1/site/product-commands/pcmd_c/result', static function (): Response {
        return FakeTransport::error(409, 'command_closed', 'این درخواست بسته شده است.');
    });
    $t->on('POST', '/v1/site/product-commands/pcmd_x/result', static function (): Response {
        return FakeTransport::error(400, 'invalid_result', 'پاسخ نامعتبر است.');
    });
    $site = contentSite($t, static function (): array {
        return [['group' => '1']];
    });
    Assert::same(null, $site->runProductCommand(['command' => 'pcmd_c', 'action' => 'send_content', 'rows' => ['1']]));
    $error = Assert::throws(ApiError::class, function () use ($site): void {
        $site->runProductCommand(['command' => 'pcmd_x', 'action' => 'send_content', 'rows' => ['1']]);
    });
    Assert::same('invalid_result', $error->getErrorCode());
});

test('runProductCommand: over 100 products or 500 variants throws before any request', function (): void {
    $t = new FakeTransport();
    $many = [];
    for ($i = 0; $i < 101; $i++) {
        $many[] = ['group' => (string) $i];
    }
    $site = contentSite($t, static function () use ($many): array {
        return $many;
    });
    $error = Assert::throws(ContentLimitError::class, function () use ($site): void {
        $site->runProductCommand(['command' => 'pcmd_l', 'action' => 'send_content', 'rows' => ['1']]);
    });
    Assert::same(101, $error->getProducts());

    $variants = [];
    for ($i = 0; $i < 501; $i++) {
        $variants[] = ['id' => (string) $i];
    }
    $site = contentSite($t, static function () use ($variants): array {
        return [['group' => 'a', 'variants' => array_slice($variants, 0, 300)], ['group' => 'b', 'variants' => array_slice($variants, 300)]];
    });
    $error = Assert::throws(ContentLimitError::class, function () use ($site): void {
        $site->runProductCommand(['command' => 'pcmd_v', 'action' => 'send_content', 'rows' => ['1']]);
    });
    Assert::same(501, $error->getVariants());
    Assert::true($error instanceof Seller360Site\Seller360Error, 'a library error');
    Assert::same(0, count($t->requests), 'nothing sent');

    // Exactly at the limits is allowed.
    $t->on('POST', '/v1/site/product-commands/pcmd_ok/result', static function (): Response {
        return contentDone('pcmd_ok', ['1'], ['1']);
    });
    $site = contentSite($t, static function () use ($variants): array {
        return [['group' => 'a', 'variants' => array_slice($variants, 0, 500)]];
    });
    Assert::same('done', $site->runProductCommand(['command' => 'pcmd_ok', 'action' => 'send_content', 'rows' => ['1']])['state']);
});

test('runProductCommand: without onProductContent, or for another action, nothing is done', function (): void {
    $h = new Harness();
    Assert::same(null, $h->site->runProductCommand(['command' => 'pcmd_n', 'action' => 'send_content', 'rows' => ['1']]));
    $t = new FakeTransport();
    $called = false;
    $site = contentSite($t, static function () use (&$called): array {
        $called = true;
        return [];
    });
    Assert::same(null, $site->runProductCommand(['command' => 'pcmd_f', 'action' => 'future_action', 'rows' => ['1']]));
    Assert::same(false, $called);
    Assert::same(0, count($h->transport->requests) + count($t->requests));
});

test('recover: answers pending product commands and counts them', function (): void {
    $t = new FakeTransport();
    $t->on('GET', '/v1/site/stock-notices', static function (): Response {
        return FakeTransport::ok([], ['has_more' => false]);
    });
    $t->on('GET', '/v1/site/product-commands', static function (): Response {
        return FakeTransport::ok([
            ['command' => 'pcmd_1', 'action' => 'send_content', 'rows' => ['1201'], 'state' => 'pending', 'reason' => null, 'outcome' => null],
            ['command' => 'pcmd_2', 'action' => 'send_content', 'rows' => ['1202'], 'state' => 'done', 'reason' => null, 'outcome' => null],
            ['command' => 'pcmd_3', 'action' => 'later_action', 'rows' => ['1203'], 'state' => 'pending', 'reason' => null, 'outcome' => null],
        ]);
    });
    $t->on('POST', '/v1/site/product-commands/pcmd_1/result', static function (): Response {
        return contentDone('pcmd_1', ['1201'], ['1201']);
    });
    $asked = [];
    $site = contentSite($t, static function (array $rows) use (&$asked): array {
        $asked[] = $rows;
        return [['group' => '120', 'variants' => [['id' => '1201']]]];
    });
    $counts = $site->recover();
    Assert::same(['stock' => 0, 'prices' => 0, 'commands' => 0, 'productCommands' => 1], $counts);
    Assert::same([['1201']], $asked);
    Assert::same(['state' => 'pending'], $t->to('GET', '/v1/site/product-commands')[0]['query']);
    Assert::same(1, count($t->to('POST', '/v1/site/product-commands/pcmd_1/result')));
    Assert::same(0, count($t->to('GET', '/v1/site/order-commands')), 'no order commands without onOrderCommand');
});

// --- create_product ---------------------------------------------------------------------------

/**
 * A `create_product` command row with two variants.
 *
 * @param string $id Command id.
 * @return array<string, mixed>
 */
function createCommand(string $id): array
{
    $dimensions = ['length' => 12, 'width' => 8, 'height' => 4];
    return [
        'command' => $id, 'action' => 'create_product', 'rows' => [], 'state' => 'pending', 'reason' => null,
        'outcome' => null, 'created_at' => '2026-12-20T10:05:40+03:30',
        'payload' => [
            'product' => [
                'title' => 'کلید کولر نمونه', 'description' => 'کلید کولر با بدنه‌ی پلی‌کربنات و قاب فلزی.',
                'brand' => 'برند نمونه', 'categories' => [['لوازم برقی', 'کلید و پریز']],
                'images' => ['https://dkstatic.example/1.jpg'], 'status' => 'draft',
            ],
            'variants' => [
                ['key' => 'SV-7K2M9Q', 'title' => 'سفید', 'sku' => 'PE1', 'barcode' => '6260000000011',
                    'attributes' => ['رنگ' => 'سفید'], 'image' => '', 'weight' => 120, 'dimensions' => $dimensions,
                    'regular_price' => 1250000],
                ['key' => 'SV-8L3N0R', 'title' => 'مشکی', 'sku' => 'PE2', 'barcode' => '6260000000028',
                    'attributes' => ['رنگ' => 'مشکی'], 'image' => '', 'weight' => 120, 'dimensions' => $dimensions,
                    'regular_price' => null],
            ],
        ],
    ];
}

/**
 * A Site with onStock, onCreateProduct and optionally onProductContent.
 *
 * @param FakeTransport $transport Transport.
 * @param callable      $create    The onCreateProduct callback.
 * @param Store|null    $store     Store.
 * @param callable|null $content   The onProductContent callback.
 * @return Site
 */
function createSite(FakeTransport $transport, callable $create, ?Store $store = null, ?callable $content = null): Site
{
    $callbacks = [
        'onStock' => static function (): void {
        },
        'onCreateProduct' => $create,
    ];
    if ($content !== null) {
        $callbacks['onProductContent'] = $content;
    }
    return new Site(fakeClient($transport), $store !== null ? $store : new MemoryStore(), $callbacks);
}

test('postProductCommandResult: a create_product done sends product and rows; older shapes unchanged', function (): void {
    $t = (new FakeTransport())->push(FakeTransport::ok([]))->push(FakeTransport::ok([]));
    $c = fakeClient($t);
    $answer = ['product' => ['group' => '120', 'url' => 'https://shop.example.ir/wp-admin/post.php?post=120'],
        'rows' => [['key' => 'SV-7K2M9Q', 'id' => '1201']]];
    $c->postProductCommandResult('pcmd_m', 'done', $answer, 'k-made');
    $c->postProductCommandResult('pcmd_n', 'done', ['product' => ['group' => '7']]);
    Assert::same(['status' => 'done'] + $answer, $t->requests[0]['body']);
    Assert::same('k-made', $t->requests[0]['headers']['Idempotency-Key']);
    Assert::same(['status' => 'done', 'product' => ['group' => '7']], $t->requests[1]['body']);
});

test('runProductCommand: create_product makes two variants and posts the rows by key', function (): void {
    $t = new FakeTransport();
    $t->on('POST', '/v1/site/product-commands/pcmd_m/result', static function (): Response {
        return FakeTransport::ok(['command' => 'pcmd_m', 'action' => 'create_product', 'state' => 'done',
            'outcome' => ['paired' => ['1201', '1202'], 'held' => [], 'product' => ['group' => '120']]]);
    });
    $store = new LockRecordingStore();
    $calls = [];
    $site = createSite($t, static function (array $payload, string $command) use (&$calls): array {
        $calls[] = [$payload, $command];
        $rows = [];
        foreach ($payload['variants'] as $i => $variant) {
            $rows[] = ['key' => $variant['key'], 'id' => 1201 + $i];
        }
        return ['product' => ['group' => 120, 'url' => 'https://shop.example.ir/p/120'], 'rows' => $rows];
    }, $store);
    $answer = $site->runProductCommand(createCommand('pcmd_m'));
    Assert::same([[createCommand('pcmd_m')['payload'], 'pcmd_m']], $calls, 'payload and command ID');
    Assert::same(['product_command:pcmd_m'], $store->locks);
    $post = $t->to('POST', '/v1/site/product-commands/pcmd_m/result')[0];
    Assert::same([
        'status' => 'done',
        'product' => ['group' => '120', 'url' => 'https://shop.example.ir/p/120'],
        'rows' => [['key' => 'SV-7K2M9Q', 'id' => '1201'], ['key' => 'SV-8L3N0R', 'id' => '1202']],
    ], $post['body']);
    Assert::same('pcmd-result-pcmd_m', $post['headers']['Idempotency-Key']);
    Assert::same(['1201', '1202'], $answer['outcome']['paired']);
});

test('runProductCommand: a create_product read again is answered with the same product', function (): void {
    $t = new FakeTransport();
    $t->on('POST', '/v1/site/product-commands/pcmd_i/result', static function (): Response {
        return FakeTransport::ok(['state' => 'done']);
    });
    $made = []; // command ID => product, as a shop keeps it on the product.
    $creations = 0;
    $site = createSite($t, static function (array $payload, string $command) use (&$made, &$creations): array {
        if (!isset($made[$command])) {
            $creations++;
            $rows = [];
            foreach ($payload['variants'] as $i => $variant) {
                $rows[] = ['key' => $variant['key'], 'id' => '30' . $i];
            }
            $made[$command] = ['product' => ['group' => '300'], 'rows' => $rows];
        }
        return $made[$command];
    });
    $site->runProductCommand(createCommand('pcmd_i'));
    $site->runProductCommand(createCommand('pcmd_i'));
    Assert::same(1, $creations);
    $posts = $t->to('POST', '/v1/site/product-commands/pcmd_i/result');
    Assert::same($posts[0]['body'], $posts[1]['body']);
    Assert::same('pcmd-result-pcmd_i', $posts[1]['headers']['Idempotency-Key']);
});

test('runProductCommand: a create_product Refusal posts refused with key pcmd-refused-<id>', function (): void {
    $t = new FakeTransport();
    $t->on('POST', '/v1/site/product-commands/pcmd_q/result', static function (): Response {
        return FakeTransport::ok(['command' => 'pcmd_q', 'state' => 'refused']);
    });
    $site = createSite($t, static function (): array {
        throw new Refusal('ساخت کالا در این سایت امکان‌پذیر نیست.');
    });
    $answer = $site->runProductCommand(createCommand('pcmd_q'));
    $post = $t->to('POST', '/v1/site/product-commands/pcmd_q/result')[0];
    Assert::same(['status' => 'refused', 'reason' => 'ساخت کالا در این سایت امکان‌پذیر نیست.'], $post['body']);
    Assert::same('pcmd-refused-pcmd_q', $post['headers']['Idempotency-Key']);
    Assert::same('refused', $answer['state']);
});

test('runProductCommand: create_product command_closed is success; a return without product.group throws', function (): void {
    $t = new FakeTransport();
    $t->on('POST', '/v1/site/product-commands/pcmd_cc/result', static function (): Response {
        return FakeTransport::error(409, 'command_closed', 'این درخواست بسته شده است.');
    });
    $site = createSite($t, static function (): array {
        return ['product' => ['group' => '1'], 'rows' => []];
    });
    Assert::same(null, $site->runProductCommand(createCommand('pcmd_cc')));
    $bad = createSite($t, static function (): array {
        return ['rows' => []];
    });
    Assert::throws(UnexpectedValueException::class, function () use ($bad): void {
        $bad->runProductCommand(createCommand('pcmd_bad'));
    });
    Assert::same(1, count($t->requests), 'nothing sent for the bad return');
});

test('runProductCommand: dispatch by action, each callback only for its own, unknown skipped', function (): void {
    $t = new FakeTransport();
    $contentOnly = contentSite($t, static function (): array {
        throw new RuntimeException('not for create_product');
    });
    Assert::same(null, $contentOnly->runProductCommand(createCommand('pcmd_1')));
    $created = [];
    $createOnly = createSite($t, static function (array $payload, string $command) use (&$created): array {
        $created[] = $command;
        return [];
    });
    Assert::same(null, $createOnly->runProductCommand(['command' => 'pcmd_2', 'action' => 'send_content', 'rows' => ['1']]));
    Assert::same(null, $createOnly->runProductCommand(['command' => 'pcmd_3', 'action' => 'future_action', 'rows' => []]));
    Assert::same([], $created);
    Assert::same(0, count($t->requests));
});

test('recover: runs create_product and send_content commands whose callbacks are set', function (): void {
    $routes = static function (FakeTransport $t): void {
        $t->on('GET', '/v1/site/stock-notices', static function (): Response {
            return FakeTransport::ok([], ['has_more' => false]);
        });
        $t->on('GET', '/v1/site/product-commands', static function (): Response {
            return FakeTransport::ok([
                ['command' => 'pcmd_1', 'action' => 'send_content', 'rows' => ['1201'], 'state' => 'pending'],
                createCommand('pcmd_2'),
                ['command' => 'pcmd_3', 'action' => 'later_action', 'rows' => [], 'state' => 'pending'],
            ]);
        });
        foreach (['pcmd_1', 'pcmd_2'] as $id) {
            $t->on('POST', '/v1/site/product-commands/' . $id . '/result', static function (): Response {
                return FakeTransport::ok(['state' => 'done']);
            });
        }
    };
    $make = static function (): array {
        return ['product' => ['group' => '9'], 'rows' => []];
    };
    $t = new FakeTransport();
    $routes($t);
    $site = createSite($t, $make, null, static function (): array {
        return [['group' => '120']];
    });
    Assert::same(['stock' => 0, 'prices' => 0, 'commands' => 0, 'productCommands' => 2], $site->recover());

    // With only onCreateProduct, send_content commands are left alone.
    $t2 = new FakeTransport();
    $routes($t2);
    Assert::same(1, createSite($t2, $make)->recover()['productCommands']);
    Assert::same(0, count($t2->to('POST', '/v1/site/product-commands/pcmd_1/result')));
    Assert::same(1, count($t2->to('POST', '/v1/site/product-commands/pcmd_2/result')));
});
