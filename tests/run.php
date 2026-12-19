<?php

/**
 * A tiny test runner (no PHPUnit): `php tests/run.php [filter]`.
 *
 * Each file in tests/cases/ registers tests with `test(name, fn)`; a test
 * fails when it throws. Exit code 0 when every test passes.
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__ . '/../autoload.php';
require __DIR__ . '/Fakes/FakeTransport.php';
require __DIR__ . '/Fakes/FakeSleeper.php';
require __DIR__ . '/Fakes/Assert.php';

/** @var array<string, callable> $GLOBALS['__tests'] */
$GLOBALS['__tests'] = [];

/**
 * Registers a test.
 *
 * @param string   $name Test name.
 * @param callable $fn   Test body.
 * @return void
 */
function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][$name] = $fn;
}

$files = glob(__DIR__ . '/cases/*.php');
sort($files);
foreach ($files as $file) {
    require $file;
}

$filter = isset($argv[1]) ? $argv[1] : '';
$passed = 0;
$failed = [];
foreach ($GLOBALS['__tests'] as $name => $fn) {
    if ($filter !== '' && strpos($name, $filter) === false) {
        continue;
    }
    try {
        $fn();
        $passed++;
        echo "  ok    {$name}\n";
    } catch (Throwable $error) {
        $failed[] = $name;
        echo "  FAIL  {$name}\n        " . get_class($error) . ': ' . $error->getMessage()
            . "\n        at " . $error->getFile() . ':' . $error->getLine() . "\n";
    }
}

$total = $passed + count($failed);
echo "\n{$passed}/{$total} passed" . ($failed ? ', ' . count($failed) . ' failed' : '') . "\n";
exit($failed ? 1 : 0);
