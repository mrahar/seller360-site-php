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
