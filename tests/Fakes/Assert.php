<?php

declare(strict_types=1);

/**
 * Minimal assertions for the test runner.
 */
final class Assert
{
    /**
     * Strict equality.
     *
     * @param mixed  $expected Expected value.
     * @param mixed  $actual   Actual value.
     * @param string $what     Label.
     * @return void
     */
    public static function same($expected, $actual, string $what = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . self::show($expected)
                . ', got ' . self::show($actual));
        }
    }

    /**
     * A true condition.
     *
     * @param bool   $condition Condition.
     * @param string $what      Label.
     * @return void
     */
    public static function true(bool $condition, string $what = 'condition'): void
    {
        if (!$condition) {
            throw new RuntimeException($what . ' is false');
        }
    }

    /**
     * Expects `$fn` to throw `$class`, and returns the exception.
     *
     * @param string   $class Exception class.
     * @param callable $fn    Code.
     * @return Throwable
     */
    public static function throws(string $class, callable $fn): Throwable
    {
        try {
            $fn();
        } catch (Throwable $error) {
            if (!$error instanceof $class) {
                throw new RuntimeException('expected ' . $class . ', got ' . get_class($error) . ': ' . $error->getMessage());
            }
            return $error;
        }
        throw new RuntimeException('expected ' . $class . ', nothing thrown');
    }

    /**
     * Readable form of a value.
     *
     * @param mixed $value Value.
     * @return string
     */
    private static function show($value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
