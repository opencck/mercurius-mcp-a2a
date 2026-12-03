<?php

declare(strict_types=1);

namespace Mercurius\McpA2a;

/**
 * The key of Mercurius is trusted at the first connection and kept next to the key of the client (or given in the
 * entry); every next connection must show the same key before the token goes out: an impostor at the same address
 * does not pass.
 *
 * spec: brief/network.md#мост-mcpa2a
 * ref: mcp/ssh/src/HostKeyRefused.php@21729c1:L1-L16 — the same rule for the key of an SSH host, given in the entry;
 *      here the first key is also pinned by itself, as ssh does with known_hosts
 */
final class ServerKeyPin {
    public function __construct(private readonly string $file, private readonly ?string $given) {}

    /** @throws ServerKeyRefused */
    public function check(string $fingerprint): void {
        $pinned = $this->given ?? $this->stored();
        if ($pinned === null) {
            if (@file_put_contents($this->file, $fingerprint . "\n", LOCK_EX) === false) {
                throw new ServerKeyRefused('The key of Mercurius was not kept in ' . $this->file);
            }
            return;
        }
        if (!hash_equals($pinned, $fingerprint)) {
            throw new ServerKeyRefused(sprintf(
                'The key of Mercurius is %s, but %s was pinned: this may be another server at the same address. If its owner changed the key, %s.',
                $fingerprint,
                $pinned,
                $this->given === null ? 'delete ' . $this->file : 'change --server-key',
            ));
        }
    }

    private function stored(): ?string {
        $text = is_file($this->file) ? @file_get_contents($this->file) : false;
        $text = $text === false ? '' : trim($text);
        return $text === '' ? null : $text;
    }
}
