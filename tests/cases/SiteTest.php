<?php

declare(strict_types=1);

use Seller360Site\ApiError;
use Seller360Site\Refusal;
use Seller360Site\ShortError;
use Seller360Site\SignatureError;
use Seller360Site\Site;
use Seller360Site\Store\MemoryStore;
use Seller360Site\Webhook;

/**
 * A Site on a fake transport, with recording callbacks.
 */
final class Harness
{
    /** @var FakeTransport */
    public $transport;

    /** @var MemoryStore */
    public $store;

    /** @var Site */
    public $site;

    /** @var array<int, array<int, mixed>> */
    public $stock = [];

    /** @var array<int, array<int, mixed>> */
    public $prices = [];

    /** @var array<int, array<string, mixed>> */
    public $commands = [];

    /** @var array<int, array<string, mixed>> */
    public $shorts = [];

    /** @var callable|null */
    public $commandHandler;

    /**
     * @param array<string, bool> $with Which optional callbacks to wire.
     */
    public function __construct(array $with = ['onPrice' => true, 'onOrderCommand' => true, 'onOrderShort' => true])
    {
        $this->transport = new FakeTransport();
        $this->store = new MemoryStore();
        $callbacks = [
            'onStock' => function (string $row, int $quantity, int $version): void {
                $this->stock[] = [$row, $quantity, $version];
            },
        ];
        if (!empty($with['onPrice'])) {
            $callbacks['onPrice'] = function (string $row, array $price, int $version): void {
                $this->prices[] = [$row, $price, $version];
            };
        }
        if (!empty($with['onOrderCommand'])) {
            $callbacks['onOrderCommand'] = function (array $command): void {
                $this->commands[] = $command;
                if ($this->commandHandler !== null) {
                    ($this->commandHandler)($command);
                }
            };
        }
        if (!empty($with['onOrderShort'])) {
            $callbacks['onOrderShort'] = function (array $event): void {
                $this->shorts[] = $event;
            };
        }
        $client = fakeClient($this->transport);
        $this->site = new Site($client, $this->store, $callbacks, ['clock' => static function (): int {
            return 1762930000;
        }]);
        $ack = static function (array $r): Seller360Site\Transport\Response {
            return FakeTransport::ok(['applied' => true, 'current_version' => $r['body']['version']]);
        };
        $this->transport->on('POST', '/v1/site/stock-notices/ack', $ack);
        $this->transport->on('POST', '/v1/site/prices/ack', $ack);
    }
}

test('applyStock: newer version applies, stores and acks', function (): void {
    $h = new Harness();
    $applied = $h->site->applyStock(['notice_id' => 77, 'row' => '1201', 'version' => 3, 'quantity' => 4]);
    Assert::same(true, $applied);
    Assert::same([['1201', 4, 3]], $h->stock);
    Assert::same(3, $h->store->get('stock:1201'));
    $acks = $h->transport->to('POST', '/v1/site/stock-notices/ack');
    Assert::same([['row' => '1201', 'version' => 3]], [$acks[0]['body']]);
});

test('applyStock: older or equal version does not call onStock but acks', function (): void {
    $h = new Harness();
    $h->store->set('stock:1201', 5);
    Assert::same(false, $h->site->applyStock(['notice_id' => 80, 'row' => '1201', 'version' => 5, 'quantity' => 9]));
    Assert::same(false, $h->site->applyStock(['notice_id' => 81, 'row' => '1201', 'version' => 4, 'quantity' => 9]));
    Assert::same([], $h->stock);
    Assert::same(5, $h->store->get('stock:1201'));
    Assert::same(2, count($h->transport->to('POST', '/v1/site/stock-notices/ack')), 'stale versions acked too');
});

test('applyStock: does not move last_notice (only recover does)', function (): void {
    $h = new Harness();
    $h->site->applyStock(['notice_id' => 77, 'row' => '1', 'version' => 1, 'quantity' => 1]);
    Assert::same(null, $h->store->get('last_notice'));
    $h->store->set('last_notice', 40);
    $h->site->applyStock(['notice_id' => 90, 'row' => '2', 'version' => 1, 'quantity' => 1]);
    Assert::same(40, $h->store->get('last_notice'));
});

test('recover: a webhook does not move the cursor past a lost notice', function (): void {
    $h = new Harness(['onPrice' => false, 'onOrderCommand' => false]);
    $h->store->set('last_notice', 40);
    // Notice 41 (row A) was lost; 42 (row B) arrives by webhook.
    $h->site->applyStock(['notice_id' => 42, 'row' => 'B', 'version' => 1, 'quantity' => 2]);
    Assert::same(40, $h->store->get('last_notice'));
    $h->transport->on('GET', '/v1/site/stock-notices', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([
            ['notice_id' => 41, 'row' => 'A', 'version' => 1, 'quantity' => 5, 'acked' => false],
            ['notice_id' => 42, 'row' => 'B', 'version' => 1, 'quantity' => 2, 'acked' => true],
        ], ['has_more' => false]);
    });
    Assert::same(2, $h->site->recover()['stock']);
    Assert::same('40', $h->transport->to('GET', '/v1/site/stock-notices')[0]['query']['after']);
    Assert::same([['B', 2, 1], ['A', 5, 1]], $h->stock, '42 is stale on the second read');
    Assert::same(42, $h->store->get('last_notice'));
});

test('recover: the cursor stops at the last applied notice', function (): void {
    $h = new Harness(['onPrice' => false, 'onOrderCommand' => false]);
    $h->transport->on('GET', '/v1/site/stock-notices', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([
            ['notice_id' => 5, 'row' => 'a', 'version' => 1, 'quantity' => 1],
            ['notice_id' => 6, 'row' => 'b', 'version' => 1, 'quantity' => 1],
        ], ['has_more' => false]);
    });
    $h->transport->on('POST', '/v1/site/stock-notices/ack', static function (array $r): Seller360Site\Transport\Response {
        return $r['body']['row'] === 'b' ? FakeTransport::error(400, 'invalid_parameter') : FakeTransport::ok([]);
    });
    Assert::throws(ApiError::class, function () use ($h): void {
        $h->site->recover();
    });
    Assert::same(5, $h->store->get('last_notice'));
});

test('applyStock: a failing onStock neither stores nor acks', function (): void {
    $h = new Harness();
    $site = new Site(fakeClient($h->transport), $h->store, ['onStock' => static function (): void {
        throw new RuntimeException('database down');
    }]);
    Assert::throws(RuntimeException::class, function () use ($site): void {
        $site->applyStock(['notice_id' => 1, 'row' => '1', 'version' => 1, 'quantity' => 1]);
    });
    Assert::same(null, $h->store->get('stock:1'));
    Assert::same(0, count($h->transport->requests));
});

test('applyPrice: maps the price, applies newer, acks every version', function (): void {
    $h = new Harness();
    $data = ['row' => '1201', 'version' => 5, 'regular_price' => 12500000, 'sale_price' => null,
        'sale_from' => null, 'sale_to' => '2026-12-08T00:00:00+03:30'];
    Assert::same(true, $h->site->applyPrice($data));
    Assert::same(false, $h->site->applyPrice($data));
    Assert::same([['1201', ['regularPrice' => 12500000, 'salePrice' => null, 'saleFrom' => null,
        'saleTo' => '2026-12-08T00:00:00+03:30'], 5]], $h->prices);
    Assert::same(2, count($h->transport->to('POST', '/v1/site/prices/ack')));
    Assert::same(5, $h->store->get('price:1201'));
});

test('toSiteCurrency: IRR, IRT, IRHR, IRHT with integer division', function (): void {
    Assert::same(12345, Site::toSiteCurrency(12345, 'IRR'));
    Assert::same(1234, Site::toSiteCurrency(12345, 'IRT'));
    Assert::same(12, Site::toSiteCurrency(12345, 'IRHR'));
    Assert::same(1, Site::toSiteCurrency(12345, 'irht'));
    Assert::same(null, Site::toSiteCurrency(null, 'IRT'));
    Assert::throws(InvalidArgumentException::class, function (): void {
        Site::toSiteCurrency(10, 'USD');
    });
});

test('runCommand: ship with lines null ships the remaining units with ref cmd-<id>', function (): void {
    $h = new Harness();
    $h->transport->on('GET', '/v1/site/orders/1001', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok(['order' => '1001', 'short' => false, 'lines' => [
            ['row' => '1201', 'quantity' => 3, 'shipped' => 1, 'cancelled' => 0, 'returned' => 0, 'short' => false, 'held' => true],
            ['row' => '1202', 'quantity' => 2, 'shipped' => 1, 'cancelled' => 1, 'returned' => 0, 'short' => false, 'held' => true],
            ['row' => '1203', 'quantity' => 4, 'shipped' => 0, 'cancelled' => 1, 'returned' => 0, 'short' => false, 'held' => true],
        ], 'amounts' => []]);
    });
    $h->transport->on('POST', '/v1/site/orders/1001/ship', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok(['order' => '1001', 'ref' => 'cmd-cmd_1', 'kind' => 'ship']);
    });
    $h->transport->on('POST', '/v1/site/order-commands/cmd_1/result', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok(['command' => 'cmd_1', 'state' => 'done']);
    });
    $result = $h->site->runCommand(['command' => 'cmd_1', 'order' => '1001', 'action' => 'ship', 'lines' => null]);
    Assert::same('done', $result);
    Assert::same([['command' => 'cmd_1', 'order' => '1001', 'action' => 'ship', 'lines' => null]], $h->commands);
    $ship = $h->transport->to('POST', '/v1/site/orders/1001/ship');
    Assert::same(1, count($ship));
    Assert::same(['ref' => 'cmd-cmd_1', 'lines' => [['row' => '1201', 'quantity' => 2], ['row' => '1203', 'quantity' => 3]]], $ship[0]['body']);
    Assert::same('cmd-ship-cmd_1', $ship[0]['headers']['Idempotency-Key']);
    $result = $h->transport->to('POST', '/v1/site/order-commands/cmd_1/result');
    Assert::same(['status' => 'done'], $result[0]['body']);
    $paths = array_map(static function (array $r): string {
        return $r['method'] . ' ' . $r['path'];
    }, $h->transport->requests);
    Assert::same(['GET /v1/site/orders/1001', 'POST /v1/site/orders/1001/ship', 'POST /v1/site/order-commands/cmd_1/result'], $paths);
});

test('runCommand: ship with lines ships them as given', function (): void {
    $h = new Harness();
    $h->transport->on('POST', '/v1/site/orders/1001/ship', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    $h->transport->on('POST', '/v1/site/order-commands/cmd_2/result', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    $h->site->runCommand(['command' => 'cmd_2', 'order' => '1001', 'action' => 'ship', 'lines' => [['row' => '1201', 'quantity' => 1]]]);
    Assert::same([['row' => '1201', 'quantity' => 1]], $h->transport->to('POST', '/v1/site/orders/1001/ship')[0]['body']['lines']);
    Assert::same(0, count($h->transport->to('GET', '/v1/site/orders/1001')));
});

test('runCommand: cancel uses key cmd-cancel-<id>', function (): void {
    $h = new Harness();
    $h->transport->on('POST', '/v1/site/orders/1001/cancel', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok(['order' => '1001', 'cancelled' => ['1201' => 2]]);
    });
    $h->transport->on('POST', '/v1/site/order-commands/cmd_3/result', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    Assert::same('done', $h->site->runCommand(['command' => 'cmd_3', 'order' => '1001', 'action' => 'cancel', 'lines' => null]));
    $cancel = $h->transport->to('POST', '/v1/site/orders/1001/cancel')[0];
    Assert::same('cmd-cancel-cmd_3', $cancel['headers']['Idempotency-Key']);
    Assert::same('{}', $cancel['rawBody']);
});

test('runCommand: Refusal posts refused with the reason and reports nothing', function (): void {
    $h = new Harness();
    $h->commandHandler = static function (): void {
        throw new Refusal('این سفارش پیش‌تر در سایت لغو شده است.');
    };
    $h->transport->on('POST', '/v1/site/order-commands/cmd_4/result', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    Assert::same('refused', $h->site->runCommand(['command' => 'cmd_4', 'order' => '1001', 'action' => 'ship', 'lines' => null]));
    Assert::same(1, count($h->transport->requests), 'only the result');
    Assert::same(['status' => 'refused', 'reason' => 'این سفارش پیش‌تر در سایت لغو شده است.'], $h->transport->requests[0]['body']);
});

test('runCommand: command_closed is treated as success; other errors propagate', function (): void {
    $h = new Harness();
    $h->transport->on('POST', '/v1/site/orders/1001/cancel', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    $h->transport->on('POST', '/v1/site/order-commands/cmd_5/result', static function (): Seller360Site\Transport\Response {
        return FakeTransport::error(409, 'command_closed', 'این دستور بسته شده است.');
    });
    Assert::same('done', $h->site->runCommand(['command' => 'cmd_5', 'order' => '1001', 'action' => 'cancel', 'lines' => null]));

    $h->transport->on('POST', '/v1/site/order-commands/cmd_6/result', static function (): Seller360Site\Transport\Response {
        return FakeTransport::error(404, 'command_not_found', 'دستور پیدا نشد.');
    });
    Assert::throws(ApiError::class, function () use ($h): void {
        $h->site->runCommand(['command' => 'cmd_6', 'order' => '1001', 'action' => 'cancel', 'lines' => null]);
    });
});

test('runCommand: result keys are cmd-result-<status>-<id>', function (): void {
    $h = new Harness();
    $h->transport->on('POST', '/v1/site/orders/7/cancel', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    foreach (['c7', 'c8'] as $id) {
        $h->transport->on('POST', '/v1/site/order-commands/' . $id . '/result', static function (): Seller360Site\Transport\Response {
            return FakeTransport::ok([]);
        });
    }
    $h->site->runCommand(['command' => 'c7', 'order' => '7', 'action' => 'cancel', 'lines' => null]);
    $h->commandHandler = static function (): void {
        throw new Refusal('این سفارش لغو شده است.');
    };
    $h->site->runCommand(['command' => 'c8', 'order' => '7', 'action' => 'cancel', 'lines' => null]);
    Assert::same('cmd-result-done-c7', $h->transport->to('POST', '/v1/site/order-commands/c7/result')[0]['headers']['Idempotency-Key']);
    Assert::same('cmd-result-refused-c8', $h->transport->to('POST', '/v1/site/order-commands/c8/result')[0]['headers']['Idempotency-Key']);
});

/**
 * Runs the "result post fails once" scenario on a store and checks the shop
 * action runs once while the reports are finished on the retry.
 *
 * @param Harness                    $h     Harness.
 * @param Seller360Site\Store\Store $store Store under test.
 * @return void
 */
function checkCommandRetry(Harness $h, Seller360Site\Store\Store $store): void
{
    $site = new Site(fakeClient($h->transport), $store, [
        'onStock' => static function (): void {
        },
        'onOrderCommand' => function (array $command) use ($h): void {
            $h->commands[] = $command;
        },
    ]);
    $failOnce = true;
    $h->transport->on('POST', '/v1/site/orders/7/ship', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    $h->transport->on('POST', '/v1/site/order-commands/c9/result', static function () use (&$failOnce): Seller360Site\Transport\Response {
        if ($failOnce) {
            $failOnce = false;
            return FakeTransport::error(400, 'invalid_parameter');
        }
        return FakeTransport::ok([]);
    });
    $command = ['command' => 'c9', 'order' => '7', 'action' => 'ship', 'lines' => [['row' => '9', 'quantity' => 1]]];
    Assert::throws(ApiError::class, function () use ($site, $command): void {
        $site->runCommand($command);
    });
    Assert::same(1, $store->get('command_done:c9'), 'kept after the failure');
    Assert::same('done', $site->runCommand($command));
    Assert::same(1, count($h->commands), 'the shop action ran once');
    $keys = array_map(static function (array $r): string {
        return $r['headers']['Idempotency-Key'];
    }, $h->transport->requests);
    Assert::same(['cmd-ship-c9', 'cmd-result-done-c9', 'cmd-ship-c9', 'cmd-result-done-c9'], $keys);
}

test('runCommand: a failed result post does not run the shop action again (MemoryStore)', function (): void {
    $h = new Harness();
    checkCommandRetry($h, $h->store);
});

test('runCommand: a failed result post does not run the shop action again (PdoStore on SQLite)', function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "        (skipped: pdo_sqlite missing)\n";
        return;
    }
    checkCommandRetry(new Harness(), new Seller360Site\Store\PdoStore(new PDO('sqlite::memory:')));
});

test('recover: pages stock notices until hasMore is false', function (): void {
    $h = new Harness(['onPrice' => false, 'onOrderCommand' => false]);
    $h->store->set('last_notice', 10);
    $pages = [
        10 => [[['notice_id' => 11, 'row' => 'a', 'version' => 1, 'quantity' => 1, 'acked' => false],
            ['notice_id' => 12, 'row' => 'b', 'version' => 1, 'quantity' => 2, 'acked' => false]], true],
        12 => [[['notice_id' => 13, 'row' => 'a', 'version' => 2, 'quantity' => 5, 'acked' => false]], false],
    ];
    $h->transport->on('GET', '/v1/site/stock-notices', static function (array $r) use ($pages): Seller360Site\Transport\Response {
        $page = $pages[(int) $r['query']['after']];
        return FakeTransport::ok($page[0], ['has_more' => $page[1]]);
    });
    $counts = $h->site->recover();
    Assert::same(['stock' => 3, 'prices' => 0, 'commands' => 0, 'productCommands' => 0], $counts);
    $reads = $h->transport->to('GET', '/v1/site/stock-notices');
    Assert::same(['10', '12'], [$reads[0]['query']['after'], $reads[1]['query']['after']]);
    Assert::same('200', $reads[0]['query']['limit']);
    Assert::same([['a', 1, 1], ['b', 2, 1], ['a', 5, 2]], $h->stock);
    Assert::same(13, $h->store->get('last_notice'));
    Assert::same(0, count($h->transport->to('GET', '/v1/site/prices')), 'no prices without onPrice');
    Assert::same(0, count($h->transport->to('GET', '/v1/site/order-commands')), 'no commands without onOrderCommand');
    Assert::same(0, count($h->transport->to('GET', '/v1/site/product-commands')), 'no product commands without onProductContent');
});

test('recover: prices are all read first, then acknowledged; commands run', function (): void {
    $h = new Harness();
    $h->transport->on('GET', '/v1/site/stock-notices', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([], ['has_more' => false]);
    });
    $h->transport->on('GET', '/v1/site/prices', static function (array $r): Seller360Site\Transport\Response {
        $page = (int) $r['query']['page'];
        $item = ['row' => 'r' . $page, 'version' => $page, 'regular_price' => 1000 * $page, 'sale_price' => null,
            'sale_from' => null, 'sale_to' => null];
        return FakeTransport::ok([$item], ['pager' => ['page' => $page, 'item_per_page' => 1, 'total_pages' => 3, 'total_rows' => 3]]);
    });
    $h->transport->on('GET', '/v1/site/order-commands', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([['command' => 'cmd_9', 'order' => '1001', 'action' => 'cancel', 'lines' => null,
            'state' => 'pending', 'reason' => null, 'created_at' => '2026-11-30T10:02:11+03:30']]);
    });
    $h->transport->on('POST', '/v1/site/orders/1001/cancel', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    $h->transport->on('POST', '/v1/site/order-commands/cmd_9/result', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    $counts = $h->site->recover();
    Assert::same(['stock' => 0, 'prices' => 3, 'commands' => 1, 'productCommands' => 0], $counts);
    $sequence = [];
    foreach ($h->transport->requests as $r) {
        if ($r['path'] === '/v1/site/prices') {
            $sequence[] = 'read' . $r['query']['page'];
            Assert::same('1', $r['query']['pending']);
        } elseif ($r['path'] === '/v1/site/prices/ack') {
            $sequence[] = 'ack' . $r['body']['version'];
        }
    }
    Assert::same(['read1', 'read2', 'read3', 'ack1', 'ack2', 'ack3'], $sequence);
    Assert::same(3, count($h->prices));
    Assert::same('cmd_9', $h->commands[0]['command']);
});

test('syncRows: 1201 rows go as 500/500/201, written is summed, site counts are the last', function (): void {
    $h = new Harness();
    $sizes = [];
    $h->transport->on('PUT', '/v1/site/rows', static function (array $r) use (&$sizes): Seller360Site\Transport\Response {
        $n = count($r['body']['rows']);
        $sizes[] = $n;
        return FakeTransport::ok(['written' => $n, 'paired' => 1, 'conflict' => 2, 'unpaired' => 3, 'suggested' => 4]);
    });
    $rows = (static function (): Generator {
        for ($i = 1; $i <= 1201; $i++) {
            yield ['id' => (string) $i, 'title' => 'row ' . $i];
        }
    })();
    $sum = $h->site->syncRows($rows);
    Assert::same([500, 500, 201], $sizes);
    Assert::same(['written' => 1201, 'paired' => 1, 'conflict' => 2, 'unpaired' => 3, 'suggested' => 4], $sum);
    $keys = array_map(static function (array $r): string {
        return $r['headers']['Idempotency-Key'];
    }, $h->transport->requests);
    Assert::same(3, count(array_unique($keys)));
});

test('available: chunks of 500, null for unknown/unpaired/independent, optional cache', function (): void {
    $h = new Harness();
    $calls = [];
    $h->transport->on('POST', '/v1/site/availability', static function (array $r) use (&$calls): Seller360Site\Transport\Response {
        $calls[] = count($r['body']['rows']);
        $out = [];
        foreach ($r['body']['rows'] as $row) {
            if ($row === 'x') {
                $out[] = ['row' => $row, 'known' => false];
            } elseif ($row === 'u') {
                $out[] = ['row' => $row, 'known' => true, 'paired' => false, 'available' => null];
            } elseif ($row === 'i') {
                $out[] = ['row' => $row, 'known' => true, 'paired' => true, 'available' => null, 'independent' => true];
            } else {
                $out[] = ['row' => $row, 'known' => true, 'paired' => true, 'available' => 7];
            }
        }
        return FakeTransport::ok($out);
    });
    $rows = ['x', 'u', 'i'];
    for ($i = 1; $i <= 600; $i++) {
        $rows[] = 'r' . $i;
    }
    $map = $h->site->available($rows);
    Assert::same([500, 103], $calls);
    Assert::same(null, $map['x']);
    Assert::same(null, $map['u']);
    Assert::same(null, $map['i']);
    Assert::same(7, $map['r600']);
    Assert::same(603, count($map));
    $map = $h->site->available([1201]);
    Assert::same(7, $map['1201']);

    $cached = new Site(fakeClient($h->transport), $h->store, ['onStock' => static function (): void {
    }], ['availabilityTtl' => 30, 'clock' => static function (): int {
        return 1000;
    }]);
    $calls = [];
    $cached->available(['r1', 'r2']);
    $cached->available(['r1', 'r2', 'r3']);
    Assert::same([2, 1], $calls, 'cached rows are not asked again');
});

test('holdCheckout / holdCart: stages, ShortError and observe answers', function (): void {
    $h = new Harness();
    $h->transport->push(FakeTransport::ok(['held' => true, 'expires_at' => '2026-11-30T10:15:00+03:30', 'lines' => []]));
    $h->transport->push(FakeTransport::ok(['held' => false, 'observe' => true, 'lines' => [['row' => '1201', 'quantity' => 2, 'available' => null, 'why' => '']]]));
    $h->transport->push(FakeTransport::error(409, 'short', 'موجودی کافی نیست.', ['lines' => [['row' => '1201', 'why' => 'short']]]));
    Assert::same(true, $h->site->holdCheckout('c-1', [['row' => '1201', 'quantity' => 2]])['held']);
    Assert::same(true, $h->site->holdCart('c-1', [['row' => '1201', 'quantity' => 2]])['observe']);
    $error = Assert::throws(ShortError::class, function () use ($h): void {
        $h->site->holdCheckout('c-1', [['row' => '1201', 'quantity' => 2]]);
    });
    Assert::same('short', $error->getLines()[0]['why']);
    Assert::same('checkout', $h->transport->requests[0]['body']['stage']);
    Assert::same('cart', $h->transport->requests[1]['body']['stage']);
});

test('confirm, ship, returnUnits and cancel use stable keys', function (): void {
    $h = new Harness();
    for ($i = 0; $i < 5; $i++) {
        $h->transport->push(FakeTransport::ok([]));
    }
    $h->site->confirm('c-1', '1001', [['row' => '1201', 'quantity' => 2, 'unit_price' => 1250000]], ['total' => 2600000]);
    $h->site->confirm('c-1', '1001', [['row' => '1201', 'quantity' => 2, 'unit_price' => 1250000]], ['total' => 2600000]);
    $h->site->ship('1001', 's1', [['row' => '1201', 'quantity' => 1]]);
    $h->site->returnUnits('1001', 'r1', [['row' => '1201', 'quantity' => 1]]);
    $h->site->cancel('1001', [['row' => '1201', 'quantity' => 1]], 'wc-refund-55');
    $keys = array_map(static function (array $r): string {
        return $r['headers']['Idempotency-Key'];
    }, $h->transport->requests);
    Assert::same(['confirm-1001', 'confirm-1001', 'ship-1001-s1', 'return-1001-r1', 'wc-refund-55'], $keys);
    Assert::same(['order' => '1001', 'lines' => [['row' => '1201', 'quantity' => 2, 'unit_price' => 1250000]],
        'amounts' => ['total' => 2600000]], $h->transport->requests[0]['body']);
});

test('pushOrderHistory: at most 50 orders and 500 lines per call, results merged', function (): void {
    $h = new Harness();
    $batches = [];
    $h->transport->on('PUT', '/v1/site/order-history', static function (array $r) use (&$batches): Seller360Site\Transport\Response {
        $lines = 0;
        $results = [];
        foreach ($r['body']['orders'] as $order) {
            $lines += count($order['lines']);
            $results[] = ['ref' => $order['ref'], 'result' => 'saved'];
        }
        $batches[] = [count($r['body']['orders']), $lines];
        return FakeTransport::ok(['orders' => $results, 'counts' => ['saved' => count($results), 'invalid' => 0]]);
    });
    $orders = [];
    for ($i = 1; $i <= 60; $i++) {
        $orders[] = ['ref' => (string) $i, 'version' => 1, 'status' => 'completed', 'created_at' => '2026-10-02T11:20:00+03:30',
            'lines' => array_fill(0, $i <= 10 ? 60 : 1, ['line_id' => 'l', 'quantity' => 1])];
    }
    $merged = $h->site->pushOrderHistory($orders);
    foreach ($batches as $batch) {
        Assert::true($batch[0] <= 50 && $batch[1] <= 500, 'batch within limits');
    }
    Assert::same([[8, 480], [50, 168], [2, 2]], $batches);
    Assert::same(60, count($merged['orders']));
    Assert::same(['saved' => 60, 'invalid' => 0], $merged['counts']);
});

test('handleWebhook: verifies, dispatches each type, skips duplicates', function (): void {
    $h = new Harness();
    $h->transport->on('POST', '/v1/site/orders/1001/cancel', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    $h->transport->on('POST', '/v1/site/order-commands/cmd_w/result', static function (): Seller360Site\Transport\Response {
        return FakeTransport::ok([]);
    });
    $secret = 'whsec_site';
    $deliver = static function (array $event) use ($h, $secret): array {
        $body = (string) json_encode($event, JSON_UNESCAPED_UNICODE);
        $header = 't=1762930000,v1=' . Webhook::sign($secret, 1762930000, $body);
        return $h->site->handleWebhook($body, $header, $secret);
    };
    $base = ['created_at' => '2026-11-30T10:02:11+03:30', 'panel_id' => 42, 'livemode' => true];
    $stock = $base + ['id' => 'evt_1', 'type' => 'site.stock',
        'data' => ['notice_id' => 77, 'row' => '1201', 'version' => 3, 'quantity' => 4, 'at' => '2026-11-30T10:02:11+03:30']];
    Assert::same('evt_1', $deliver($stock)['id']);
    $deliver($stock);
    Assert::same([['1201', 4, 3]], $h->stock);
    Assert::same(1, count($h->transport->to('POST', '/v1/site/stock-notices/ack')), 'duplicate skipped');
    Assert::true($h->store->seen('evt_1'), 'event marked seen');

    $deliver($base + ['id' => 'evt_2', 'type' => 'site.price', 'data' => ['row' => '1201', 'version' => 5,
        'regular_price' => 12500000, 'sale_price' => 11900000, 'sale_from' => null, 'sale_to' => null]]);
    Assert::same(11900000, $h->prices[0][1]['salePrice']);

    $deliver($base + ['id' => 'evt_3', 'type' => 'site.order_command', 'data' => ['command' => 'cmd_w', 'order' => '1001', 'action' => 'cancel', 'lines' => null]]);
    Assert::same('cmd_w', $h->commands[0]['command']);

    $deliver($base + ['id' => 'evt_4', 'type' => 'site.order_short', 'data' => ['order' => '1001', 'lines' => [['row' => '1201', 'quantity' => 2, 'short' => true]]]]);
    Assert::same('1001', $h->shorts[0]['order']);

    $before = count($h->transport->requests);
    $deliver($base + ['id' => 'evt_5', 'type' => 'site.ping', 'data' => ['message' => 'پیام آزمایشی سلر ۳۶۰']]);
    $deliver($base + ['id' => 'evt_6', 'type' => 'site.something_new', 'data' => []]);
    Assert::same($before, count($h->transport->requests), 'ping and unknown types do nothing');

    Assert::throws(SignatureError::class, function () use ($h, $secret): void {
        $h->site->handleWebhook('{"id":"evt_7","type":"site.ping"}', 't=1762930000,v1=00', $secret);
    });
});

/**
 * A MemoryStore whose lock lets a test act as a concurrent delivery.
 */
final class SpyStore implements Seller360Site\Store\Store
{
    /** @var MemoryStore */
    public $inner;

    /** @var array<int, string> */
    public $locks = [];

    /** @var callable|null runs before $fn when a key is locked */
    public $onLock;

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
        if ($this->onLock !== null) {
            ($this->onLock)($key);
        }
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

test('handleWebhook: the duplicate check runs inside the event lock', function (): void {
    $store = new SpyStore();
    $shorts = [];
    $site = new Site(fakeClient(new FakeTransport()), $store, [
        'onStock' => static function (): void {
        },
        'onOrderShort' => static function (array $data) use (&$shorts): void {
            $shorts[] = $data;
        },
    ], ['clock' => static function (): int {
        return 1762930000;
    }]);
    $store->onLock = static function (string $key) use ($store): void {
        if ($key === 'event:e9') {
            // Another delivery of the same event finished while this one waited.
            $store->markSeen('e9');
        }
    };
    $body = '{"id":"e9","type":"site.order_short","data":{"order":"1","lines":[]}}';
    $site->handleWebhook($body, 't=1762930000,v1=' . Webhook::sign('s', 1762930000, $body), 's');
    Assert::same([], $shorts);
    Assert::same(['event:e9'], $store->locks);
});

test('handleWebhook: nested locks (event, then stock) work on PdoStore and SQLite', function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "        (skipped: pdo_sqlite missing)\n";
        return;
    }
    $h = new Harness();
    $store = new Seller360Site\Store\PdoStore(new PDO('sqlite::memory:'));
    $site = new Site(fakeClient($h->transport), $store, ['onStock' => function (string $row, int $q, int $v) use ($h): void {
        $h->stock[] = [$row, $q, $v];
    }], ['clock' => static function (): int {
        return 1762930000;
    }]);
    $body = '{"id":"evt_n","type":"site.stock","data":{"notice_id":1,"row":"1","version":2,"quantity":3}}';
    $header = 't=1762930000,v1=' . Webhook::sign('s', 1762930000, $body);
    $site->handleWebhook($body, $header, 's');
    $site->handleWebhook($body, $header, 's');
    Assert::same([['1', 3, 2]], $h->stock);
    Assert::same(2, $store->get('stock:1'));
    Assert::same(true, $store->seen('evt_n'));
});

test('handleWebhook: a failed handler is not marked seen, so a redelivery retries', function (): void {
    $h = new Harness();
    $calls = 0;
    $site = new Site(fakeClient($h->transport), $h->store, ['onStock' => static function () use (&$calls): void {
        $calls++;
        if ($calls === 1) {
            throw new RuntimeException('busy');
        }
    }], ['clock' => static function (): int {
        return 1762930000;
    }]);
    $body = '{"id":"evt_r","type":"site.stock","data":{"notice_id":1,"row":"1","version":1,"quantity":1}}';
    $header = 't=1762930000,v1=' . Webhook::sign('s', 1762930000, $body);
    Assert::throws(RuntimeException::class, function () use ($site, $body, $header): void {
        $site->handleWebhook($body, $header, 's');
    });
    Assert::same(false, $h->store->seen('evt_r'));
    $site->handleWebhook($body, $header, 's');
    Assert::same(2, $calls);
    Assert::same(true, $h->store->seen('evt_r'));
});
