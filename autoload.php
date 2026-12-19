<?php

/**
 * Autoloader for hosts without Composer:
 *
 *     require __DIR__ . '/seller360-site-php/autoload.php';
 *
 * Maps `Seller360Site\Foo\Bar` to `src/Foo/Bar.php` (PSR-4).
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Seller360Site\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
