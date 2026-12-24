<?php

/**
 * Host-interface stub parity guard.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Anidb\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * anidb-068 — the stub's sync rule, restated at the standard it can actually
 * meet, and pinned by execution.
 *
 * `.claude/rules/testing-patterns.md` used to demand `tests/Stub/
 * MetadataProviderInterface.php` stay "byte-for-byte identical" with the
 * server's interface. That claim is literally unsatisfiable: the server file
 * carries the MPL-2.0 header and this repository's own law mandates an MIT
 * `@copyright`/`@license` docblock in every PHP file, so the two files can
 * never be byte-equal — a rule no honest agent can satisfy is a rule that gets
 * quietly ignored. The achievable standard is COMMENT-STRIPPED SIGNATURE
 * PARITY: strip every comment (the license header and the docblocks are
 * comments) and normalise whitespace, and the two files must be identical.
 *
 * This suite guards that standard two ways so the guard cannot pass
 * vacuously: {@see testTheStubIsCommentStrippedIdenticalToTheServerInterface()}
 * compares the whole normalised files, and
 * {@see testTheInterfaceMethodSetsMatch()} compares the parsed method and
 * constant sets — the shape the adapter's `implements` clause actually rides.
 * Both assert a non-empty parse first, because a comparator that parses
 * nothing compares nothing.
 *
 * The sibling-checkout path is deliberately relative: on the estate the server
 * sits beside the plugin, and in a standalone CI checkout of this plugin alone
 * the server is absent — there the guard skips loudly rather than pretending
 * to have checked something.
 *
 * @internal
 */
final class MetadataProviderInterfaceTest extends TestCase
{
    private const STUB = __DIR__ . '/../Stub/MetadataProviderInterface.php';

    private const SERVER_INTERFACE = __DIR__ . '/../../../phlix-server/src/Media/Metadata/MetadataProviderInterface.php';

    /** The five methods the adapter must satisfy; restated so an empty parse cannot pass. */
    private const EXPECTED_METHODS = ['search', 'getDetails', 'getImages', 'getProviders', 'getSourceName'];

    private string $workDir = '';

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/anidb-stub-parity-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0o700, true), 'temp dir for the planted-drift fixture');
        $this->workDir = $dir;
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->workDir . '/*') as $file) {
            if (is_string($file) && is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($this->workDir)) {
            rmdir($this->workDir);
        }

        $this->workDir = '';

        parent::tearDown();
    }

    public function testTheStubFileExists(): void
    {
        self::assertFileExists(self::STUB);
    }

    /**
     * The achievable standard, whole-file: with every comment stripped and
     * whitespace normalised, stub and server interface are the same file.
     */
    public function testTheStubIsCommentStrippedIdenticalToTheServerInterface(): void
    {
        $server = $this->serverInterfacePath();
        if ($server === null) {
            self::markTestSkipped('phlix-server checkout not adjacent to this plugin — parity cannot be checked here.');
        }

        self::assertSame(
            $this->normalize(self::STUB),
            $this->normalize($server),
            'the host-interface stub has drifted from phlix-server in its comment-stripped form',
        );
    }

    /**
     * The same parity at the level the adapter actually rides: the parsed
     * method signatures and the declared constants must match set-for-set.
     */
    public function testTheInterfaceMethodSetsMatch(): void
    {
        $server = $this->serverInterfacePath();
        if ($server === null) {
            self::markTestSkipped('phlix-server checkout not adjacent to this plugin — parity cannot be checked here.');
        }

        $stubMethods   = $this->methodSet(self::STUB);
        $serverMethods = $this->methodSet($server);

        self::assertSame(self::EXPECTED_METHODS, array_keys($stubMethods), 'the stub method set changed shape');
        self::assertSame(
            $serverMethods,
            $stubMethods,
            'the stub method signatures have drifted from the server interface',
        );
        self::assertSame(
            $this->constantSet($server),
            $this->constantSet(self::STUB),
            'the stub interface constants have drifted from the server interface',
        );
    }

    /**
     * Red-first proof that this guard can fail: plant a signature drift in a
     * copy of the stub and both comparators must cry. Without this the suite
     * would only ever have been observed green, which is not evidence.
     */
    public function testPlantedDriftReddensBothComparators(): void
    {
        $drifted = $this->workDir . '/DriftedStub.php';
        $source  = (string) file_get_contents(self::STUB);
        $mutated = str_replace(
            'public function getImages(string $externalId): array;',
            'public function getImages(string $externalId, bool $refresh = false): array;',
            $source,
        );

        self::assertNotSame($source, $mutated, 'the drift anchor vanished from the stub — update this test');
        self::assertNotFalse(file_put_contents($drifted, $mutated));

        self::assertNotSame(
            $this->normalize($drifted),
            $this->normalize(self::STUB),
            'a planted parameter drift must change the comment-stripped comparison',
        );
        self::assertNotSame(
            $this->methodSet($drifted),
            $this->methodSet(self::STUB),
            'a planted parameter drift must change the parsed method set',
        );
    }

    /**
     * @return string|null Path to the server interface, or null when absent.
     */
    private function serverInterfacePath(): ?string
    {
        return is_file(self::SERVER_INTERFACE) ? self::SERVER_INTERFACE : null;
    }

    /**
     * Source with every comment token removed and whitespace collapsed per line.
     *
     * The license header and the docblocks are comments, so this is exactly
     * the "byte-for-byte minus what can never match" standard the rule now
     * states.
     */
    private function normalize(string $path): string
    {
        $tokens = token_get_all((string) file_get_contents($path));
        $out    = '';

        foreach ($tokens as $token) {
            if (is_array($token)) {
                if ($token[0] === T_DOC_COMMENT || $token[0] === T_COMMENT) {
                    continue;
                }

                $out .= $token[1];
            } else {
                $out .= $token;
            }
        }

        $lines = [];
        foreach (preg_split('/\R/', $out) ?: [] as $line) {
            $line = trim((string) preg_replace('/\s+/', ' ', $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array<string, string> method name => normalised signature
     */
    private function methodSet(string $path): array
    {
        $methods = [];

        foreach (explode("\n", $this->normalize($path)) as $line) {
            if (preg_match('/^public function (\w+)\((.*)\):(.+);$/', $line, $m) === 1) {
                $methods[$m[1]] = trim($m[2]) . ' -> ' . trim($m[3]);
            }
        }

        self::assertNotEmpty($methods, 'the method-set parser found nothing in ' . $path);

        return $methods;
    }

    /**
     * @return array<string, string> constant name => literal
     */
    private function constantSet(string $path): array
    {
        $constants = [];

        foreach (explode("\n", $this->normalize($path)) as $line) {
            if (preg_match('/^public const (\w+) = (.*);$/', $line, $m) === 1) {
                $constants[$m[1]] = $m[2];
            }
        }

        self::assertNotEmpty($constants, 'the constant parser found nothing in ' . $path);

        return $constants;
    }
}
