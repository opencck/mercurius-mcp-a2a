<?php

declare(strict_types=1);

namespace Mercurius\McpA2a\Test;

use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\Websocket\Client\WebsocketConnectException;
use Mercurius\McpA2a\Bridge;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A wrong entrance token over a WebSocket says so, instead of looking like a server that does not answer.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class BridgeTest extends TestCase {
    private static function refused(int $status): \Throwable {
        return Bridge::entrance(new WebsocketConnectException('upgrade failed', new Response('1.1', $status, null, [], '', new Request('https://agent.example.com/a2a/ws'))));
    }

    public function testARefusedTokenIsNamed(): void {
        foreach ([401, 403] as $status) {
            $error = self::refused($status);
            self::assertInstanceOf(RuntimeException::class, $error);
            self::assertStringContainsString('MERCURIUS_A2A_TOKEN', $error->getMessage());
        }
    }

    public function testOtherFailuresStayAsTheyAre(): void {
        self::assertInstanceOf(WebsocketConnectException::class, self::refused(502));
        $other = new \LogicException('x');
        self::assertSame($other, Bridge::entrance($other));
    }
}
