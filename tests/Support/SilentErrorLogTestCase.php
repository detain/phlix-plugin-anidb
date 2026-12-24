<?php

/**
 * Shared base TestCase for suites that deliberately trip decline/refusal paths.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Base TestCase for suites that deliberately trip decline/refusal/cooldown
 * paths (finding anidb-065).
 *
 * PHPUnit 12 captures each test's error_log() writes in a tmpfile and
 * re-prints them to the console once the test body returns — so every
 * EXPECTED failure-path notice (AUTH refusal backoff, cleartext REFUSING,
 * degraded-bridge prose) floods the CI output even though each emitting
 * site logs deliberately. The repo's clean idiom (AnidbFloodIntervalTest:
 * `$prev = ini_set('error_log', $scratch); try { ... } finally { ini_set(
 * 'error_log', (string) $prev); }`) redirects those writes away from the
 * capture; this base applies the same idiom around every test body, so
 * expected noise lands in a throwaway scratch file. Tests that probe a log
 * of their own are unaffected: their in-body ini_set simply overrides this
 * target and restores back to it.
 *
 * The redirect must wrap the invocation, not setUp(): PHPUnit starts its
 * capture inside runTest() — after setUp() has run — and would overwrite a
 * setUp-time ini value; invokeTestMethod() is the seam that runs inside the
 * capture window.
 */
abstract class SilentErrorLogTestCase extends TestCase
{
    protected function invokeTestMethod(string $methodName, array $testArguments): mixed
    {
        $scratch = tempnam(sys_get_temp_dir(), 'anidb-silent-errorlog-');
        if ($scratch === false) {
            return parent::invokeTestMethod($methodName, $testArguments);
        }

        $prev = ini_set('error_log', $scratch);
        try {
            return parent::invokeTestMethod($methodName, $testArguments);
        } finally {
            ini_set('error_log', (string) $prev);
            @unlink($scratch);
        }
    }
}
