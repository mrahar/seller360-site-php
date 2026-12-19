<?php

// Recovery for missed webhooks. Run from cron every few minutes, for example
// this crontab line (every 5 minutes):
//
//     */5 * * * * php /path/to/examples/recover.php

declare(strict_types=1);

/** @var Seller360Site\Site $site */
$site = require __DIR__ . '/bootstrap.php';

try {
    $counts = $site->recover();
    echo sprintf("stock %d, prices %d, commands %d\n", $counts['stock'], $counts['prices'], $counts['commands']);
} catch (Seller360Site\Seller360Error $error) {
    fwrite(STDERR, 'Seller 360 recovery failed: ' . $error->getMessage() . "\n");
    exit(1);
}
