<?php

declare(strict_types=1);

namespace Mercurius\McpA2a;

use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aMoved;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\Mcp\EventBuffer;
use Mercurius\Peer\Mcp\Link;
use Mercurius\Peer\Models\ModelCallError;
use RuntimeException;
use SensitiveParameter;

use function Amp\File\deleteFile;
use function Amp\File\read;
use function Amp\File\write;

/**
 * The bridge's way to Mercurius. The card proves its key, and the key is checked against the pinned one before the
 * token leaves this process: an impostor at the same address learns nothing. Methods go over the transport the card
 * names; over a live connection the events of projects, places and tasks wait in the buffer for the client of MCP.
 * A refusal of an unknown key says how its owner lets it in; the token never appears in an error.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class Connection implements Link {
    /** the notifications a client of MCP reads with the tool events */
    private const KEPT = ['ProjectEvent', 'PlaceEvent', 'TaskStatusUpdate', 'ModelsChanged'];
    /** Seconds a connection may stay unused before a call checks that it still answers. */
    private const IDLE = 30.0;

    private ?Endpoint $peer = null;
    private ?A2aSocket $socket = null;

    /** @param (\Closure(Endpoint): A2aSocket)|null $socketOf a live connection to Mercurius; by default the client opens it */
    public function __construct(
        private readonly string $url,
        #[SensitiveParameter] private readonly string $token,
        private readonly A2aClient $client,
        private readonly ServerKeyPin $pin,
        private readonly EventBuffer $events,
        private readonly string $fingerprint,
        private readonly ?\Closure $socketOf = null,
    ) {}

    public function card(): array {
        return $this->guarded(fn(): array => $this->peer()->peerCard());
    }

    public function request(string $method, array $params): array {
        return $this->guarded(function () use ($method, $params): array {
            $socket = $this->socket();
            return $socket === null ? $this->client->rpc($this->peer(), $this->token, $method, $params) : A2aClient::over($socket, $method, $params);
        });
    }

    public function send(string $text, array $files, ?string $contextId): array {
        return $this->guarded(function () use ($text, $files, $contextId): array {
            $this->socket();
            return $this->client->send($this->peer(), $this->token, 'mcp-' . bin2hex(random_bytes(8)), $text, 0, [], null, $files, $contextId);
        });
    }

    public function download(string $id, string $name): array {
        return $this->guarded(fn(): array => $this->client->download($this->peer(), $this->token, $id, $name));
    }

    // spec: brief/network.md#модели-через-mcp — models of Mercurius go through the methods of models of A2A
    public function modelCall(string $call, string $model, string $kind, array $request): array {
        return $this->guarded(fn(): array => $this->client->callModel($this->target(), $this->token, $call, $model, $kind, $request, [], false)->result());
    }

    public function modelState(string $call): array {
        return $this->guarded(fn(): array => $this->client->modelCall($this->target(), $this->token, $call));
    }

    public function putFile(string $name, string $mime, string $bytes): string {
        return $this->guarded(function () use ($name, $mime, $bytes): string {
            $path = $this->temporary();
            try {
                write($path, $bytes);
                return $this->client->putFile($this->target(), $this->token, $path, $name, $mime, null);
            } finally {
                $this->forget($path);
            }
        });
    }

    public function getFile(string $id, int $max): string {
        return $this->guarded(function () use ($id, $max): string {
            $path = $this->temporary();
            try {
                $this->client->getFile($this->target(), $this->token, $id, $path, $max);
                return read($path);
            } finally {
                $this->forget($path);
            }
        });
    }

    /** The live connection when there is one: files go there in parts; otherwise Mercurius by its address. */
    private function target(): Endpoint|A2aSocket {
        return $this->socket() ?? $this->peer();
    }

    private function temporary(): string {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mcp-a2a-' . bin2hex(random_bytes(8));
    }

    private function forget(string $path): void {
        try {
            deleteFile($path);
        } catch (\Throwable) {
            // the file was never written
        }
    }

    /** Mercurius with a proven card and the pinned key; the card is read again after it moved. */
    private function peer(): Endpoint {
        if ($this->peer !== null) {
            return $this->peer;
        }
        $card = $this->client->provenCard($this->url);
        $key = A2aClient::cardKey($card) ?? throw new RuntimeException('the card names no key');
        $this->pin->check(AgentIdentity::fingerprintOf($key) ?? throw new RuntimeException('the card names no key of P-256'));
        return $this->peer = new Endpoint($this->url, $key, $card);
    }

    /** The live connection when the card names a WebSocket; its notifications go to the buffer. */
    private function socket(): ?A2aSocket {
        $peer = $this->peer();
        if (A2aClient::transport($peer) !== 'ws') {
            return null;
        }
        $this->checkSocketUrl(A2aClient::socketUrl($peer));
        $socket = $this->connect($peer);
        if (microtime(true) - $socket->lastUsed > self::IDLE && !$socket->probe()) {
            // spec: brief/network.md#мост-mcpa2a — a proxy drops an idle WebSocket and the bridge learns it only from
            // the next frame; a Ping finds it first, so the call itself goes once, over a new connection.
            // Not found in the references: their MCP clients reconnect after a failed call
            $socket->close();
            $socket = $this->connect($peer);
        }
        if ($socket !== $this->socket) {
            $this->socket = $socket;
            $events = $this->events;
            $socket->onNotice(static function (string $method, array $params) use ($events): void {
                if (in_array($method, self::KEPT, true)) {
                    $events->push($method, $params);
                }
            });
        }
        return $socket;
    }

    private function connect(Endpoint $peer): A2aSocket {
        return $this->socketOf === null ? $this->client->connect($peer, $this->token) : ($this->socketOf)($peer);
    }

    /**
     * The proof of the card signs the address of Mercurius but not the address of its WebSocket: the token goes there
     * only on the same host as --url, and over TLS unless that host is this computer.
     */
    private function checkSocketUrl(string $socket): void {
        $host = parse_url($this->url, PHP_URL_HOST);
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        $scheme = parse_url($socket, PHP_URL_SCHEME);
        if (!is_string($host) || parse_url($socket, PHP_URL_HOST) !== $host || !($scheme === 'wss' || ($scheme === 'ws' && $local))) {
            throw new RuntimeException('The card names a WebSocket at ' . $socket . ', not wss:// on the host of ' . $this->url . ': the token is not sent there');
        }
    }

    /**
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private function guarded(\Closure $call): mixed {
        try {
            try {
                return $call();
            } catch (A2aMoved) {
                // spec: brief/network.md#мост-mcpa2a — Mercurius changed its entrance: read the card again, once
                $this->peer = null;
                $this->socket = null;
                return $call();
            }
        } catch (ServerKeyRefused | ModelCallError $e) {
            // a refusal of a model keeps its kind: the provider of the client decides by it
            throw $e;
        } catch (RuntimeException $e) {
            throw new RuntimeException($this->told($e->getMessage()), 0, $e);
        }
    }

    /** The reason of a refusal without the token; an unknown key learns the command that lets it in. */
    private function told(string $reason): string {
        // a token of a few letters is not a secret worth mangling every word that holds them
        $reason = strlen($this->token) < 8 ? $reason : str_replace($this->token, '***', $reason);
        if (!str_contains($reason, $this->fingerprint) || str_contains($reason, '/peer allow ' . $this->name())) {
            return $reason;
        }
        return $reason . ' — ask the owner of Mercurius to allow this key: /peer allow ' . $this->name() . ' ' . $this->fingerprint;
    }

    private function name(): string {
        return $this->client->about()['name'] ?? 'agent';
    }
}
