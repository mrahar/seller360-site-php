<?php

/**
 * Shared setup for the examples: the client, the store and the Site helper
 * with its callbacks. Replace the callback bodies with your shop's code.
 *
 * Keep the key and the webhook secret in server-side configuration
 * (environment variables, a config file outside the web root), never in
 * front-end code.
 */

declare(strict_types=1);

require __DIR__ . '/../autoload.php'; // Or Composer's vendor/autoload.php.

use Seller360Site\Client;
use Seller360Site\Refusal;
use Seller360Site\Site;
use Seller360Site\Store\PdoStore;

$client = new Client((string) getenv('S360_SITE_KEY'));

// Any PDO connection works; the store creates its table (`s360_state`).
$pdo = new PDO((string) getenv('SHOP_DSN'), (string) getenv('SHOP_DB_USER'), (string) getenv('SHOP_DB_PASSWORD'));
$store = new PdoStore($pdo);

$shopCurrency = 'IRT'; // The currency you declared with $client->declare([...], 'IRT').

return new Site($client, $store, [
    // Required: write the row's sellable stock in your shop.
    'onStock' => static function (string $row, int $quantity, int $version) use ($pdo): void {
        $pdo->prepare('UPDATE products SET stock = ? WHERE id = ?')->execute([$quantity, $row]);
    },

    // Optional: apply a price (rials; null clears the field).
    'onPrice' => static function (string $row, array $price, int $version) use ($pdo, $shopCurrency): void {
        $pdo->prepare('UPDATE products SET regular_price = ?, sale_price = ?, sale_from = ?, sale_to = ? WHERE id = ?')
            ->execute([
                Site::toSiteCurrency($price['regularPrice'], $shopCurrency),
                Site::toSiteCurrency($price['salePrice'], $shopCurrency),
                $price['saleFrom'],
                $price['saleTo'],
                $row,
            ]);
    },

    // Optional: the panel's Shipped and Cancel commands. Change the order's
    // status; the helper then reports the units and the result.
    'onOrderCommand' => static function (array $command) use ($pdo): void {
        $status = $pdo->prepare('SELECT status FROM orders WHERE number = ?');
        $status->execute([$command['order']]);
        $current = $status->fetchColumn();
        if ($current === false) {
            throw new Refusal('این سفارش در سایت پیدا نشد.');
        }
        if ($command['action'] === 'ship' && $current === 'cancelled') {
            throw new Refusal('این سفارش پیش‌تر در سایت لغو شده است.');
        }
        $target = $command['action'] === 'ship' ? 'completed' : 'cancelled';
        $pdo->prepare('UPDATE orders SET status = ? WHERE number = ?')->execute([$target, $command['order']]);
    },

    // Optional: a paid order had a stock shortfall.
    'onOrderShort' => static function (array $event): void {
        error_log('Seller 360: order ' . $event['order'] . ' has a stock shortfall.');
    },
]);
