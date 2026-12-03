<?php

declare(strict_types=1);

namespace Mercurius\McpA2a\Test;

use Amp\Cancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\PHPUnit\AsyncTestCase;
use Amp\Pipeline\Queue;
use Mercurius\McpA2a\Connection;
use Mercurius\McpA2a\ServerKeyPin;
use Mercurius\McpA2a\ServerKeyRefused;
use Mercurius\Peer\A2aChannel;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\Mcp\EventBuffer;
use Mercurius\Peer\Models\ModelCallError;
use RuntimeException;

use function Amp\delay;

/**
 * The connection of the bridge with Mercurius: the card proves the key, the key is pinned before the token goes out,
 * methods go over the transport of the card, events of a live connection wait in the buffer, a refusal of the key
 * says how to get it allowed.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class ConnectionTest extends AsyncTestCase {
    private const URL = 'https://agent.example.com';
    private const TOKEN = 'entrance-token-123';

    private AgentIdentity $server;
    private AgentIdentity $me;
    private string $dir;

    protected function setUp(): void {
        parent::setUp();
        $this->server = AgentIdentity::generate();
        $this->me = AgentIdentity::generate();
        $this->dir = sys_get_temp_dir() . '/a2a-conn-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void {
        $files = glob($this->dir . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /** @param ?\Closure(A2aClient): A2aSocket $socket */
    private function connection(FakeMercurius $http, ?string $pinned = null, ?\Closure $socket = null, string $token = self::TOKEN): Connection {
        if ($pinned !== null) {
            file_put_contents($this->dir . '/key.pem.server', $pinned);
        }
        $client = new A2aClient(new HttpClient($http, []), $this->me, name: 'claude-code');
        $events = new EventBuffer();
        $this->events = $events;
        return new Connection(self::URL, $token, $client, new ServerKeyPin($this->dir . '/key.pem.server', null), $events, $this->me->fingerprint(), $socket === null ? null : static fn() => $socket($client));
    }

    private EventBuffer $events;

    public function testTheKeyIsPinnedAndMethodsGoOverHttp(): void {
        $http = new FakeMercurius($this->server, static fn(string $method, array $params): array => ['projects' => [['id' => 7, 'name' => 'Сайт', 'asked' => $method]]]);

        $result = $this->connection($http)->request('ListProjects', []);

        self::assertSame([['id' => 7, 'name' => 'Сайт', 'asked' => 'ListProjects']], $result['projects'] ?? null);
        self::assertSame($this->server->fingerprint(), trim((string) file_get_contents($this->dir . '/key.pem.server')));
        self::assertSame(['GET /.well-known/agent-card.json', 'POST /a2a'], $http->seen);
    }

    public function testAnotherKeyGetsNoToken(): void {
        $http = new FakeMercurius($this->server, static fn(): array => []);
        $other = AgentIdentity::generate()->fingerprint();

        try {
            $this->connection($http, $other)->request('ListPlaces', []);
            self::fail('a server with another key got a request');
        } catch (ServerKeyRefused $e) {
            self::assertStringContainsString($other, $e->getMessage());
        }
        self::assertSame(['GET /.well-known/agent-card.json'], $http->seen);
        self::assertFalse($http->tokenSeen, 'the token did not go out');
    }

    public function testAnUnknownKeyIsToldHowToGetIn(): void {
        $fingerprint = $this->me->fingerprint();
        $http = new FakeMercurius($this->server, static fn(): array => [], 'unknown agent ' . $fingerprint . ': its owner lets it in with /peer allow');

        try {
            $this->connection($http)->request('ListPlaces', []);
            self::fail('a refusal was not thrown');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('/peer allow claude-code ' . $fingerprint, $e->getMessage());
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }
    }

    public function testATokenEchoedInARefusalIsHidden(): void {
        $http = new FakeMercurius($this->server, static fn(): array => [], 'bad entrance ' . self::TOKEN . ' at an Exception');

        try {
            $this->connection($http)->request('ListPlaces', []);
            self::fail('a refusal was not thrown');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
            self::assertStringContainsString('bad entrance *** at an Exception', $e->getMessage());
        }
    }

    public function testAShortTokenDoesNotMangleTheReason(): void {
        $http = new FakeMercurius($this->server, static fn(): array => [], 'x marks an Exception');

        try {
            $this->connection($http, token: 'x')->request('ListPlaces', []);
            self::fail('a refusal was not thrown');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('x marks an Exception', $e->getMessage());
        }
    }

    /** the proof of the card does not sign its WebSocket address: the token goes only to the host of --url over TLS */
    public function testTheTokenDoesNotGoToAnotherSocketAddress(): void {
        foreach (['wss://evil.example/a2a/ws', 'ws://agent.example.com/a2a/ws'] as $url) {
            $http = new FakeMercurius($this->server, static fn(): array => [], ws: $url);
            $opened = false;
            try {
                $this->connection($http, null, static function () use (&$opened): A2aSocket {
                    $opened = true;
                    throw new RuntimeException('opened');
                })->request('ListPlaces', []);
                self::fail('a request went to ' . $url);
            } catch (RuntimeException $e) {
                self::assertStringContainsString($url, $e->getMessage());
            }
            self::assertFalse($opened, $url);
            self::assertSame(['GET /.well-known/agent-card.json'], $http->seen);
            unlink($this->dir . '/key.pem.server');
        }
    }

    /** spec: brief/network.md#модели-через-mcp — a model is called by the methods of models of A2A */
    public function testAModelIsCalledOverHttp(): void {
        $asked = [];
        $http = new FakeMercurius($this->server, static function (string $method, array $params) use (&$asked): array {
            $asked[] = [$method, $params];
            return ['text' => 'Привет', 'usage' => ['input' => 3, 'output' => 2]];
        });

        $result = $this->connection($http)->modelCall('mcp-1', 'gpt', 'chat', ['messages' => [['role' => 'user', 'content' => 'Привет']]]);

        self::assertSame('Привет', $result['text'] ?? null);
        [$method, $params] = $asked[0] ?? ['', []];
        self::assertSame('CallModel', $method);
        self::assertSame(['mcp-1', 'gpt', 'chat', false], [$params['call'] ?? null, $params['model'] ?? null, $params['kind'] ?? null, $params['stream'] ?? null]);
        self::assertSame([$this->me->fingerprint()], $params['path'] ?? null, 'the client is the start of the path');
    }

    public function testARefusalOfAModelKeepsItsKind(): void {
        $http = new FakeMercurius($this->server, static fn(): array => [], 'The limit is over', errorData: ['kind' => 'rate_limited', 'reason' => 'limit', 'resetsAt' => 1_800_000_000]);

        try {
            $this->connection($http)->modelCall('mcp-2', 'gpt', 'chat', ['messages' => []]);
            self::fail('a refusal was not thrown');
        } catch (ModelCallError $e) {
            self::assertSame(['rate_limited', 'limit', 1_800_000_000], [$e->kind, $e->reason, $e->resetsAt]);
        }
    }

    public function testFilesOfACallGoOverTheLiveConnection(): void {
        $http = new FakeMercurius($this->server, static fn(): array => [], ws: 'wss://agent.example.com/a2a/ws');
        [$ours, $theirs] = QueueChannel::pair();
        $given = '';
        $server = A2aSocket::accepted($theirs, static function (array $request) use (&$given): array {
            $result = match ($request['method'] ?? null) {
                'PutFilePart' => (static function () use ($request, &$given): array {
                    $given .= (string) base64_decode(self::text($request, 'params', 'raw'), true);
                    return ['file' => 'f9'];
                })(),
                'GetFilePart' => ['raw' => base64_encode('кадр'), 'last' => true],
                default => [],
            };
            return ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => $result];
        });
        $socket = A2aSocket::accepted($ours, static fn(array $request): array => ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => []]);
        $connection = $this->connection($http, null, static fn(): A2aSocket => $socket);

        self::assertSame('f9', $connection->putFile('clip.mp4', 'video/mp4', 'байты'));
        self::assertSame('байты', $given);
        self::assertSame('кадр', $connection->getFile('r1', 1000));
        $server->close();
    }

    /** A string deep in a message, or an empty one. */
    private static function text(mixed $value, string ...$keys): string {
        if ($keys === []) {
            return is_string($value) ? $value : '';
        }
        $key = array_shift($keys);
        return is_array($value) && array_key_exists($key, $value) ? self::text($value[$key], ...$keys) : '';
    }

    public function testTheCardIsTheProvenOne(): void {
        $http = new FakeMercurius($this->server, static fn(): array => []);

        self::assertSame('Mercurius', $this->connection($http)->card()['name'] ?? null);
    }

    public function testEventsOfALiveConnectionWaitInTheBuffer(): void {
        $http = new FakeMercurius($this->server, static fn(): array => [], ws: 'wss://agent.example.com/a2a/ws');
        [$ours, $theirs] = QueueChannel::pair();
        $server = A2aSocket::accepted($theirs, static fn(array $request): array => ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => ['streams' => [], 'method' => $request['method'] ?? null]]);
        $socket = A2aSocket::accepted($ours, static fn(array $request): array => ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => []]);
        $connection = $this->connection($http, null, static fn(): A2aSocket => $socket);

        $answer = $connection->request('ListStreams', []);
        $server->notify('PlaceEvent', ['text' => 'Привет из темы']);
        $server->notify('ModelDelta', ['call' => 'x']);
        delay(0.05);

        self::assertSame('ListStreams', $answer['method'] ?? null, 'a method went over the live connection');
        self::assertSame(['PlaceEvent'], array_column($this->events->after(0, 10)['events'], 'kind'), 'only events of projects, places and tasks are kept');
        self::assertSame(['GET /.well-known/agent-card.json'], $http->seen, 'nothing went over HTTP but the card');
    }

    /** A connection the proxy dropped while idle looks open until the first frame: it is checked and opened again before the call. */
    public function testAnIdleConnectionThatDroppedIsOpenedAgainBeforeTheCall(): void {
        $http = new FakeMercurius($this->server, static fn(): array => [], ws: 'wss://agent.example.com/a2a/ws');
        $dropped = A2aSocket::accepted(new DroppedChannel(), static fn(array $request): array => []);
        $dropped->lastUsed = microtime(true) - 600.0;
        [$ours, $theirs] = QueueChannel::pair();
        /** @var list<string> $asked */
        $asked = [];
        $server = A2aSocket::accepted($theirs, static function (array $request) use (&$asked): array {
            $asked[] = self::text($request, 'method');
            return ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => ['streams' => []]];
        });
        $fresh = A2aSocket::accepted($ours, static fn(array $request): array => ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => []]);
        $connection = $this->connection($http, null, static fn(): A2aSocket => $dropped->alive() ? $dropped : $fresh);

        self::assertSame(['streams' => []], $connection->request('ListStreams', []));
        self::assertSame(['ListStreams'], $asked, 'the call went once, over the new connection');
        $server->close();
    }
}

/** A connection that looks open but is gone: the first frame sent finds it closed. */
final class DroppedChannel implements A2aChannel {
    private bool $closed = false;
    /** @var \Amp\DeferredFuture<null> */
    private \Amp\DeferredFuture $end;

    public function __construct() {
        $this->end = new \Amp\DeferredFuture();
    }

    public function send(string $text): void {
        $this->close();
    }

    public function receive(?Cancellation $cancellation = null): ?string {
        $this->end->getFuture()->await($cancellation);
        return null;
    }

    public function close(): void {
        if (!$this->closed) {
            $this->closed = true;
            $this->end->complete();
        }
    }

    public function isClosed(): bool {
        return $this->closed;
    }
}

/** A Mercurius over HTTP: a card that proves its key, methods answered and signed by that key. */
final class FakeMercurius implements DelegateHttpClient {
    /** @var list<string> */
    public array $seen = [];
    public bool $tokenSeen = false;

    /** @param \Closure(string, array<array-key, mixed>): array<string, mixed> $result */
    /** @param array<string, mixed> $errorData */
    public function __construct(private readonly AgentIdentity $key, private readonly \Closure $result, private readonly string $refuse = '', private readonly string $ws = '', private readonly array $errorData = []) {}

    public function request(Request $request, Cancellation $cancellation): Response {
        $uri = $request->getUri();
        $this->seen[] = $request->getMethod() . ' ' . $uri->getPath();
        $this->tokenSeen = $this->tokenSeen || $request->hasHeader('authorization');
        if ($uri->getPath() === '/.well-known/agent-card.json') {
            parse_str($uri->getQuery(), $query);
            $nonce = isset($query['nonce']) && is_string($query['nonce']) ? $query['nonce'] : '';
            $card = ['name' => 'Mercurius', 'mercurius' => ['publicKey' => $this->key->publicKey, 'proof' => $this->key->sign(AgentIdentity::cardProofData($nonce, 'https://agent.example.com'))] + ($this->ws !== '' ? ['transport' => 'ws', 'ws' => $this->ws] : [])];
            return new Response('1.1', 200, null, ['content-type' => 'application/json'], (string) json_encode($card), $request);
        }
        /** @var mixed $sent */
        $sent = json_decode($request->getBody()->getContent()->read() ?? '{}', true);
        $sent = is_array($sent) ? $sent : [];
        $method = isset($sent['method']) && is_string($sent['method']) ? $sent['method'] : '';
        $params = isset($sent['params']) && is_array($sent['params']) ? $sent['params'] : [];
        $answer = $this->refuse !== ''
            ? ['jsonrpc' => '2.0', 'id' => $sent['id'] ?? null, 'error' => ['code' => -32050, 'message' => $this->refuse] + ($this->errorData === [] ? [] : ['data' => $this->errorData])]
            : ['jsonrpc' => '2.0', 'id' => $sent['id'] ?? null, 'result' => ($this->result)($method, $params)];
        $body = (string) json_encode($answer);
        $nonce = $request->getHeader('x-a2a-nonce') ?? '';
        return new Response('1.1', 200, null, ['content-type' => 'application/json', 'x-a2a-signature' => $this->key->sign(AgentIdentity::responseData($nonce, $body))], $body, $request);
    }
}

/** Two ends of a connection in memory. */
final class QueueChannel implements A2aChannel {
    /** @var Queue<string> */
    private Queue $inbox;
    /** @var \Amp\Pipeline\ConcurrentIterator<string> */
    private \Amp\Pipeline\ConcurrentIterator $frames;
    private ?self $other = null;
    private bool $closed = false;

    private function __construct() {
        $this->inbox = new Queue(100);
        $this->frames = $this->inbox->iterate();
    }

    /** @return array{self, self} */
    public static function pair(): array {
        $one = new self();
        $two = new self();
        $one->other = $two;
        $two->other = $one;
        return [$one, $two];
    }

    public function send(string $text): void {
        if ($this->closed || $this->other === null || $this->other->closed) {
            throw new RuntimeException('closed');
        }
        $this->other->inbox->pushAsync($text)->ignore();
    }

    public function receive(?Cancellation $cancellation = null): ?string {
        return !$this->closed && $this->frames->continue($cancellation) ? $this->frames->getValue() : null;
    }

    public function close(): void {
        if (!$this->closed) {
            $this->closed = true;
            $this->inbox->complete();
        }
    }

    public function isClosed(): bool {
        return $this->closed;
    }
}
