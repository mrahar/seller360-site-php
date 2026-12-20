<?php

declare(strict_types=1);

use Seller360Site\Client;

/** operationId in spec/site.yaml => Client method (SPEC.md section 3). */
const OPERATION_MAP = [
    'getSiteMe' => 'me',
    'putSiteMe' => 'declare',
    'listSiteRows' => 'listRows',
    'putSiteRows' => 'putRows',
    'siteAvailability' => 'availabilityRaw',
    'getSiteCart' => 'getCart',
    'holdSiteCart' => 'holdRaw',
    'releaseSiteCart' => 'release',
    'confirmSiteCart' => 'confirmRaw',
    'getSiteOrder' => 'getOrder',
    'shipSiteOrder' => 'shipRaw',
    'returnSiteOrder' => 'returnRaw',
    'cancelSiteOrder' => 'cancelRaw',
    'listSiteStockNotices' => 'listStockNotices',
    'ackSiteStockNotice' => 'ackStock',
    'disconnectSite' => 'disconnect',
    'listSitePrices' => 'listPrices',
    'ackSitePrice' => 'ackPrice',
    'putSiteOrderHistory' => 'putOrderHistory',
    'listSiteOrderCommands' => 'listOrderCommands',
    'postSiteOrderCommandResult' => 'postCommandResult',
    'listSiteProductCommands' => 'listProductCommands',
    'postSiteProductCommandResult' => 'postProductCommandResult',
];

test('contract: every operationId of spec/site.yaml has a Client method', function (): void {
    $yaml = (string) file_get_contents(__DIR__ . '/../../spec/site.yaml');
    preg_match_all('/^\s*operationId:\s*([A-Za-z0-9_]+)\s*$/m', $yaml, $found);
    $operations = $found[1];
    Assert::same(23, count($operations), 'operations in the contract');
    foreach ($operations as $operation) {
        Assert::true(isset(OPERATION_MAP[$operation]), 'mapped: ' . $operation);
    }
    Assert::same(count(OPERATION_MAP), count(array_unique($operations)), 'no stale entries in the map');
    foreach (OPERATION_MAP as $operation => $method) {
        Assert::true(method_exists(Client::class, $method), 'Client::' . $method . ' exists');
        Assert::true((new ReflectionMethod(Client::class, $method))->isPublic(), 'Client::' . $method . ' is public');
    }
});

test('contract: each operation calls its own path and method', function (): void {
    $yaml = (string) file_get_contents(__DIR__ . '/../../spec/site.yaml');
    $routes = [];
    $path = '';
    $verb = '';
    foreach (explode("\n", $yaml) as $line) {
        if (preg_match('/^  (\/v1\/site\/[^:]+):\s*$/', $line, $m)) {
            $path = $m[1];
        } elseif (preg_match('/^    (get|put|post|delete|patch):\s*$/', $line, $m)) {
            $verb = strtoupper($m[1]);
        } elseif (preg_match('/^      operationId:\s*(\S+)/', $line, $m)) {
            $routes[$m[1]] = [$verb, $path];
        }
    }
    $calls = [
        'me' => [],
        'declare' => [['price']],
        'listRows' => [],
        'putRows' => [[['id' => '1']]],
        'availabilityRaw' => [['1']],
        'getCart' => ['c1'],
        'holdRaw' => ['c1', 'cart', [['row' => '1', 'quantity' => 1]]],
        'release' => ['c1'],
        'confirmRaw' => ['c1', ['order' => '1', 'lines' => [['row' => '1', 'quantity' => 1]]]],
        'getOrder' => ['o1'],
        'shipRaw' => ['o1', 's', [['row' => '1', 'quantity' => 1]]],
        'returnRaw' => ['o1', 'r', [['row' => '1', 'quantity' => 1]]],
        'cancelRaw' => ['o1'],
        'listStockNotices' => [0],
        'ackStock' => ['1', 1],
        'disconnect' => [],
        'listPrices' => [],
        'ackPrice' => ['1', 1],
        'putOrderHistory' => [[['ref' => '1']]],
        'listOrderCommands' => [],
        'postCommandResult' => ['k1', 'done'],
        'listProductCommands' => [],
        'postProductCommandResult' => ['k1', 'done', []],
    ];
    $params = ['{cart}' => 'c1', '{ref}' => 'o1', '{command}' => 'k1'];
    foreach (OPERATION_MAP as $operation => $method) {
        $t = (new FakeTransport())->push(FakeTransport::ok([]));
        $client = fakeClient($t);
        $client->{$method}(...$calls[$method]);
        [$verb, $path] = $routes[$operation];
        Assert::same($verb . ' ' . strtr($path, $params), $t->requests[0]['method'] . ' ' . $t->requests[0]['path'], $operation);
    }
});
