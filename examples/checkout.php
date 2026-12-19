<?php

/**
 * Checkout hold and payment confirmation, as functions your shop calls.
 */

declare(strict_types=1);

use Seller360Site\ShortError;

/** @var Seller360Site\Site $site */
$site = require __DIR__ . '/bootstrap.php';

/**
 * When the buyer enters checkout: hold the units.
 *
 * @param Seller360Site\Site                    $site  Helper.
 * @param string                            $cart  Your cart key.
 * @param array<int, array{row: string, quantity: int}> $lines Cart lines.
 * @return string[] Messages to show; empty when the buyer can pay.
 */
function enterCheckout(Seller360Site\Site $site, string $cart, array $lines): array
{
    try {
        $answer = $site->holdCheckout($cart, $lines);
    } catch (ShortError $short) {
        $messages = [];
        foreach ($short->getLines() as $line) {
            if ($line['why'] !== '') {
                $messages[] = sprintf('Row %s: only %s left.', $line['row'], (string) $line['available']);
            }
        }
        return $messages;
    }
    // In observe mode ($answer['observe'] === true) nothing is held and nothing is refused.
    return [];
}

/**
 * From the payment gateway's callback. Safe to call twice for the same
 * order: the key `confirm-<order>` makes the second call a replay.
 *
 * @param Seller360Site\Site $site  Helper.
 * @param string         $cart  Your cart key.
 * @param string         $order Order number.
 * @return void
 */
function paymentSucceeded(Seller360Site\Site $site, string $cart, string $order): void
{
    $answer = $site->confirm($cart, $order, [
        ['row' => '1201', 'quantity' => 2, 'unit_price' => 12500000], // rials
    ], [
        'total' => 26000000,
        'subtotal' => 25000000,
        'shipping_total' => 1000000,
        'payment_method' => 'zarinpal',
    ]);
    foreach ($answer['lines'] as $line) {
        if (!empty($line['short'])) {
            error_log('Order ' . $order . ': row ' . $line['row'] . ' is short.');
        }
    }
}

/**
 * When the order leaves the warehouse.
 *
 * @param Seller360Site\Site $site  Helper.
 * @param string         $order Order number.
 * @return void
 */
function orderShipped(Seller360Site\Site $site, string $order): void
{
    $site->ship($order, 'ship-' . $order . '-1', [['row' => '1201', 'quantity' => 2]]);
}
