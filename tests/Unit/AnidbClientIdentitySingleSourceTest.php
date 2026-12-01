<?php

/**
 * Client-identity single-source pins (phlix-anidb-049 / phlix-anidb-001).
 *
 * The UDP AUTH identity (client/clientver) and the title-dump User-Agent used
 * to carry fossil literals ("1" / "1.0") that desynced AniDB-side telemetry
 * and mirror UA logs from the actual package version. plugin.json `version`
 * is the single source: the constants must equal it, both wire producers must
 * consume the constants (not their own literals), and no src file may name a
 * version-shaped identity literal anywhere else.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\TitleDump\TitleDumpIndexer;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use PHPUnit\Framework\TestCase;

final class AnidbClientIdentitySingleSourceTest extends TestCase
{
    /**
     * The manifest version, read once — the single source under test.
     */
    private function manifestVersion(): string
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/plugin.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertIsArray($manifest);
        $this->assertIsString($manifest['version'] ?? null);

        return $manifest['version'];
    }

    public function test_udp_identity_constants_match_the_manifest(): void
    {
        $this->assertSame('phlix', UdpClient::CLIENT_NAME);
        $this->assertSame(
            $this->manifestVersion(),
            UdpClient::CLIENT_VERSION,
            'plugin.json moved but the AUTH clientver did not — AniDB-side'
                . ' telemetry would attribute traffic to a version that never shipped',
        );
    }

    public function test_auth_wire_is_built_from_the_identity_constants(): void
    {
        $transport = new IdentityCapturingTransport(['200 SESSIONKEY LOGIN ACCEPTED']);
        $client = new UdpClient(
            ['username' => 'user', 'api_key' => 'key'],
            $transport,
            null,
            [UdpClient::API_HOST],
        );

        $client->authenticate();

        $this->assertStringContainsString(
            '&client=' . UdpClient::CLIENT_NAME . '&clientver=' . UdpClient::CLIENT_VERSION,
            $transport->sent[0] ?? '',
            'AUTH must build its identity from the constants, not a second literal',
        );
    }

    public function test_dump_user_agent_aliases_the_same_version_source(): void
    {
        $this->assertSame(
            'phlix-anidb-plugin/' . UdpClient::CLIENT_VERSION,
            TitleDumpIndexer::USER_AGENT,
        );
        $this->assertSame(
            TitleDumpIndexer::USER_AGENT,
            TitleDumpIndexer::dumpRequestOptions()['headers']['User-Agent'] ?? null,
            'the request option set must consume the constant, not restate it',
        );
    }

    /**
     * Identity census: the fossil literals must be extinct in src/, and the
     * current version value may be written down exactly once in src/ — the
     * string literal of the constant UdpClient::CLIENT_VERSION that every
     * identity consumer aliases. (@since annotations name releases too, so
     * the census matches the quoted-literal shape, not the bare digits.)
     */
    public function test_no_identity_literals_drift_in_src(): void
    {
        $fossils = ['clientver=1', 'phlix-anidb-plugin/1.0'];
        $versionLiteral = "'" . $this->manifestVersion() . "'";
        $versionHits = 0;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            $this->assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            foreach ($fossils as $fossil) {
                $this->assertStringNotContainsString(
                    $fossil,
                    $source,
                    'fossil identity literal ' . $fossil . ' resurrected in ' . $file->getFilename(),
                );
            }

            $versionHits += substr_count($source, $versionLiteral);
        }

        $this->assertSame(
            1,
            $versionHits,
            'the manifest version may appear as a string literal exactly once in src/'
                . ' — the UdpClient::CLIENT_VERSION definition every identity consumer aliases',
        );
    }
}

/**
 * Minimal transport fake: records sent payloads, pops canned replies.
 *
 * @internal Test fixture only.
 */
final class IdentityCapturingTransport implements UdpClientInterface
{
    /** @var list<string> */
    public array $sent = [];

    /** @param list<string|null> $replies */
    public function __construct(private array $replies = [])
    {
    }

    public function open(): void
    {
    }

    public function send(string $data): ?string
    {
        $this->sent[] = $data;

        return array_shift($this->replies);
    }

    public function close(): void
    {
    }

    public function lastReplyHost(): ?string
    {
        return UdpClient::API_HOST;
    }

    public function lastReplyPort(): ?int
    {
        return UdpClient::API_PORT;
    }
}
