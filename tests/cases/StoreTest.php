<?php

declare(strict_types=1);

use Seller360Site\Store\FileStore;
use Seller360Site\Store\MemoryStore;
use Seller360Site\Store\PdoStore;
use Seller360Site\Store\Retention;
use Seller360Site\Store\Store;

/**
 * The behaviour every store must have.
 *
 * @param Store $store Store under test.
 * @return void
 */
function checkStore(Store $store): void
{
    Assert::same(null, $store->get('stock:1201'));
    $store->set('stock:1201', 3);
    $store->set('stock:1201', 4);
    Assert::same(4, $store->get('stock:1201'));
    $store->set('last_notice', 9007199254740);
    Assert::same(9007199254740, $store->get('last_notice'), 'BIGINT values');
    $result = $store->lock('stock:1201', static function () use ($store): string {
        $store->set('stock:1201', 5);
        return 'inside';
    });
    Assert::same('inside', $result);
    Assert::same(5, $store->get('stock:1201'));
    Assert::same(false, $store->seen('evt_1'));
    $store->markSeen('evt_1');
    Assert::same(true, $store->seen('evt_1'));
    Assert::same(false, $store->seen('evt_2'));
}

test('store: MemoryStore', function (): void {
    checkStore(new MemoryStore());
});

test('store: FileStore keeps state across instances', function (): void {
    $dir = sys_get_temp_dir() . '/seller360-test-' . bin2hex(random_bytes(4));
    try {
        checkStore(new FileStore($dir));
        $again = new FileStore($dir);
        Assert::same(5, $again->get('stock:1201'));
        Assert::same(true, $again->seen('evt_1'));
        Assert::same('nested', $again->lock('a', static function () use ($again): string {
            return $again->lock('a', static function (): string {
                return 'nested';
            });
        }));
    } finally {
        foreach (array_merge(glob($dir . '/locks/*') ?: [], glob($dir . '/*') ?: []) as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($dir . '/locks');
        @rmdir($dir);
    }
});

test('store: PdoStore on SQLite (BEGIN IMMEDIATE), rollback on error', function (): void {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "        (skipped: pdo_sqlite missing)\n";
        return;
    }
    $pdo = new PDO('sqlite::memory:');
    $store = new PdoStore($pdo);
    checkStore($store);
    Assert::throws(RuntimeException::class, function () use ($store): void {
        $store->lock('x', static function () use ($store): void {
            $store->set('x', 1);
            throw new RuntimeException('fail');
        });
    });
    Assert::same(null, $store->get('x'), 'rolled back');
    new PdoStore($pdo);
    Assert::same(5, $store->get('stock:1201'), 'table kept on a second construction');
});

test('store: event ids are kept 7 days and at most 1000', function (): void {
    $now = 2000000000;
    $seen = ['event:old' => $now - Retention::SECONDS - 1, 'event:new' => $now - 10];
    Assert::same(['event:new' => $now - 10], Retention::prune($seen, $now));
    $many = [];
    for ($i = 0; $i < 1005; $i++) {
        $many['event:' . $i] = $now - 1005 + $i;
    }
    $kept = Retention::prune($many, $now);
    Assert::same(1000, count($kept));
    Assert::true(!isset($kept['event:0']) && isset($kept['event:1004']), 'oldest dropped');
});
