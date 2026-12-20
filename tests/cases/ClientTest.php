<?php

declare(strict_types=1);

use Seller360Site\ApiError;
use Seller360Site\AuthenticationError;
use Seller360Site\Client;
use Seller360Site\RateLimitError;
use Seller360Site\ShortError;
use Seller360Site\Transport\Response;
use Seller360Site\TransportError;

/**
 * A client on a fake transport and a fake sleeper.
 *
 * @param FakeTransport    $transport Transport.
 * @param FakeSleeper|null $sleeper   Sleeper.
 * @return Client
 */
function fakeClient(FakeTransport $transport, ?FakeSleeper $sleeper = null): Client
{
    return new Client('s360_site_test', [
        'transport' => $transport,
        'sleeper' => $sleeper !== null ? $sleeper : new FakeSleeper(),
    ]);
}

test('request: auth, accept, user agent and JSON body', function (): void {
    $t = (new FakeTransport())->push(FakeTransport::ok(['written' => 1]));
    fakeClient($t)->putRows([['id' => '1201', 'title' => 'کالای نمونه']]);
    $r = $t->requests[0];
    Assert::same('PUT', $r['method']);
    Assert::same('https://api.seller360.ir/v1/site/rows', $r['url']);
    Assert::same('Bearer s360_site_test', $r['headers']['Authorization']);
    Assert::same('application/json', $r['headers']['Accept']);
    Assert::same('application/json', $r['headers']['Content-Type']);
    Assert::same('seller360-site-php/0.2.0', $r['headers']['User-Agent']);
    Assert::true(strpos((string) $r['rawBody'], 'کالای نمونه') !== false, 'UTF-8 kept unescaped');
    Assert::same(['rows' => [['id' => '1201', 'title' => 'کالای نمونه']]], $r['body']);
});

test('request: idempotency key sent on every write', function (): void {
    $t = new FakeTransport();
    for ($i = 0; $i < 13; $i++) {
        $t->push(FakeTransport::ok([]));
    }
    $c = fakeClient($t);
    $c->declare(['price']);
    $c->putRows([['id' => '1']]);
    $c->holdRaw('c1', 'cart', [['row' => '1', 'quantity' => 1]]);
    $c->release('c1');
    $c->confirmRaw('c1', ['order' => '1001', 'lines' => [['row' => '1', 'quantity' => 1]]]);
    $c->shipRaw('1001', 's1', [['row' => '1', 'quantity' => 1]]);
    $c->returnRaw('1001', 'r1', [['row' => '1', 'quantity' => 1]]);
    $c->cancelRaw('1001');
    $c->ackStock('1', 2);
    $c->disconnect();
    $c->ackPrice('1', 2);
    $c->putOrderHistory([['ref' => '9']]);
    $c->postCommandResult('cmd_1', 'done');
    Assert::same(13, count($t->requests));
    $keys = [];
    foreach ($t->requests as $r) {
        Assert::true(isset($r['headers']['Idempotency-Key']), 'key on ' . $r['method'] . ' ' . $r['path']);
        Assert::true((bool) preg_match('/^[0-9a-f]{32}$/', $r['headers']['Idempotency-Key']), 'UUID4 hex');
        $keys[] = $r['headers']['Idempotency-Key'];
    }
    Assert::same(13, count(array_unique($keys)), 'a fresh key per call');
});

test('request: caller key is used as given', function (): void {
    $t = (new FakeTransport())->push(FakeTransport::ok([]));
    fakeClient($t)->cancelRaw('1001', null, 'my-cancel-77');
    Assert::same('my-cancel-77', $t->requests[0]['headers']['Idempotency-Key']);
    Assert::same('{}', $t->requests[0]['rawBody'], 'empty object body');
});

test('request: no key on availability or reads', function (): void {
    $t = (new FakeTransport())
        ->push(FakeTransport::ok([['row' => '1201', 'known' => true, 'paired' => true, 'available' => 4]]))
        ->push(FakeTransport::ok(['panel_id' => 42]))
        ->push(FakeTransport::ok([]));
    $c = fakeClient($t);
    $answer = $c->availabilityRaw([1201]);
    $c->me();
    $c->listOrderCommands();
    Assert::same(4, $answer[0]['available']);
    Assert::same(['rows' => ['1201']], $t->requests[0]['body'], 'row ids sent as strings');
    foreach ($t->requests as $r) {
        Assert::true(!isset($r['headers']['Idempotency-Key']), 'no key on ' . $r['path']);
    }
});

test('request: retry on 503 then success reuses the key', function (): void {
    $sleeper = new FakeSleeper();
    $t = (new FakeTransport())
        ->push(new Response(503, [], '<html>busy</html>'))
        ->push(FakeTransport::down())
        ->push(FakeTransport::ok(['applied' => true, 'current_version' => 3]));
    $answer = fakeClient($t, $sleeper)->ackStock('1201', 3);
    Assert::same(['applied' => true, 'current_version' => 3], $answer);
    Assert::same(3, count($t->requests));
    $key = $t->requests[0]['headers']['Idempotency-Key'];
    Assert::same($key, $t->requests[1]['headers']['Idempotency-Key']);
    Assert::same($key, $t->requests[2]['headers']['Idempotency-Key']);
    Assert::same(2, count($sleeper->sleeps));
    Assert::true($sleeper->sleeps[0] >= 0.5 && $sleeper->sleeps[0] <= 0.75, 'first backoff 0.5 s + jitter');
    Assert::true($sleeper->sleeps[1] >= 1.0 && $sleeper->sleeps[1] <= 1.25, 'second backoff 1 s + jitter');
});

test('request: 409 idempotency_in_progress waits Retry-After with the same key; a plain 409 is not', function (): void {
    $sleeper = new FakeSleeper();
    $t = (new FakeTransport())
        ->push(FakeTransport::error(409, 'idempotency_in_progress', 'در حال انجام', [], ['Retry-After' => '2']))
        ->push(FakeTransport::ok(['applied' => true, 'current_version' => 3]));
    $answer = fakeClient($t, $sleeper)->ackStock('1201', 3);
    Assert::same(['applied' => true, 'current_version' => 3], $answer);
    Assert::same([2.0], $sleeper->sleeps);
    Assert::same($t->requests[0]['headers']['Idempotency-Key'], $t->requests[1]['headers']['Idempotency-Key']);

    $sleeper2 = new FakeSleeper();
    $plain = (new FakeTransport())->push(FakeTransport::error(409, 'key_reused', 'تکراری'));
    $thrown = null;
    try {
        fakeClient($plain, $sleeper2)->ackStock('1201', 3);
    } catch (Seller360Site\ApiError $error) {
        $thrown = $error;
    }
    Assert::true($thrown !== null && $thrown->getErrorCode() === 'key_reused', 'plain 409 raised');
    Assert::same([], $sleeper2->sleeps);
});

test('request: 429 honours Retry-After, capped at 60 s', function (): void {
    $sleeper = new FakeSleeper();
    $t = (new FakeTransport())
        ->push(FakeTransport::error(429, 'rate_limited', 'تعداد درخواست‌ها زیاد است.', [], ['Retry-After' => '7']))
        ->push(FakeTransport::error(429, 'rate_limited', 'تعداد درخواست‌ها زیاد است.', [], ['Retry-After' => '3600']))
        ->push(FakeTransport::ok(['panel_id' => 42]));
    $answer = fakeClient($t, $sleeper)->me();
    Assert::same(42, $answer['panel_id']);
    Assert::same([7.0, 60.0], $sleeper->sleeps);
});

test('request: 429 after every retry is a RateLimitError', function (): void {
    $sleeper = new FakeSleeper();
    $t = new FakeTransport();
    for ($i = 0; $i < 4; $i++) {
        $t->push(FakeTransport::error(429, 'rate_limited', 'محدودیت', [], ['Retry-After' => '2']));
    }
    $error = Assert::throws(RateLimitError::class, function () use ($t, $sleeper): void {
        fakeClient($t, $sleeper)->me();
    });
    Assert::same(4, count($t->requests), '1 try + 3 retries');
    Assert::same(2.0, $error->getRetryAfter());
    Assert::same('rate_limited', $error->getCode());
});

test('request: 400 is an ApiError with the Persian message, never retried', function (): void {
    $t = (new FakeTransport())->push(FakeTransport::error(400, 'invalid_rows', 'ردیف‌های ارسالی معتبر نیست.'));
    $error = Assert::throws(ApiError::class, function () use ($t): void {
        fakeClient($t)->putRows([['id' => '']]);
    });
    Assert::same(1, count($t->requests));
    Assert::same('invalid_rows', $error->getCode());
    Assert::same('invalid_rows', $error->getErrorCode());
    Assert::same('ردیف‌های ارسالی معتبر نیست.', $error->getMessage());
    Assert::same(400, $error->getStatus());
    Assert::same('req_test', $error->getRequestId());
    Assert::same('https://docs.seller360.ir/errors', $error->getDocUrl());
});

test('request: short is a ShortError with the lines', function (): void {
    $lines = [['row' => '1201', 'quantity' => 5, 'available' => 2, 'why' => 'short']];
    $t = (new FakeTransport())->push(FakeTransport::error(409, 'short', 'موجودی کافی نیست.', ['lines' => $lines]));
    $error = Assert::throws(ShortError::class, function () use ($t): void {
        fakeClient($t)->holdRaw('c1', 'checkout', [['row' => '1201', 'quantity' => 5]]);
    });
    Assert::same($lines, $error->getLines());
    Assert::same(409, $error->getStatus());
});

test('request: 401 and 403 are AuthenticationError', function (): void {
    foreach ([401 => 'invalid_api_key', 403 => 'scope_missing'] as $status => $code) {
        $t = (new FakeTransport())->push(FakeTransport::error($status, $code));
        $error = Assert::throws(AuthenticationError::class, function () use ($t): void {
            fakeClient($t)->me();
        });
        Assert::same($code, $error->getCode());
    }
});

test('request: network failure after every retry is a TransportError', function (): void {
    $sleeper = new FakeSleeper();
    $t = new FakeTransport();
    for ($i = 0; $i < 4; $i++) {
        $t->push(FakeTransport::down());
    }
    Assert::throws(TransportError::class, function () use ($t, $sleeper): void {
        fakeClient($t, $sleeper)->me();
    });
    Assert::same(4, count($t->requests));
    Assert::same(3, count($sleeper->sleeps));
});

test('request: non-JSON answer is a TransportError', function (): void {
    $t = (new FakeTransport())->push(new Response(200, [], 'not json'));
    Assert::throws(TransportError::class, function () use ($t): void {
        fakeClient($t)->me();
    });
    $t = new FakeTransport();
    for ($i = 0; $i < 4; $i++) {
        $t->push(new Response(502, [], '<html>bad gateway</html>'));
    }
    Assert::throws(TransportError::class, function () use ($t): void {
        fakeClient($t)->me();
    });
});

test('request: path parameters are percent-encoded', function (): void {
    $t = (new FakeTransport())->push(FakeTransport::ok(['key' => 'a/b c']))->push(FakeTransport::ok([]));
    $c = fakeClient($t);
    $c->getCart('a/b c');
    $c->postCommandResult('cmd/1', 'refused', 'این سفارش پیش‌تر لغو شده است.');
    Assert::same('/v1/site/carts/a%2Fb%20c', $t->requests[0]['rawPath']);
    Assert::same('/v1/site/order-commands/cmd%2F1/result', $t->requests[1]['rawPath']);
    Assert::same(['status' => 'refused', 'reason' => 'این سفارش پیش‌تر لغو شده است.'], $t->requests[1]['body']);
});

test('request: has_more and pager answers keep them', function (): void {
    $pager = ['page' => 1, 'item_per_page' => 500, 'total_pages' => 1, 'total_rows' => 1];
    $t = (new FakeTransport())
        ->push(FakeTransport::ok([['notice_id' => 77]], ['has_more' => true]))
        ->push(FakeTransport::ok([['row' => '1201', 'version' => 5]], ['pager' => $pager]))
        ->push(FakeTransport::ok([['id' => '1201']], ['pager' => $pager]));
    $c = fakeClient($t);
    $notices = $c->listStockNotices(10, 200);
    Assert::same(['data' => [['notice_id' => 77]], 'hasMore' => true], $notices);
    Assert::same(['after' => '10', 'limit' => '200'], $t->requests[0]['query']);
    $prices = $c->listPrices(true, 2);
    Assert::same($pager, $prices['pager']);
    Assert::same(['pending' => '1', 'page' => '2'], $t->requests[1]['query']);
    $rows = $c->listRows('paired');
    Assert::same([['id' => '1201']], $rows['data']);
    Assert::same(['status' => 'paired'], $t->requests[2]['query']);
});

test('request: declare sends currency only when given', function (): void {
    $t = (new FakeTransport())->push(FakeTransport::ok([]))->push(FakeTransport::ok([]));
    $c = fakeClient($t);
    $c->declare(['price', 'order_command'], 'IRT');
    $c->declare(['order_command']);
    Assert::same(['accepts' => ['price', 'order_command'], 'currency' => 'IRT'], $t->requests[0]['body']);
    Assert::same(['accepts' => ['order_command']], $t->requests[1]['body']);
    Assert::same('PUT', $t->requests[0]['method']);
});
