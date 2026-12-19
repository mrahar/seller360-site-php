<?php

/**
 * A plain-PHP webhook endpoint. Point the webhook URL of your site panel
 * (Connection settings) at this file, served over HTTPS.
 */

declare(strict_types=1);

use Seller360Site\SignatureError;

/** @var Seller360Site\Site $site */
$site = require __DIR__ . '/bootstrap.php';

$rawBody = (string) file_get_contents('php://input'); // The raw bytes; never re-encode.
$signature = isset($_SERVER['HTTP_S360_SIGNATURE']) ? (string) $_SERVER['HTTP_S360_SIGNATURE'] : '';

try {
    $event = $site->handleWebhook($rawBody, $signature, (string) getenv('S360_WEBHOOK_SECRET'));
    http_response_code(200);
    echo 'ok';
} catch (SignatureError $error) {
    http_response_code(400); // Not from Seller 360, or too old.
    echo 'bad signature';
} catch (Throwable $error) {
    // Anything else: answer 5xx and Seller 360 delivers again later;
    // the cron recovery also catches up.
    error_log('Seller 360 webhook: ' . $error->getMessage());
    http_response_code(500);
    echo 'error';
}
