<?php

declare(strict_types=1);

namespace Mercurius\McpA2a\Test;

use Mercurius\McpA2a\Options;
use Mercurius\McpA2a\Server;
use Mercurius\Peer\Mcp\EventBuffer;
use Mercurius\Peer\Mcp\Link;
use Mercurius\Peer\Mcp\NetworkTools;
use PHPUnit\Framework\TestCase;

/**
 * MCP over stdio: one JSON-RPC message a line; the tools are those of the network; a broken line or a call before the
 * setup is answered with a value and the server goes on.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class ServerTest extends TestCase {
    private int $built = 0;

    private function server(bool $configured = true): Server {
        $env = $configured ? ['MERCURIUS_A2A_TOKEN' => 't', 'MERCURIUS_KEY_FILE' => '/k.pem'] : [];
        return new Server(Options::from(['a2a-mcp', '--url=https://a.example.com'], $env), function (): NetworkTools {
            $this->built++;
            return new NetworkTools(new CardLink(), new EventBuffer(), static fn(string $p): array => ['name' => $p, 'bytes' => ''], static fn(string $n, string $b): string => $n, static function (float $s): void {});
        });
    }

    /**
     * @param array<string, mixed> $message
     * @return array<array-key, mixed>
     */
    private static function answer(Server $server, array $message): array {
        $reply = $server->handle((string) json_encode(['jsonrpc' => '2.0'] + $message));
        self::assertIsArray($reply);
        return $reply;
    }

    /** @param array<array-key, mixed>|null $reply */
    private static function code(?array $reply): mixed {
        $error = $reply['error'] ?? null;
        self::assertIsArray($error);
        return $error['code'] ?? null;
    }

    public function testInitializeNamesTheServer(): void {
        $result = self::answer($this->server(), ['id' => 1, 'method' => 'initialize', 'params' => []])['result'] ?? null;

        self::assertIsArray($result);
        self::assertSame(Server::PROTOCOL, $result['protocolVersion'] ?? null);
        self::assertSame('mercurius-mcp-a2a', is_array($result['serverInfo'] ?? null) ? ($result['serverInfo']['name'] ?? null) : null);
        // spec: brief/network.md#модели-через-mcp — a Mercurius that connects this server gets a provider of its models
        self::assertStringContainsString('"experimental":{"mercurius.models":{"version":1,"catalog":"models_list"}}', (string) json_encode($result));
    }

    public function testToolsAreThoseOfTheNetwork(): void {
        $result = self::answer($this->server(false), ['id' => 2, 'method' => 'tools/list'])['result'] ?? null;

        self::assertIsArray($result);
        self::assertEquals(NetworkTools::list(), $result['tools'] ?? null);
        self::assertSame(0, $this->built, 'listing does not connect');
    }

    public function testACallBeforeSetupSaysWhatIsMissing(): void {
        $result = self::answer($this->server(false), ['id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'places', 'arguments' => []]])['result'] ?? null;

        self::assertIsArray($result);
        self::assertTrue($result['isError'] ?? null);
        self::assertStringContainsString('MERCURIUS_A2A_TOKEN', (string) json_encode($result));
    }

    public function testACallGoesToTheToolsBuiltOnce(): void {
        $server = $this->server();

        $first = self::answer($server, ['id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'agent_card', 'arguments' => []]])['result'] ?? null;
        self::answer($server, ['id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'agent_card', 'arguments' => 'not an object']]);

        self::assertIsArray($first);
        self::assertFalse($first['isError'] ?? null);
        self::assertStringContainsString('Mercurius', (string) json_encode($first, JSON_UNESCAPED_UNICODE));
        self::assertSame(1, $this->built);
    }

    public function testAKeyFileThatIsNotAKeyIsAnErrorOfTheCall(): void {
        $server = new Server(Options::from(['a2a-mcp', '--url=https://a.example.com'], ['MERCURIUS_A2A_TOKEN' => 't', 'MERCURIUS_KEY_FILE' => '/k.pem']), static function (): NetworkTools {
            // what AgentIdentity::fromPem throws for a file that is not a private key P-256
            throw new \DomainException('not a key P-256 in /k.pem');
        });

        $result = self::answer($server, ['id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'places', 'arguments' => []]])['result'] ?? null;

        self::assertIsArray($result);
        self::assertTrue($result['isError'] ?? null);
        self::assertStringContainsString('/k.pem', (string) json_encode($result, JSON_UNESCAPED_SLASHES));
    }

    public function testBrokenLinesAndUnknownMethods(): void {
        $server = $this->server();

        self::assertSame(-32700, self::code($server->handle('{not json')));
        self::assertNull($server->handle((string) json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])), 'a notification has no answer');
        self::assertSame(-32601, self::code(self::answer($server, ['id' => 6, 'method' => 'resources/list'])));
        self::assertSame([], (array) (self::answer($server, ['id' => 7, 'method' => 'ping'])['result'] ?? null));
    }
}

/** Mercurius that only shows its card. */
final class CardLink implements Link {
    public function card(): array {
        return ['name' => 'Mercurius'];
    }

    public function request(string $method, array $params): array {
        return [];
    }

    public function send(string $text, array $files, ?string $contextId): array {
        return [];
    }

    public function download(string $id, string $name): array {
        return ['name' => $name, 'bytes' => ''];
    }

    public function modelCall(string $call, string $model, string $kind, array $request): array {
        return [];
    }

    public function modelState(string $call): array {
        return [];
    }

    public function putFile(string $name, string $mime, string $bytes): string {
        return '';
    }

    public function getFile(string $id, int $max): string {
        return '';
    }
}
