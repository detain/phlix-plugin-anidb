<?php

/**
 * Unit tests for SocketUdpClient.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Udp\SocketUdpClient;
use Phlix\Anidb\Udp\UdpClient;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see SocketUdpClient}.
 *
 * Tests the production UDP transport implementation including error paths,
 * edge cases, and the origin accessor behavior.
 */
final class SocketUdpClientTest extends TestCase
{
    public function test_constructor_sets_host_port_local_port(): void
    {
        $client = new SocketUdpClient('api.anidb.net', 9000, 9001);

        // Use reflection to verify the private fields
        $reflection = new \ReflectionClass($client);
        $hostProp = $reflection->getProperty('host');
        $this->assertSame('api.anidb.net', $hostProp->getValue($client));

        $portProp = $reflection->getProperty('port');
        $this->assertSame(9000, $portProp->getValue($client));

        $localPortProp = $reflection->getProperty('localPort');
        $this->assertSame(9001, $localPortProp->getValue($client));
    }

    public function test_constructor_with_custom_values(): void
    {
        $client = new SocketUdpClient('custom.host.example.com', 12345, 54321);

        $reflection = new \ReflectionClass($client);
        $hostProp = $reflection->getProperty('host');
        $this->assertSame('custom.host.example.com', $hostProp->getValue($client));

        $portProp = $reflection->getProperty('port');
        $this->assertSame(12345, $portProp->getValue($client));

        $localPortProp = $reflection->getProperty('localPort');
        $this->assertSame(54321, $localPortProp->getValue($client));
    }

    public function test_default_constructor_values(): void
    {
        $client = new SocketUdpClient();

        $reflection = new \ReflectionClass($client);
        $hostProp = $reflection->getProperty('host');
        $this->assertSame('api.anidb.net', $hostProp->getValue($client));

        $portProp = $reflection->getProperty('port');
        $this->assertSame(9000, $portProp->getValue($client));

        $localPortProp = $reflection->getProperty('localPort');
        $this->assertSame(9001, $localPortProp->getValue($client));
    }

    public function test_last_reply_host_initially_null(): void
    {
        $client = new SocketUdpClient();
        $this->assertNull($client->lastReplyHost());
    }

    public function test_last_reply_port_initially_null(): void
    {
        $client = new SocketUdpClient();
        $this->assertNull($client->lastReplyPort());
    }

    public function test_send_throws_when_socket_not_open(): void
    {
        $client = new SocketUdpClient();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('UDP socket not open');

        $client->send('TEST COMMAND');
    }

    public function test_close_is_safe_when_socket_not_open(): void
    {
        $client = new SocketUdpClient();

        // Should not throw
        $client->close();

        // S-anidb-15: the real closer — closing a never-opened client is a
        // true no-op: it neither invents a socket handle nor leaves one behind.
        $socketProp = (new \ReflectionClass($client))->getProperty('socket');
        $this->assertNull($socketProp->getValue($client));
    }

    public function test_close_twice_is_safe(): void
    {
        // phlix-anidb-054: open() now primes the destination, so the default
        // host needs the resolver seam injected — the unit suite never hits
        // real DNS (repo convention: inject the seams).
        $client = new SocketUdpClient(
            'api.anidb.net',
            9000,
            9001,
            null,
            null,
            null,
            static fn (string $host): array => ['127.0.0.1'],
        );
        $client->open();
        $client->close();

        // Should not throw
        $client->close();

        // S-anidb-15: the real closer — the second close finds the socket
        // already torn down and keeps it null (no double-free handle state).
        $socketProp = (new \ReflectionClass($client))->getProperty('socket');
        $this->assertNull($socketProp->getValue($client));
    }

    /**
     * @requires extension sockets
     */
    public function test_open_creates_socket_and_binds(): void
    {
        $client = new SocketUdpClient('api.anidb.net', 9000, 19001, null, null, null, static fn (string $host): array => ['127.0.0.1']);

        try {
            $client->open();

            // Verify socket is created via reflection
            $reflection = new \ReflectionClass($client);
            $socketProp = $reflection->getProperty('socket');
            $socket = $socketProp->getValue($client);

            $this->assertNotNull($socket);
            // PHP 8+ uses objects for sockets, not resources
            $this->assertIsObject($socket);
        } finally {
            $client->close();
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_open_and_close_cycle(): void
    {
        $client = new SocketUdpClient('api.anidb.net', 9000, 19002, null, null, null, static fn (string $host): array => ['127.0.0.1']);
        $socketProp = (new \ReflectionClass($client))->getProperty('socket');

        try {
            $client->open();
            $this->assertNotNull($socketProp->getValue($client));

            $client->close();
            $this->assertNull($socketProp->getValue($client));

            // S-anidb-15: the cycle's teeth — open() must work AGAIN after a
            // full close (test_open_and_close_clears_socket only pins the
            // null-after-close half; nothing proved a re-open could happen).
            $client->open();
            $this->assertNotNull($socketProp->getValue($client));
        } finally {
            $client->close();
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_open_and_close_clears_socket(): void
    {
        $client = new SocketUdpClient('api.anidb.net', 9000, 19004, null, null, null, static fn (string $host): array => ['127.0.0.1']);

        try {
            $client->open();

            // Verify socket is set after open
            $reflection = new \ReflectionClass($client);
            $socketProp = $reflection->getProperty('socket');
            $this->assertNotNull($socketProp->getValue($client));

            $client->close();

            // After close, socket should be null
            $this->assertNull($socketProp->getValue($client));
        } finally {
            $client->close();
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_open_throws_when_the_socket_factory_fails_to_create(): void
    {
        // phlix-anidb-066 (S-anidb-035): this slot held the retired S-anidb-15
        // honest-gap note — the socket_create() failure arm of open() could
        // not be forced without a seam, so it stayed untested. The
        // socketFactory seam (constructor-injectable, default socket_create)
        // retires that gap: a factory returning false must make open() throw
        // naming the create failure, and the loudly-failed open must leave
        // nothing behind (no socket, no bound-port memo — the same lifecycle
        // law as the bind-window and option-refusal arms). The captured
        // arguments pin the seam contract: the production AF_INET /
        // SOCK_DGRAM / SOL_UDP triple is what reaches it.
        $seen = null;
        $factory = static function (int $domain, int $type, int $protocol) use (&$seen): \Socket|false {
            $seen = [$domain, $type, $protocol];

            return false;
        };

        $client = new SocketUdpClient('127.0.0.1', 9000, 19311, null, null, null, null, null, $factory);
        $thrown = null;

        try {
            try {
                $client->open();
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }

            $this->assertNotNull($thrown, 'open() must throw when the socket factory returns false (phlix-anidb-066)');
            $this->assertStringContainsString('failed to create UDP socket', $thrown->getMessage());
        } finally {
            $client->close();
        }

        $this->assertSame([AF_INET, SOCK_DGRAM, SOL_UDP], $seen, 'the seam must receive the production socket triple');

        $socketProp = (new \ReflectionClass($client))->getProperty('socket');
        $this->assertNull($socketProp->getValue($client), 'a create-failure open() must not leave a socket behind');
        $this->assertNull($client->boundPort(), 'a create-failure open() must not leave the bound-port memo standing');
    }

    // ------------------------------------------------------------------
    // M-ANIDB-33 (review anidb srphp #15): a single hard-coded bind port
    // made a second instance on the same host die deterministically.
    // open() now slides over a small preferred-port window and exposes
    // the port it actually bound.
    // ------------------------------------------------------------------

    /**
     * @requires extension sockets
     */
    public function test_open_falls_back_to_next_port_in_window_when_preferred_is_taken(): void
    {
        // Blocker WITHOUT SO_REUSEADDR: a later SO_REUSEADDR bind on the same
        // port still fails (EADDRINUSE) — the deterministic collision shape.
        $blocker = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($blocker, 'socket_create for blocker failed');
        $bound = @socket_bind($blocker, '0.0.0.0', 19201);
        $this->assertTrue($bound, 'blocker failed to bind 19201');

        $client = new SocketUdpClient('api.anidb.net', 9000, 19201, null, null, null, static fn (string $host): array => ['127.0.0.1']);

        try {
            $client->open();

            $this->assertSame(19202, $client->boundPort(), 'expected the bind to slide one port');
        } finally {
            $client->close();
            @socket_close($blocker);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_bound_port_is_null_after_close(): void
    {
        $client = new SocketUdpClient('api.anidb.net', 9000, 19211, null, null, null, static fn (string $host): array => ['127.0.0.1']);

        try {
            $client->open();
            $this->assertNotNull($client->boundPort());
        } finally {
            $client->close();
        }

        $this->assertNull($client->boundPort());
    }

    /**
     * @requires extension sockets
     */
    public function test_close_clears_the_last_reply_origin_memo(): void
    {
        // phlix-anidb-043: the reply-origin memo is session state. After a
        // captured exchange it must not survive close() into the next
        // session — otherwise the first rejected-origin beat of a NEW
        // session compares against the OLD session's remembered origin and
        // the owner's heal arm (phlix-anidb-035) self-corrects only after
        // burning one origin-validation window on a truth that no longer
        // exists. Same lifecycle law as boundPort(): nothing describing a
        // closed socket outlives close().
        [$server, $client] = $this->loopbackPair(19541, 19492);

        try {
            $this->queueFromServer($server, $client, ['300 PONG']);
            $this->assertSame('300 PONG', $client->send('PING s=K'));
            $this->assertSame('127.0.0.1', $client->lastReplyHost(), 'precondition: the exchange captured an origin');
            $this->assertSame(19541, $client->lastReplyPort());
        } finally {
            $client->close();
            @socket_close($server);
        }

        $this->assertNull($client->lastReplyHost(), 'close() must null the reply-host memo (phlix-anidb-043)');
        $this->assertNull($client->lastReplyPort(), 'close() must null the reply-port memo (phlix-anidb-043)');
    }

    // -----------------------------------------------------------------
    // Framing-frame tolerance (review anidb__srphp M3) — real loopback
    // sockets, all frames pre-queued so the test never needs concurrency.
    // -----------------------------------------------------------------

    /**
     * @requires extension sockets
     */
    public function test_send_returns_the_first_result_frame_not_a_leading_001_ack(): void
    {
        [$server, $client] = $this->loopbackPair(19501, 19401);

        try {
            // The documented multi-frame shape: a 001 command-accepted ACK
            // precedes the 2xx result. The old single-read transport returned
            // the ACK and UdpClient's /^(200|201)\s/ AUTH regex failed on it.
            $this->queueFromServer($server, $client, ["001 AUTH 1 200\n", "200 K9SESSIONKEY LOGIN ACCEPTED"]);

            $reply = $client->send('AUTH user=u&pass=p&protover=3&client=phlix&clientver=1');

            $this->assertSame('200 K9SESSIONKEY LOGIN ACCEPTED', $reply);
            $this->assertSame('127.0.0.1', $client->lastReplyHost());
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_send_skips_stale_framing_frames_left_by_the_previous_command(): void
    {
        [$server, $client] = $this->loopbackPair(19502, 19411);

        try {
            // Desync-poison shape: a trailing 005 RELEASE from the PREVIOUS
            // exchange is still sitting in the buffer when the next command's
            // reply arrives. The old transport read it as this command's
            // response — the reply-stream poison the review flagged.
            $this->queueFromServer($server, $client, ["005 RELEASE s=1234", "300 PONG"]);

            $reply = $client->send('PING s=K9SESSIONKEY');

            $this->assertSame('300 PONG', $reply);
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_send_drains_stale_231_frame_when_animedesc_is_pending(): void
    {
        [$server, $client] = $this->loopbackPair(19511, 19431);

        try {
            $this->queueFromServer($server, $client, ["231 ANIME\n1|2", "233 ANIMEDESC\n0|0|text"]);

            $reply = $client->send('ANIMEDESC aid=1&part=0&s=K');

            $this->assertSame("233 ANIMEDESC\n0|0|text", $reply);
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_send_never_drains_error_frames_or_unknown_verbs(): void
    {
        [$server, $client] = $this->loopbackPair(19512, 19441);

        try {
            $this->queueFromServer($server, $client, ['506 INVALID SESSION']);
            $this->assertSame('506 INVALID SESSION', $client->send('ANIMEDESC aid=1&part=0&s=K'));

            $this->queueFromServer($server, $client, ['231 X']);
            $this->assertSame('231 X', $client->send('MYLIST s=K'));
        } finally {
            $this->closePair($server, $client);
        }
    }

    public function test_expected_codes_and_stale_classification(): void
    {
        $this->assertSame([233], SocketUdpClient::expectedResultCodes('ANIMEDESC aid=1'));
        $this->assertNull(SocketUdpClient::expectedResultCodes('MYLIST s=1'));
        $this->assertTrue(SocketUdpClient::isStaleResultFrame('230 ANIME', [233]));
        $this->assertFalse(SocketUdpClient::isStaleResultFrame('233 ANIMEDESC', [233]));
        $this->assertFalse(SocketUdpClient::isStaleResultFrame('555 BANNED', [233]));
        $this->assertFalse(SocketUdpClient::isStaleResultFrame('230 ANIME', null));
    }

    /**
     * @requires extension sockets
     */
    public function test_send_single_packet_result_is_returned_verbatim_as_before(): void {
        [$server, $client] = $this->loopbackPair(19503, 19421);

        try {
            // S-anidb-15: wire fidelity (TEST R-010) — double-quoted so the
            // frame carries a REAL newline, exactly what AniDB puts on the
            // wire; the old single-quoted '\n' tested the fixture's typo, not
            // the transport's multi-line behavior. Verbatim-return law holds.
            $this->queueFromServer($server, $client, ["230 ANIME\n1|0|2020|TV Series"]);

            $reply = $client->send('ANIME aid=1&amask=00f0f0f0000000');

            $this->assertSame("230 ANIME\n1|0|2020|TV Series", $reply);
        } finally {
            $this->closePair($server, $client);
        }
    }

    public function test_is_framing_frame_classifies_protocol_overhead_only(): void
    {
        // Framing/overhead: 001 ACK, 002 continuation fragment, 005 RELEASE.
        $this->assertTrue(SocketUdpClient::isFramingFrame('001 AUTH 1 200'));
        $this->assertTrue(SocketUdpClient::isFramingFrame("002 4 continuation data\nrest"));
        $this->assertTrue(SocketUdpClient::isFramingFrame('005 RELEASE s=9'));
        // Every AniDB result code family must classify as a RESULT — including
        // lookalike numeric lines, which must NOT be skipped.
        $this->assertFalse(SocketUdpClient::isFramingFrame('200 K9 LOGIN ACCEPTED'));
        $this->assertFalse(SocketUdpClient::isFramingFrame("230 ANIME\n1|0"));
        $this->assertFalse(SocketUdpClient::isFramingFrame('300 PONG'));
        $this->assertFalse(SocketUdpClient::isFramingFrame('250 2 123 456'));
        $this->assertFalse(SocketUdpClient::isFramingFrame('506 SESSION EXPIRED'));
        $this->assertFalse(SocketUdpClient::isFramingFrame('0011 NOT-A-REAL-FRAME'));
        $this->assertFalse(SocketUdpClient::isFramingFrame('001NO-SPACE-RESULT'));
    }

    // -----------------------------------------------------------------
    // Wire integrity (phlix-anidb-036 / phlix-anidb-041) — offline proof on
    // local UDP socket pairs; the live-analog (real 002 multi-packet
    // reassembly, true partial-send injection) needs a credentialed AniDB
    // endpoint and stays the disclosed residual.
    // -----------------------------------------------------------------

    /**
     * @requires extension sockets
     */
    public function test_send_refuses_an_oversized_datagram_instead_of_returning_it_truncated(): void
    {
        // Seam the MTU contract down to 16 bytes; the fake endpoint delivers
        // one larger datagram. Without MSG_TRUNC detection the transport
        // would hand back the first 16 bytes ("230 ANIME\n1|0|2") as if it
        // were the whole reply — a bogus short body. With detection the
        // exchange is refused explicitly: null, origin still captured.
        [$server, $client] = $this->loopbackPair(19521, 19451, 5.0, 16);

        try {
            $this->queueFromServer($server, $client, ["230 ANIME\n1|0|2020|TV Series padded past the seam"]);

            $reply = $client->send('ANIME aid=1&amask=00f0f0f0000000');

            $this->assertNull($reply, 'an oversize datagram must be refused, not returned truncated');
            $this->assertSame('127.0.0.1', $client->lastReplyHost());
            $this->assertSame(19521, $client->lastReplyPort());
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_datagram_at_the_exact_ceiling_is_not_refused(): void
    {
        // Teeth on the strict > comparison: a datagram exactly at the read
        // ceiling is NOT oversize and flows to the normal result path.
        $frame = str_pad('300 PONG', 16, '.'); // exactly 16 bytes
        $this->assertSame(16, strlen($frame));

        [$server, $client] = $this->loopbackPair(19522, 19452, 5.0, 16);

        try {
            $this->queueFromServer($server, $client, [$frame]);

            $reply = $client->send('PING s=K');

            $this->assertSame($frame, $reply);
            $this->assertSame(19522, $client->lastReplyPort());
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_default_ceiling_refuses_one_byte_over_the_mtu_contract(): void
    {
        // Same law at the production seam default (1400): 1401 bytes refuse,
        // 1400 bytes pass — the contract boundary, not a test-only size.
        $atCeiling = '230 ANIME ' . str_repeat('x', 1390); // 10 + 1390 = 1400
        $overCeiling = '230 ANIME ' . str_repeat('x', 1391); // 1401
        $this->assertSame(1400, strlen($atCeiling));
        $this->assertSame(1401, strlen($overCeiling));

        [$server, $client] = $this->loopbackPair(19523, 19453, 2.0);

        try {
            $this->queueFromServer($server, $client, [$overCeiling]);
            $this->assertNull($client->send('ANIME aid=1&amask=00f0f0f0000000'), '1401 bytes must be refused');

            $this->queueFromServer($server, $client, [$atCeiling]);
            $this->assertSame($atCeiling, $client->send('ANIME aid=1&amask=00f0f0f0000000'), '1400 bytes must pass');
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_send_fails_fast_when_the_datagram_cannot_leave_the_socket(): void
    {
        // sendto() return law (phlix-anidb-036): EMSGSIZE — no UDP datagram
        // can exceed the 65507-byte wire — makes sendto() return false. The
        // return check must abort BEFORE the reply loop, proven by bounding
        // a 30 s response budget: an unguarded fall-through would wait (and
        // this test would take half a minute and still fail the assertion).
        // phlix-anidb-020: the destination arrives pre-resolved through the
        // DNS seam (TEST-NET-3 numeric — route-independent, hermetic) so the
        // only thing this exchange can trip is the oversized datagram itself.
        $client = new SocketUdpClient(
            'api.anidb.net',
            9000,
            19461,
            null,
            30.0,
            null,
            static fn (string $host): array => ['203.0.113.7'],
        );
        $client->open();

        try {
            $start = microtime(true);
            $reply = $client->send(str_repeat('A', 70000));
            $elapsed = microtime(true) - $start;

            $this->assertNull($reply);
            $this->assertLessThan(5.0, $elapsed, 'a refused send must not enter the reply wait');
            $this->assertNull($client->lastReplyHost(), 'no datagram was received — nothing to capture');
        } finally {
            $client->close();
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_foreign_origin_datagram_ends_the_wait_before_the_skip_arms_run(): void
    {
        // phlix-anidb-041 offline proof. A stranger socket (different source
        // port than the endpoint the transport dials) fires a 001 framing
        // frame — the flood shape that under the old capture-only design was
        // silently SKIPPED, consuming the whole budget until the genuine
        // reply timed out or arrived behind more junk. With the owner's
        // validator wired, the foreign frame ends the exchange on arrival
        // and is surfaced (the owner's udpSend path owns drop + memo heal);
        // the genuine reply behind it is left unconsumed for the next
        // exchange.
        [$server, $client] = $this->loopbackPair(19531, 19471);
        $stranger = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($stranger, 'socket_create for stranger failed');
        $this->assertTrue(@socket_bind($stranger, '127.0.0.1', 19481), 'stranger bind failed');

        $serverPort = 19531;
        // Owner-side law (what UdpClient wires in production): only frames
        // from the dialed endpoint are replies.
        $client->setReplyOriginValidator(
            static fn (string $host, int $port): bool => $host === '127.0.0.1' && $port === $serverPort
        );

        try {
            $this->queueFromStranger($stranger, $client, ['001 FOREIGN-ACK junk']);
            $this->queueFromServer($server, $client, ['300 PONG']);

            $reply = $client->send('PING s=K');

            $this->assertSame('001 FOREIGN-ACK junk', $reply, 'foreign frame must surface to the owner immediately');
            $this->assertSame('127.0.0.1', $client->lastReplyHost());
            $this->assertSame(19481, $client->lastReplyPort());

            // The genuine PONG survived the abort — next exchange gets it.
            $this->assertSame('300 PONG', $client->send('PING s=K'));
            $this->assertSame(19531, $client->lastReplyPort());
        } finally {
            $this->closePair($server, $client);
            @socket_close($stranger);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_frames_from_a_trusted_origin_flow_through_the_validator_unchanged(): void
    {
        // Byte-identity control: with a validator that ACCEPTS the fake
        // endpoint, the framing-skip / stale-drain / return sequence is the
        // pre-041 one — the seam never eats legitimate traffic.
        [$server, $client] = $this->loopbackPair(19532, 19472);
        $serverPort = 19532;
        $client->setReplyOriginValidator(
            static fn (string $host, int $port): bool => $host === '127.0.0.1' && $port === $serverPort
        );

        try {
            $this->queueFromServer($server, $client, ['001 PING 1 300', '300 PONG']);

            $this->assertSame('300 PONG', $client->send('PING s=K'));
            $this->assertSame(19532, $client->lastReplyPort());
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_oversized_datagram_from_a_foreign_origin_carries_the_origin_up_to_the_owner(): void
    {
        // phlix-anidb-046 acceptance. Two arms meet on an oversize
        // datagram: the 036 refusal (null body, origin only in the
        // accessors) and the 041 origin law (surface the frame so the
        // owner's udpSend runs its 035/020 memo-expiry arms). The law:
        // origin FIRST. A wrong-origin oversize frame must be handed up
        // with its origin — swallowing it as "just another oversize
        // refusal" skips origin accounting entirely and leaves a DNS
        // rotation unhealed behind a spoof. If the oversize arm ever ran
        // before the validator arm, phase 2 below would return null and
        // the stranger origin would never reach the owner.
        [$server, $client] = $this->loopbackPair(19542, 19493, 5.0, 16);
        $stranger = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($stranger, 'socket_create for stranger failed');
        $this->assertTrue(@socket_bind($stranger, '127.0.0.1', 19494), 'stranger bind failed');

        $serverPort = 19542;
        $client->setReplyOriginValidator(
            static fn (string $host, int $port): bool => $host === '127.0.0.1' && $port === $serverPort
        );

        $oversize = str_pad("230 ANIME\n1|0|2020|TV Series", 48, '.');
        $this->assertGreaterThan(16, strlen($oversize));

        try {
            // 036 stays intact: oversize from the RIGHT origin remains a
            // null refusal — the kernel-clipped prefix must never flow.
            $this->queueFromServer($server, $client, [$oversize]);
            $this->assertNull($client->send('ANIME aid=1&amask=00f0f0f0000000'), 'a right-origin oversize frame stays refused');
            $this->assertSame(19542, $client->lastReplyPort(), 'the oversize refusal still captures the origin for diagnostics');

            // 046: oversize from a WRONG origin is surfaced with its
            // origin — the validator arm precedes the oversize refusal.
            $this->queueFromStranger($stranger, $client, [$oversize]);
            $reply = $client->send('ANIME aid=1&amask=00f0f0f0000000');
            $this->assertNotNull($reply, 'a foreign oversize frame must reach the owner, not be swallowed as an oversize refusal');
            $this->assertSame(trim(substr($oversize, 0, 16)), $reply, 'the surfaced body is the kernel-clipped prefix; the owner drops it by origin');
            $this->assertSame('127.0.0.1', $client->lastReplyHost());
            $this->assertSame(19494, $client->lastReplyPort(), 'the stranger origin is carried up for the 035/020 heal arms');
        } finally {
            $this->closePair($server, $client);
            @socket_close($stranger);
        }
    }

    public function test_udpclient_wires_the_origin_law_into_a_socket_transport(): void
    {
        // The wiring law (phlix-anidb-041): UdpClient's constructor hands
        // its own isValidReplyOrigin() to any SocketUdpClient transport —
        // including transports the provider constructs and injects — so the
        // transport consults the owner's truth per datagram without ever
        // learning origins itself. Reflection reads the seam because a
        // behavior proof would need the full socket dance; the callable's
        // own verdicts pin the truth table. The client is HELD (the seam
        // crosses through a WeakReference by design — see the deferral
        // assertion below).
        $settings = ['username' => 'tester', 'api_key' => 'key'];
        $transport = new SocketUdpClient('api.anidb.net', 9000, 19491);
        $client = new UdpClient($settings, $transport, null, ['203.0.113.7', 'api.anidb.net']);

        $property = (new \ReflectionClass($transport))->getProperty('replyOriginValidator');
        $validator = $property->getValue($transport);

        $this->assertIsCallable($validator, 'UdpClient must wire the origin law into the production transport');
        $this->assertTrue($validator('203.0.113.7', 9000));
        $this->assertTrue($validator('api.anidb.net', 9000));
        $this->assertFalse($validator('198.51.100.9', 9000), 'foreign host must be rejected by the wired law');
        $this->assertFalse($validator('203.0.113.7', 9001), 'foreign port must be rejected by the wired law');

        // Cycle-free law: the seam must hold no strong edge back to the
        // owner. Dropping the client reaps it immediately and the predicate
        // defers (true = pre-041 capture-only stance), proving the
        // WeakReference crossing.
        unset($client);
        $this->assertTrue($validator('198.51.100.9', 9000), 'a reaped owner must leave the transport deferring, not blocking');
    }

    /**
     * Build a fake AniDB server socket + a client transport bound nearby on
     * loopback. Ports are fixed (matching the established precedent of this
     * file) and far from the 9000/9001 production pair. The budget and
     * datagram-ceiling seams pass through for wire-integrity tests
     * (phlix-anidb-033 precedent: inject, never reflect, the framing shape).
     *
     * @return array{0: \Socket, 1: SocketUdpClient}
     */
    private function loopbackPair(int $serverPort, int $clientLocalPort, ?float $budget = null, ?int $maxDatagramBytes = null): array
    {
        $server = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($server, 'socket_create for fake server failed');
        $this->assertTrue(@socket_bind($server, '127.0.0.1', $serverPort), "server bind {$serverPort} failed");

        $client = new SocketUdpClient('127.0.0.1', $serverPort, $clientLocalPort, null, $budget, $maxDatagramBytes);
        $client->open();

        return [$server, $client];
    }

    /**
     * Deliver pre-canned datagrams to the client's bound port without waiting
     * for its command (loopback is instantaneous; the client's own sendto is
     * what its reply-origin check then sees — this staging only pre-fills the
     * receive buffer, exactly the state a live stale/ACK sequence produces).
     */
    private function queueFromServer(\Socket $server, SocketUdpClient $client, array $frames): void
    {
        $boundPort = $client->boundPort();
        $this->assertNotNull($boundPort);
        foreach ($frames as $frame) {
            $sent = @socket_sendto($server, $frame, strlen($frame), 0, '127.0.0.1', $boundPort);
            $this->assertNotFalse($sent, 'queueing a frame to the client failed');
        }
    }

    private function closePair(\Socket $server, SocketUdpClient $client): void
    {
        $client->close();
        @socket_close($server);
    }

    /**
     * Deliver datagrams to the client's bound port from a DIFFERENT source
     * endpoint than the one the transport dials — the off-path "reply" shape
     * an on-path attacker fires at the wildcard port (phlix-anidb-041).
     */
    private function queueFromStranger(\Socket $stranger, SocketUdpClient $client, array $frames): void
    {
        $boundPort = $client->boundPort();
        $this->assertNotNull($boundPort);
        foreach ($frames as $frame) {
            $sent = @socket_sendto($stranger, $frame, strlen($frame), 0, '127.0.0.1', $boundPort);
            $this->assertNotFalse($sent, 'queueing a foreign frame to the client failed');
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_open_throws_when_entire_bind_window_is_taken(): void
    {
        /** @var list<\Socket> $blockers */
        $blockers = [];

        try {
            for ($port = 19301; $port <= 19308; $port++) {
                $blocker = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
                $this->assertNotFalse($blocker, 'socket_create for blocker failed');
                $this->assertTrue(@socket_bind($blocker, '0.0.0.0', $port), "blocker bind {$port} failed");
                $blockers[] = $blocker;
            }

            $client = new SocketUdpClient('api.anidb.net', 9000, 19301);

            $this->expectException(\RuntimeException::class);
            $client->open();
        } finally {
            foreach ($blockers as $blocker) {
                @socket_close($blocker);
            }
        }
    }

    // -------------------------------------------------------------------------
    // phlix-anidb-020 — pre-resolved destinations (DNS seam + dial memo)
    // -------------------------------------------------------------------------

    /**
     * Build a fake AniDB server socket on loopback plus a transport whose
     * destination is a NAME only the injected DNS seam can turn into an
     * address — every exchange therefore proves socket_sendto() was handed
     * the pre-resolved numeric IP, never the name (.invalid is reserved
     * permanently unresolvable by RFC 6761, so a lingering hostname argument
     * cannot fake its way through the kernel resolver either).
     *
     * @return array{0: \Socket, 1: SocketUdpClient}
     */
    private function dialThroughResolver(int $serverPort, int $clientLocalPort, string $host, callable $dnsResolver, ?callable $clock = null, ?float $budget = 2.0): array
    {
        $server = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($server, 'socket_create for fake server failed');
        $this->assertTrue(@socket_bind($server, '127.0.0.1', $serverPort), "server bind {$serverPort} failed");

        $client = new SocketUdpClient($host, $serverPort, $clientLocalPort, null, $budget, null, $dnsResolver, $clock);
        $client->open();

        return [$server, $client];
    }

    /**
     * @requires extension sockets
     */
    public function test_send_dials_the_pre_resolved_numeric_ip_never_the_hostname(): void
    {
        // The acceptance law itself: the configured host is unresolvable by
        // any resolver, and only the seam knows the numeric address — a
        // reply arriving at all proves socket_sendto() saw the resolved IP.
        $resolverCalled = false;
        $resolver = function (string $host) use (&$resolverCalled): array {
            $resolverCalled = true;

            return ['127.0.0.1'];
        };

        [$server, $client] = $this->dialThroughResolver(19601, 19602, 'api.anidb.test.invalid', $resolver);

        try {
            $this->queueFromServer($server, $client, ['300 PONG']);
            $this->assertSame('300 PONG', $client->send('PING s=K'));
            $this->assertSame('127.0.0.1', $client->lastReplyHost());
            $this->assertTrue($resolverCalled, 'a named destination must consult the DNS seam at the connect boundary (phlix-anidb-054)');
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_destination_memo_resolves_the_name_at_most_once_per_ttl(): void
    {
        // Hot-path law: resolution is not per-packet. Two full exchanges on
        // one fresh memo must cost exactly one DNS call.
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['127.0.0.1'];
        };

        [$server, $client] = $this->dialThroughResolver(19603, 19604, 'api.anidb.test.invalid', $resolver);

        try {
            $this->queueFromServer($server, $client, ['300 PONG-1']);
            $this->assertSame('300 PONG-1', $client->send('PING s=1'));

            $this->queueFromServer($server, $client, ['300 PONG-2']);
            $this->assertSame('300 PONG-2', $client->send('PING s=2'));

            $this->assertSame(1, $calls, 'the second send must ride the memo, not DNS');
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_numeric_host_never_reaches_the_dns_seam(): void
    {
        // Operators (and every loopback test in this file) may configure a
        // numeric destination directly — the bypass must hold so no DNS
        // outage can ever interpose itself on an already-numeric dial.
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['127.0.0.1'];
        };

        [$server, $client] = $this->dialThroughResolver(19605, 19606, '127.0.0.1', $resolver);

        try {
            $this->queueFromServer($server, $client, ['300 PONG']);
            $this->assertSame('300 PONG', $client->send('PING s=K'));
            $this->assertSame(0, $calls, 'a numeric host must skip resolution entirely');
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_unresolvable_destination_returns_null_without_paying_the_reply_wait(): void
    {
        // Fail-closed arm: a DNS outage makes the seam return false — open()
        // primes nothing, and send() must refuse BEFORE the kernel sees
        // anything, surfacing null fast so the owner's flood gate paces the
        // retry. The 30 s budget with a sub-5 s elapsed pins that no reply
        // wait is paid; the memo stays expired, so the next boundary prime
        // retries resolution (pinning no last-known-good stale fallback).
        $resolver = static fn (string $host): array|false => false;

        $client = new SocketUdpClient('api.anidb.test.invalid', 19699, 19607, null, 30.0, null, $resolver);

        // phlix-anidb-010 (S-anidb-008): the failure arm now names itself —
        // the AnidbFloodIntervalTest redirect idiom keeps this EXPECTED
        // notice out of the console capture.
        $scratch = (string) tempnam(sys_get_temp_dir(), 'anidb-expected-log-');
        $prev = ini_set('error_log', $scratch);

        try {
            $client->open();

            $start = microtime(true);
            $reply = $client->send('PING s=K');
            $elapsed = microtime(true) - $start;

            $this->assertNull($reply);
            $this->assertLessThan(5.0, $elapsed, 'an unresolved destination must not enter the reply wait');
            $this->assertNull($client->lastReplyHost(), 'nothing left the socket — nothing to capture');
        } finally {
            ini_set('error_log', (string) $prev);
            @unlink($scratch);
            $client->close();
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_lapsed_destination_memo_refreshes_at_the_prime_not_the_send_path(): void
    {
        // Simulated DNS rotation (the finding's production scenario): two
        // fake AniDB endpoints live on the loopback /8 — 127.0.0.1 and
        // 127.0.0.2 — and the seam serves the old IP first, the new one once
        // the injected clock reports the TTL elapsed. phlix-anidb-054 law:
        // the send that FINDS the memo lapsed must not pay for the lookup —
        // it fails closed fast (the seam counter stays at one), and the next
        // boundary prime re-resolves. The exchange after the prime arriving
        // from 127.0.0.2 is only explainable by the refreshed numeric dial:
        // no real environment lets an A-record flip on demand.
        $now = 100000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };

        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return $calls === 1 ? ['127.0.0.1'] : ['127.0.0.2'];
        };

        $serverOld = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($serverOld, 'socket_create for old server failed');
        $this->assertTrue(@socket_bind($serverOld, '127.0.0.1', 19608), 'old server bind 19608 failed');

        $serverNew = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($serverNew, 'socket_create for new server failed');
        $this->assertTrue(@socket_bind($serverNew, '127.0.0.2', 19608), 'new server bind 127.0.0.2:19608 failed');

        $client = new SocketUdpClient('api.anidb.test.invalid', 19608, 19609, null, 2.0, null, $resolver, $clock);
        $client->open();

        try {
            $this->queueFromServer($serverOld, $client, ['300 PONG-OLD']);
            $this->assertSame('300 PONG-OLD', $client->send('PING s=1'));
            $this->assertSame('127.0.0.1', $client->lastReplyHost());
            $this->assertSame(1, $calls, 'open() primed the memo once — no per-packet resolution');

            $now += 3601.0; // the TTL lapses between exchanges, as in production

            // The send that finds the memo lapsed fails CLOSED and fast: no
            // datagram leaves, no reply wait is paid, and the seam is not
            // entered — the hot-path law itself. Against the pre-054 shape
            // this leg is red: the old send() resolved inline here.
            $this->assertNull($client->send('PING s=2'), 'a lapsed dial memo must fail the exchange, not trigger a synchronous lookup');
            $this->assertSame(1, $calls, 'send() must never enter the DNS seam, even to refresh (phlix-anidb-054)');

            // The connect-boundary prime (open() / the owner's per-lookup
            // refresh arm) pays for the rotation once...
            $this->assertTrue($client->primeDestination());
            $this->assertSame(2, $calls);

            // ...and the exchange after it dials the rotated numeric IP.
            $this->queueFromServer($serverNew, $client, ['300 PONG-NEW']);
            $this->assertSame('300 PONG-NEW', $client->send('PING s=3'));
            $this->assertSame('127.0.0.2', $client->lastReplyHost(), 'the rotated numeric dial is the only endpoint that can answer');
        } finally {
            $client->close();
            @socket_close($serverOld);
            @socket_close($serverNew);
        }
    }

    // -----------------------------------------------------------------
    // Receive-loop robustness (review anidb-044 / anidb-045 / anidb-048) —
    // each arm proven red-first against the loopback fixture.
    // -----------------------------------------------------------------

    /**
     * @requires extension sockets
     * @requires extension pcntl
     */
    public function test_signal_interrupted_select_re_polls_the_remaining_budget(): void
    {
        // phlix-anidb-044: PHP folds EINTR into the same socket_select()
        // false as a genuine socket fault, and the old arm returned false
        // immediately — a signal arriving mid-wait truncated the exchange
        // into a spurious null reply (the caller then negative-caches per
        // anidb-040's shape). The repo's own idiom (scripts/
        // security-audit-check.php: "signal-interrupted select; the deadline
        // still bounds the loop") re-polls. Proof: the SIGALRM handler
        // delivers the PONG from the fake endpoint DURING the interrupted
        // wait — the old shape ends the exchange null even though the reply
        // is already sitting in the receive buffer; the fixed shape re-polls
        // the remaining budget and returns it.
        [$server, $client] = $this->loopbackPair(19701, 19711, 5.0);
        $boundPort = $client->boundPort();
        $this->assertNotNull($boundPort);

        $asyncWas = pcntl_async_signals(true);
        $previous = pcntl_signal_get_handler(SIGALRM);

        try {
            pcntl_signal(SIGALRM, static function () use ($server, $boundPort): void {
                @socket_sendto($server, '300 PONG', 8, 0, '127.0.0.1', $boundPort);
            });

            pcntl_alarm(1);
            $reply = $client->send('PING s=K');
            pcntl_alarm(0);

            $this->assertSame('300 PONG', $reply, 'a signal-interrupted wait must re-poll the remaining budget (phlix-anidb-044)');
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previous);
            pcntl_async_signals($asyncWas);
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_open_fails_loudly_when_the_kernel_refuses_the_socket_timeouts(): void
    {
        // phlix-anidb-045: open() applied SO_RCVTIMEO/SO_SNDTIMEO and threw
        // the return values away — a platform refusal silently cost the
        // transport its blocking-socket timeout guard. The kernel refusal is
        // reachable through the budget seam: a sub-second remainder that
        // rounds to a full second's worth of microseconds (usec = 1000000)
        // is out of domain (EINVAL/EDOM) and socket_set_option() returns
        // false. The law: open() fails loudly, and the loudly-failed open
        // leaves nothing bound behind (same teardown as the bind-window
        // exhaustion arm above).
        $client = new SocketUdpClient('127.0.0.1', 19702, 19712, null, 0.9999999);
        $thrown = null;

        try {
            try {
                $client->open();
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }

            $this->assertNotNull($thrown, 'open() must fail loudly when the kernel refuses SO_RCVTIMEO (phlix-anidb-045)');
            $this->assertStringContainsString('SO_RCVTIMEO', $thrown->getMessage(), 'the loud failure must name the refused option');

            $socketProp = (new \ReflectionClass($client))->getProperty('socket');
            $this->assertNull($socketProp->getValue($client), 'a failed open() must not leave a bound socket behind');
            $this->assertNull($client->boundPort(), 'a failed open() must not leave the bound-port memo standing');
        } finally {
            $client->close();
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_zero_byte_datagram_never_satisfies_the_reply_wait(): void
    {
        // phlix-anidb-048: the receive loop tested the read with `!== false`,
        // so a strlen-0 datagram — permitted by RFC 768, trivially planted
        // on the wildcard port — satisfied the wait and send() returned ''.
        // Callers classify '' as an ANSWER (describeAnime's non-233 rule
        // negative-caches "no description"; fetchAnimeDetails reads a
        // definite failure code), minting a false verdict from one empty
        // packet. The law: skip zero-byte reads and keep polling to the
        // deadline.
        [$server, $client] = $this->loopbackPair(19703, 19713, 1.0);

        try {
            // Phase 1: an empty datagram ALONE must not answer the wait —
            // the exchange ends as the bounded timeout (null), never ''.
            $this->queueFromServer($server, $client, ['']);
            $this->assertNull($client->send('PING s=K'), 'a strlen-0 datagram must never be returned as a reply (phlix-anidb-048)');

            // Phase 2: an empty datagram ahead of the real reply is skipped
            // inside the same budget — the genuine frame still arrives.
            $this->queueFromServer($server, $client, ['', '300 PONG']);
            $this->assertSame('300 PONG', $client->send('PING s=K'), 'the wait must skip zero-byte noise to the real reply (phlix-anidb-048)');
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_expire_destination_memo_forces_re_resolution(): void
    {
        // The heal seam itself (phlix-anidb-035 law mirrored to the dial
        // side): expireDestinationMemo() parks the stamp on the 0.0 expired
        // sentinel — a refused reply origin must never leave a stale
        // destination dialed. phlix-anidb-054 narrowed what "heal" costs:
        // expiry is a pure MARK. The next send must fail closed WITHOUT
        // touching the seam (the finding's burst-re-entry cost — the old
        // shape made that send pay a synchronous lookup on the hot path),
        // and the next prime re-resolves exactly once.
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['127.0.0.1'];
        };

        [$server, $client] = $this->dialThroughResolver(19610, 19611, 'api.anidb.test.invalid', $resolver);

        try {
            $this->queueFromServer($server, $client, ['300 PONG-1']);
            $this->assertSame('300 PONG-1', $client->send('PING s=1'));
            $this->assertSame(1, $calls, 'open() primed the memo once');

            $property = (new \ReflectionClass($client))->getProperty('destinationIpResolvedAt');
            $this->assertGreaterThan(0.0, $property->getValue($client), 'a resolved destination must stamp the clock');

            $client->expireDestinationMemo();
            $this->assertSame(0.0, $property->getValue($client), 'the heal must park the stamp on the expired sentinel');

            $this->queueFromServer($server, $client, ['300 PONG-2']);
            $this->assertNull($client->send('PING s=2'), 'an expired dial memo must fail the exchange closed');
            $this->assertSame(1, $calls, 'the failing send must not enter the DNS seam (phlix-anidb-054)');

            // The boundary prime heals: exactly one re-resolution, not a
            // stale fallback — and the frame still queued from the failed
            // exchange answers the next send on the refreshed dial.
            $this->assertTrue($client->primeDestination());
            $this->assertSame(2, $calls, 'expiry must force exactly one re-resolution, at the prime');
            $this->assertSame('300 PONG-2', $client->send('PING s=2'));
        } finally {
            $this->closePair($server, $client);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_send_performs_no_synchronous_dns_lookup(): void
    {
        // phlix-anidb-054 acceptance, two shapes:
        //
        // (1) Red-first fake-resolver proof: a counting seam DISARMED before
        // the connect-boundary primes and armed after them. Every exchange
        // that under the old law could still resolve — fresh memo, expired
        // memo, never-resolved memo — must leave the armed counter at zero.
        // Against the pre-054 send path the expired-memo leg is red: the old
        // destinationAddress() entered the seam from inside send().
        //
        // (2) Grep pin: the send path — send() itself plus the memo read it
        // performs — contains neither gethostbynamel nor a dnsResolver call,
        // and the seam's only call site in the whole file is inside
        // primeDestination().
        $calls = 0;
        $armed = false;
        $resolver = function (string $host) use (&$calls, &$armed): array {
            if ($armed) {
                $calls++;
            }

            return ['127.0.0.1'];
        };

        [$server, $client] = $this->dialThroughResolver(19617, 19618, 'api.anidb.test.invalid', $resolver);
        $armed = true;

        try {
            // Fresh memo: the exchange rides it, seam untouched.
            $this->queueFromServer($server, $client, ['300 PONG-1']);
            $this->assertSame('300 PONG-1', $client->send('PING s=1'));
            $this->assertSame(0, $calls, 'a send on a fresh memo must not enter the seam');

            // Expired memo (the heal mark): the exchange fails closed, seam
            // still untouched — this is the leg the finding named.
            $client->expireDestinationMemo();
            $this->queueFromServer($server, $client, ['300 PONG-2']);
            $this->assertNull($client->send('PING s=2'));
            $this->assertSame(0, $calls, 'a send on an expired memo must not enter the seam (phlix-anidb-054)');

            // Never-resolved memo (cold DNS at prime): still fails closed on
            // the send path; only the prime may enter the seam.
            $this->assertNull($client->send('PING s=3'));
            $this->assertSame(0, $calls);
            $this->assertTrue($client->primeDestination());
            $this->assertSame(1, $calls, 'the prime is the only seam reader');

            // (2) Grep pin over the real source.
            $ref = new \ReflectionClass($client);
            $file = file_get_contents((string) $ref->getFileName());
            $this->assertIsString($file);

            foreach (['send', 'dialedDestination'] as $hotPath) {
                $method = $ref->getMethod($hotPath);
                $lines = explode("\n", $file);
                $body = implode("\n", array_slice($lines, (int) $method->getStartLine() - 1, (int) $method->getEndLine() - (int) $method->getStartLine() + 1));
                $this->assertStringNotContainsString('gethostbynamel', $body, "{$hotPath}() must not contain a synchronous DNS lookup");
                $this->assertStringNotContainsString('dnsResolver', $body, "{$hotPath}() must not enter the DNS seam");
            }

            $prime = $ref->getMethod('primeDestination');
            $primeLines = explode("\n", $file);
            $primeBody = implode("\n", array_slice($primeLines, (int) $prime->getStartLine() - 1, (int) $prime->getEndLine() - (int) $prime->getStartLine() + 1));
            $this->assertStringContainsString('($this->dnsResolver)', $primeBody, 'primeDestination() is the seam reader');
            $this->assertSame(1, substr_count($file, '($this->dnsResolver)'), 'the seam has exactly one call site — the prime');
        } finally {
            $this->closePair($server, $client);
        }
    }

    // -------------------------------------------------------------------------
    // phlix-anidb-010 (S-anidb-008) — the memo is a rotating A-record set, not
    // a single pinned address; the resolver-failure arm names itself.
    // -------------------------------------------------------------------------

    /**
     * @requires extension sockets
     */
    public function test_heal_rotates_the_dial_to_the_next_a_record_instead_of_repinning_the_silent_one(): void
    {
        // The finding's production shape: api.anidb.net answers with several
        // A records and the memo pinned records[0] for a full TTL — when that
        // one address went silent, every sibling stayed untried while the
        // session ate reply budgets. Two fake AniDB edges live on the
        // loopback /8 (127.0.0.1 and 127.0.0.2, same port); ONLY .2 answers.
        // The seam serves both records on every resolution.
        //
        // The law, three legs:
        // (1) the heal mark (expireDestinationMemo — what both the owner's
        //     rejected-origin arm and the new timeout-streak arm write)
        //     advances the dial cursor, so the next prime dials the sibling;
        // (2) a plain TTL re-resolution of the SAME set does NOT rotate —
        //     the cursor rides the heal, not the resolver, so a re-prime
        //     cannot silently re-pin the address that just went silent;
        // (3) the rotation costs no extra resolution: the healed prime
        //     enters the seam exactly once, like any other expiry heal.
        // Against the pre-010 source leg (1) is red: the old prime re-pinned
        // records[0] and the old expire was a bare stamp write.
        $serverSilent = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($serverSilent, 'socket_create for silent edge failed');
        $this->assertTrue(@socket_bind($serverSilent, '127.0.0.1', 19741), 'silent edge bind failed');

        $serverLive = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($serverLive, 'socket_create for live edge failed');
        $this->assertTrue(@socket_bind($serverLive, '127.0.0.2', 19741), 'live edge bind 127.0.0.2 failed');

        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['127.0.0.1', '127.0.0.2'];
        };

        $client = new SocketUdpClient('api.anidb.test.invalid', 19741, 19742, null, 2.0, null, $resolver);
        $client->open();

        $ref = new \ReflectionClass($client);
        $ipProp = $ref->getProperty('destinationIp');
        $cursorProp = $ref->getProperty('destinationCursor');

        try {
            $this->assertSame('127.0.0.1', $ipProp->getValue($client), 'the first prime dials the resolver order');
            $this->assertSame(0, $cursorProp->getValue($client));

            // Leg (1): the heal rotates. The silent edge holds the slot the
            // dial memo names; the mark moves the cursor and the next prime
            // dials the sibling — which answers.
            $client->expireDestinationMemo();
            $this->assertSame(1, $cursorProp->getValue($client), 'the heal mark must advance the dial cursor');
            $this->assertTrue($client->primeDestination());
            $this->assertSame(2, $calls, 'the healed prime enters the seam exactly once');
            $this->assertSame('127.0.0.2', $ipProp->getValue($client), 'the healed memo must dial the next A record');

            $this->queueFromServer($serverLive, $client, ['300 PONG-B']);
            $this->assertSame('300 PONG-B', $client->send('PING s=1'), 'only the rotated dial can be answered');

            // Leg (2): the rotated dial carries ordinary exchanges — the
            // cursor only moves on heal marks, and an answered exchange is
            // not one.
            $this->queueFromServer($serverLive, $client, ['300 PONG-B2']);
            $this->assertSame('300 PONG-B2', $client->send('PING s=2'));
            $this->assertSame(1, $cursorProp->getValue($client), 'an answered exchange never moves the cursor');

            // Leg (3): a second heal on the live set wraps the cursor, and
            // an answering exchange in between keeps the dial where it is.
            $client->expireDestinationMemo();
            $this->assertSame(0, $cursorProp->getValue($client), 'the cursor wraps the record set');
            $this->assertTrue($client->primeDestination());
            $this->assertSame(3, $calls);
            $this->assertSame('127.0.0.1', $ipProp->getValue($client));
        } finally {
            $client->close();
            @socket_close($serverSilent);
            @socket_close($serverLive);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_single_a_record_heal_does_not_rotate_and_double_expire_does_not_skip(): void
    {
        // Two edges of the rotation law the multi-record test cannot show:
        // (1) a single-A-record set has no sibling — the heal marks the memo
        //     but the cursor stays put (no phantom rotation);
        // (2) two expires in a row (e.g. the 035 rejection arm and a 010
        //     streak heal landing back-to-back before any prime) advance the
        //     cursor exactly once — the rotation rides the live→expired
        //     transition, so a double mark can never skip a candidate.
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['127.0.0.1'];
        };

        [$server, $client] = $this->dialThroughResolver(19743, 19744, 'api.anidb.test.invalid', $resolver);
        $ref = new \ReflectionClass($client);
        $cursorProp = $ref->getProperty('destinationCursor');
        $ipProp = $ref->getProperty('destinationIp');

        try {
            $client->expireDestinationMemo();
            $this->assertSame(0, $cursorProp->getValue($client), 'a single-record set must not rotate');
            $this->assertTrue($client->primeDestination());
            $this->assertSame('127.0.0.1', $ipProp->getValue($client), 'the re-primed dial stays on the single record');

            $this->queueFromServer($server, $client, ['300 PONG-1']);
            $this->assertSame('300 PONG-1', $client->send('PING s=1'));

            // Double mark on the multi-record shape: fresh memo → expire →
            // expire (no prime between) → the healed dial is records[1].
            $twoResolver = static fn (string $host): array => ['127.0.0.1', '127.0.0.2'];
            $client->close();
            $client = new SocketUdpClient('api.anidb.test.invalid', 19743, 19745, null, 2.0, null, $twoResolver);
            $client->open();

            $client->expireDestinationMemo();
            $client->expireDestinationMemo();
            $this->assertSame(1, $cursorProp->getValue($client), 'a double expire must advance the cursor exactly once');
            $this->assertTrue($client->primeDestination());
            $this->assertSame('127.0.0.2', (new \ReflectionClass($client))->getProperty('destinationIp')->getValue($client));
        } finally {
            $client->close();
            @socket_close($server);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_resolver_failure_logs_once_per_ttl_window_instead_of_staying_silent(): void
    {
        // The finding's second arm: when resolution fails outright the old
        // prime early-exited with zero log lines — an IPv6-only host was a
        // permanently silent transport with no diagnosable cause. The law:
        // one named line per TTL window, aged on the destination-clock seam
        // (no sleeps), and the sentinel boot state logs the FIRST failure
        // immediately whatever the clock's magnitude (the phlix-anidb-040
        // boot-window law mirrored onto the failure throttle).
        $now = 0.5; // low-uptime clock: the never-logged 0.0 sentinel must still let the first line through
        $clock = static function () use (&$now): float {
            return $now;
        };
        $resolver = static fn (string $host): array|false => false;

        $logFile = sys_get_temp_dir() . '/anidb-resolve-fail-' . bin2hex(random_bytes(6)) . '.log';
        $client = new SocketUdpClient('api.anidb.test.invalid', 19746, 19747, null, 2.0, null, $resolver, $clock);

        $prev = ini_set('error_log', $logFile);
        try {
            $client->open(); // primes and fails — line 1 (boot sentinel)
            $this->assertStringContainsString('destination resolution failed', (string) file_get_contents($logFile));
            $this->assertStringContainsString('api.anidb.test.invalid', (string) file_get_contents($logFile), 'the line must name the host');

            // Per-lookup refresh arms re-enter the failure arm at the same
            // clock reading: throttled, no second line.
            $now += 60.0;
            $this->assertFalse($client->primeDestination());
            $now += 600.0;
            $this->assertFalse($client->primeDestination());
            $this->assertSame(1, substr_count((string) file_get_contents($logFile), 'destination resolution failed'), 'the failure arm is throttled to one line per TTL window');

            // Past the window the next failure names itself again — a second,
            // independent outage must not hide behind the first line.
            $now += 3601.0;
            $this->assertFalse($client->primeDestination());
            $this->assertSame(2, substr_count((string) file_get_contents($logFile), 'destination resolution failed'));
        } finally {
            ini_set('error_log', is_string($prev) ? $prev : '');
            @unlink($logFile);
            $client->close();
        }
    }
}
