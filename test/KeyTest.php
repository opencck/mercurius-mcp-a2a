<?php

declare(strict_types=1);

namespace Mercurius\McpA2a\Test;

use Mercurius\McpA2a\Keygen;
use Mercurius\McpA2a\ServerKeyPin;
use Mercurius\McpA2a\ServerKeyRefused;
use Mercurius\Peer\AgentIdentity;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The key of the client is made once and its fingerprint goes to the owner of Mercurius; the key of Mercurius is
 * pinned at the first connection, and an impostor at the same address does not get the token.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class KeyTest extends TestCase {
    private const A = 'SHA256:' . 'aa' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const B = 'SHA256:' . 'bb' . 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $dir;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/a2a-mcp-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void {
        $files = glob($this->dir . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testKeygenWritesAKeyAndTellsItsFingerprint(): void {
        $file = $this->dir . '/agent.pem';

        $fingerprint = Keygen::create($file);

        $identity = AgentIdentity::fromPem((string) file_get_contents($file));
        self::assertSame($identity->fingerprint(), $fingerprint);
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame('600', substr(sprintf('%o', (int) fileperms($file)), -3));
        }
    }

    public function testKeygenDoesNotOverwrite(): void {
        $file = $this->dir . '/agent.pem';
        file_put_contents($file, 'kept');

        try {
            Keygen::create($file);
            self::fail('a key was overwritten');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('exists', $e->getMessage());
        }
        self::assertSame('kept', file_get_contents($file));
    }

    public function testTheFirstKeyIsPinnedAndKept(): void {
        $pin = new ServerKeyPin($this->dir . '/agent.pem.server', null);

        $pin->check(self::A);
        (new ServerKeyPin($this->dir . '/agent.pem.server', null))->check(self::A);

        self::assertSame(self::A, trim((string) file_get_contents($this->dir . '/agent.pem.server')));
    }

    public function testAnotherKeyIsRefusedWithBoth(): void {
        (new ServerKeyPin($this->dir . '/agent.pem.server', null))->check(self::A);

        try {
            (new ServerKeyPin($this->dir . '/agent.pem.server', null))->check(self::B);
            self::fail('another key of the server was taken');
        } catch (ServerKeyRefused $e) {
            self::assertStringContainsString(self::A, $e->getMessage());
            self::assertStringContainsString(self::B, $e->getMessage());
        }
    }

    public function testAGivenKeyIsTheOnlyOne(): void {
        $pin = new ServerKeyPin($this->dir . '/agent.pem.server', self::A);

        $pin->check(self::A);
        self::assertFileDoesNotExist($this->dir . '/agent.pem.server', 'a key given in the entry is not written');
        $this->expectException(ServerKeyRefused::class);
        $pin->check(self::B);
    }
}
