<?php

declare(strict_types=1);

namespace Mercurius\McpA2a;

use Amp\Http\Client\HttpClientBuilder;
use Amp\TimeoutCancellation;
use Amp\Websocket\Client\Rfc6455ConnectionFactory;
use Amp\Websocket\Client\Rfc6455Connector;
use Amp\Websocket\Client\WebsocketConnectException;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\Parser\Rfc6455ParserFactory;
use Amp\Websocket\PeriodicHeartbeatQueue;
use Mercurius\Peer\A2aChannel;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\Mcp\EventBuffer;
use Mercurius\Peer\Mcp\NetworkTools;
use RuntimeException;

use function Amp\delay;

/**
 * The tools of the network over a connection to the Mercurius the options name: the key of this client from its file,
 * the key of Mercurius pinned next to it (<key file>.server), files of answers in a folder of the temporary directory.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class Bridge {
    /** A WebSocket upgrade answered 401 or 403 is a refused entrance token, not a server that does not answer. */
    public static function entrance(\Throwable $e): \Throwable {
        $status = $e instanceof WebsocketConnectException ? $e->getResponse()->getStatus() : 0;
        return in_array($status, [401, 403], true)
            ? new RuntimeException('Mercurius did not take the entrance token (MERCURIUS_A2A_TOKEN), HTTP ' . $status)
            : $e;
    }

    /**
     * @throws RuntimeException the options are not complete
     * @throws \DomainException the key file is not a key P-256
     */
    public static function tools(Options $options): NetworkTools {
        $missing = $options->missing();
        if ($missing !== null || $options->url === null || $options->token === null || $options->keyFile === null) {
            throw new RuntimeException($missing ?? 'not set up');
        }
        $pem = is_readable($options->keyFile) ? file_get_contents($options->keyFile) : false;
        if ($pem === false) {
            throw new RuntimeException('no readable key file ' . $options->keyFile . ' (make one: a2a-mcp keygen <file>)');
        }
        $identity = AgentIdentity::fromPem($pem);
        $connector = new Rfc6455Connector(new Rfc6455ConnectionFactory(
            heartbeatQueue: new PeriodicHeartbeatQueue(heartbeatPeriod: 10, queuedPingLimit: 3),
            parserFactory: new Rfc6455ParserFactory(messageSizeLimit: WebsocketChannel::FILES_MAX),
        ));
        $connect = static function (string $url, #[\SensitiveParameter] string $token) use ($connector): A2aChannel {
            if (preg_match('~^wss?://~', $url) !== 1) {
                throw new RuntimeException('not a websocket address');
            }
            $handshake = (new WebsocketHandshake($url, ['authorization' => 'Bearer ' . $token]))->withTcpConnectTimeout(10)->withTlsHandshakeTimeout(10);
            try {
                return new WebsocketChannel($connector->connect($handshake, new TimeoutCancellation(20)));
            } catch (\Throwable $e) {
                throw self::entrance($e);
            }
        };
        $client = new A2aClient(HttpClientBuilder::buildDefault(), $identity, connect: $connect, name: $options->name === '' ? 'mcp' : $options->name);
        $events = new EventBuffer();
        $connection = new Connection($options->url, $options->token, $client, new ServerKeyPin($options->keyFile . '.server', $options->serverKey), $events, $identity->fingerprint());
        $files = new Files(sys_get_temp_dir() . '/mercurius-files');
        return new NetworkTools($connection, $events, $files->read(...), $files->save(...), static fn(float $seconds) => delay($seconds));
    }
}
