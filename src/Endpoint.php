<?php

declare(strict_types=1);

namespace Mercurius\McpA2a;

use Mercurius\Peer\PeerEndpoint;

/**
 * Mercurius as the bridge sees it: its address, the key its card proved and the card itself.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class Endpoint implements PeerEndpoint {
    /** @param array<array-key, mixed> $card */
    public function __construct(private readonly string $url, private readonly string $publicKey, private readonly array $card) {}

    public function peerName(): string {
        return 'mercurius';
    }

    public function peerUrl(): string {
        return $this->url;
    }

    public function peerPublicKey(): string {
        return $this->publicKey;
    }

    public function peerCard(): array {
        return $this->card;
    }

    public function peerIdentity(): string {
        return '';
    }
}
