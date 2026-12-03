<?php

declare(strict_types=1);

/**
 * Minimal standalone test harness for glpi-wallboard (no Composer dependency required).
 *
 * @license GPL-3.0-or-later
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Wallboard\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

$GLOBALS['__wb_tests_passed'] = 0;
$GLOBALS['__wb_tests_failed'] = 0;

function wb_test(string $name, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['__wb_tests_passed']++;
        echo "  [PASS] {$name}\n";
    } catch (\Throwable $e) {
        $GLOBALS['__wb_tests_failed']++;
        fwrite(STDERR, "  [FAIL] {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n");
    }
}

function assert_true(bool $cond, string $msg = 'Expected true'): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

function assert_false(bool $cond, string $msg = 'Expected false'): void
{
    if ($cond) {
        throw new \RuntimeException($msg);
    }
}

function assert_same(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        $prefix = $msg !== '' ? "{$msg}: " : '';
        throw new \RuntimeException(
            $prefix . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

/**
 * @param class-string<\Throwable> $exceptionClass
 */
function assert_throws(string $exceptionClass, callable $fn, ?int $expectedCode = null): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if (!$e instanceof $exceptionClass) {
            throw new \RuntimeException("Expected {$exceptionClass}, got " . $e::class . ": {$e->getMessage()}");
        }
        if ($expectedCode !== null && (int) $e->getCode() !== $expectedCode) {
            throw new \RuntimeException("Expected code {$expectedCode}, got {$e->getCode()} ({$e->getMessage()})");
        }
        return $e;
    }
    throw new \RuntimeException("Expected {$exceptionClass} to be thrown.");
}

function wb_test_summary(string $suite): void
{
    $passed = (int) $GLOBALS['__wb_tests_passed'];
    $failed = (int) $GLOBALS['__wb_tests_failed'];
    echo "{$suite}: {$passed} passed, {$failed} failed\n";
    if ($failed > 0) {
        exit(1);
    }
}
