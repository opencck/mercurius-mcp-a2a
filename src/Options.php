<?php

declare(strict_types=1);

namespace Mercurius\McpA2a;

use InvalidArgumentException;

/**
 * Where Mercurius is and who this client is: the address, the name to show and the pinned key of the server — from
 * the arguments; the token of the instance and the key file — from the environment (the key file may also be an
 * argument), so the list of processes does not show the token. Without them the server still starts and lists its
 * tools (an install tries it so), and every call says what is missing.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class Options {
    public function __construct(
        public readonly ?string $url,
        public readonly string $name,
        public readonly ?string $serverKey,
        #[\SensitiveParameter] public readonly ?string $token,
        public readonly ?string $keyFile,
    ) {}

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     * @throws InvalidArgumentException
     */
    public static function from(array $argv, array $env): self {
        $values = [];
        foreach (array_slice($argv, 1) as $arg) {
            if (preg_match('~^--([a-z-]+)=(.*)$~s', $arg, $m) === 1) {
                $values[$m[1]] = trim($m[2]);
            }
        }
        $value = static fn(string $key): ?string => ($values[$key] ?? '') === '' ? null : $values[$key];
        $secret = static fn(string $key): ?string => trim($env[$key] ?? '') === '' ? null : trim($env[$key]);
        $url = $value('url');
        if ($url !== null) {
            $url = rtrim($url, '/');
            $host = parse_url($url, PHP_URL_HOST);
            $scheme = parse_url($url, PHP_URL_SCHEME);
            $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
            if (!is_string($host) || !($scheme === 'https' || ($scheme === 'http' && $local))) {
                throw new InvalidArgumentException('--url is https://… (http:// only for this computer)');
            }
        }
        $serverKey = $value('server-key');
        if ($serverKey !== null && preg_match('~^SHA256:[0-9a-f]{64}$~D', $serverKey) !== 1) {
            throw new InvalidArgumentException('--server-key is a fingerprint SHA256:<64 hex digits>');
        }
        return new self($url, $value('name') ?? '', $serverKey, $secret('MERCURIUS_A2A_TOKEN'), $value('key') ?? $secret('MERCURIUS_KEY_FILE'));
    }

    /** What the setup lacks; null — nothing. */
    public function missing(): ?string {
        $missing = array_keys(array_filter([
            '--url=https://<the address of Mercurius>' => $this->url === null,
            'MERCURIUS_A2A_TOKEN (the entrance token of the instance, in env)' => $this->token === null,
            'MERCURIUS_KEY_FILE (the key file, made by: a2a-mcp keygen <file>)' => $this->keyFile === null,
        ]));
        return $missing === [] ? null : 'This entry is not set up: ' . implode('; ', $missing);
    }

    /** @return array<string, mixed> the token is not shown */
    public function __debugInfo(): array {
        return ['url' => $this->url, 'name' => $this->name, 'serverKey' => $this->serverKey, 'token' => $this->token === null ? null : '***', 'keyFile' => $this->keyFile];
    }
}
