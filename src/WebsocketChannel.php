<?php

declare(strict_types=1);

namespace Mercurius\McpA2a;

use Amp\Cancellation;
use Amp\Websocket\WebsocketClient;
use Mercurius\Peer\A2aChannel;
use Throwable;

/**
 * A WebSocket connection to Mercurius as a channel of text frames. The two frames of the handshake are small; after
 * it a frame may carry files as bytes. A frame bigger than that closes the connection.
 *
 * spec: brief/network.md#мост-mcpa2a
 * ref: src/Infrastructure/Peer/WebsocketA2aChannel.php of the main repository — the same channel; the bridge does not
 *      depend on the application, so it keeps its own copy
 */
final class WebsocketChannel implements A2aChannel {
    public const FRAME_MAX = 262_144;
    public const FILES_MAX = 28_000_000;
    private const HANDSHAKE_FRAMES = 2;
    private int $received = 0;

    public function __construct(private readonly WebsocketClient $socket) {}

    public function send(string $text): void {
        $this->socket->sendText($text);
    }

    public function receive(?Cancellation $cancellation = null): ?string {
        try {
            $message = $this->socket->receive($cancellation);
            $limit = $this->received++ < self::HANDSHAKE_FRAMES ? self::FRAME_MAX : self::FILES_MAX;
            return $message?->buffer($cancellation, $limit);
        } catch (\Amp\CancelledException $e) {
            throw $e;
        } catch (Throwable) {
            $this->close();
            return null;
        }
    }

    public function close(): void {
        if (!$this->socket->isClosed()) {
            $this->socket->close();
        }
    }

    public function isClosed(): bool {
        return $this->socket->isClosed();
    }
}
