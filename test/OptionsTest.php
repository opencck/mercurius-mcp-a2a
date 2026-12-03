<?php

declare(strict_types=1);

namespace Mercurius\McpA2a\Test;

use InvalidArgumentException;
use Mercurius\McpA2a\Options;
use Mercurius\Peer\AgentIdentity;
use PHPUnit\Framework\TestCase;

/**
 * The address and the name come as arguments; the token and the key file — from the environment, so the list of
 * processes does not show them. Without them the server still starts and lists its tools; each call says what is
 * missing.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class OptionsTest extends TestCase {
    private const PRINT = 'SHA256:8985dfae88fc8b62ff89c77f33f9f4f7aed23d7e9f473aa9d2dfe05d5a30e6e2';

    public function testAllFromArgumentsAndEnvironment(): void {
        $options = Options::from(['a2a-mcp', '--url=https://agent.example.com/', '--name=claude-code', '--server-key=' . self::PRINT], ['MERCURIUS_A2A_TOKEN' => 'secret', 'MERCURIUS_KEY_FILE' => '/keys/agent.pem']);

        self::assertSame(['https://agent.example.com', 'claude-code', self::PRINT, 'secret', '/keys/agent.pem'], [$options->url, $options->name, $options->serverKey, $options->token, $options->keyFile]);
        self::assertNull($options->missing());
    }

    public function testKeyFileMayComeAsAnArgument(): void {
        self::assertSame('/keys/a.pem', Options::from(['a2a-mcp', '--url=https://a.example.com', '--key=/keys/a.pem'], ['MERCURIUS_A2A_TOKEN' => 't'])->keyFile);
    }

    public function testTheKeyMayComeFromTheEnvironmentWithThePinnedKeyOfTheServer(): void {
        $key = AgentIdentity::generate();
        $pem = $key->privatePem();
        $oneLine = (string) preg_replace('~-----[^-]+-----|\s~', '', $pem);

        foreach ([$pem, $oneLine] as $given) {
            $options = Options::from(['a2a-mcp', '--url=https://a.example.com', '--server-key=' . self::PRINT], ['MERCURIUS_A2A_TOKEN' => 't', 'MERCURIUS_KEY' => $given]);
            self::assertNull($options->missing());
            self::assertSame($key->fingerprint(), AgentIdentity::fromPem($options->pem())->fingerprint());
        }
        $unpinned = Options::from(['a2a-mcp', '--url=https://a.example.com'], ['MERCURIUS_A2A_TOKEN' => 't', 'MERCURIUS_KEY' => $pem]);
        self::assertStringContainsString('--server-key', (string) $unpinned->missing(), 'no file to pin the key of Mercurius in');
        self::assertStringNotContainsString('BEGIN', print_r($unpinned, true), 'the key is not printed');
    }

    public function testMissingPartsAreNamedWithoutTheToken(): void {
        $options = Options::from(['a2a-mcp'], []);

        $missing = (string) $options->missing();
        foreach (['--url', 'MERCURIUS_A2A_TOKEN', 'MERCURIUS_KEY_FILE'] as $named) {
            self::assertStringContainsString($named, $missing);
        }
    }

    public function testOnlyHttpsExceptThisComputer(): void {
        foreach (['http://127.0.0.1:8080', 'http://localhost', 'http://[::1]:9000'] as $local) {
            self::assertSame($local, Options::from(['a2a-mcp', '--url=' . $local], [])->url);
        }
        $this->expectException(InvalidArgumentException::class);
        Options::from(['a2a-mcp', '--url=http://agent.example.com'], []);
    }

    public function testServerKeyIsAFingerprint(): void {
        $this->expectException(InvalidArgumentException::class);
        Options::from(['a2a-mcp', '--url=https://a.example.com', '--server-key=abc'], []);
    }

    public function testTheTokenIsNotPrinted(): void {
        $options = Options::from(['a2a-mcp', '--url=https://a.example.com'], ['MERCURIUS_A2A_TOKEN' => 'very-secret', 'MERCURIUS_KEY_FILE' => '/k.pem']);

        self::assertStringNotContainsString('very-secret', print_r($options, true));
    }
}
