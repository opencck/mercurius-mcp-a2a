<?php

declare(strict_types=1);

namespace Mercurius\McpA2a;

use Mercurius\Peer\AgentIdentity;
use RuntimeException;

/**
 * The key of the client: a pair P-256 written once to a file readable only by its owner; its fingerprint is what the
 * owner of Mercurius allows (/peer allow).
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class Keygen {
    /** @return string the fingerprint of the new key */
    public static function create(string $file): string {
        if (file_exists($file)) {
            throw new RuntimeException('The file exists: ' . $file . ' — a key is not overwritten');
        }
        $identity = AgentIdentity::generate();
        $old = umask(0077);
        try {
            if (@file_put_contents($file, $identity->privatePem(), LOCK_EX) === false) {
                throw new RuntimeException('The key was not written: ' . $file);
            }
        } finally {
            umask($old);
        }
        @chmod($file, 0600);
        return $identity->fingerprint();
    }
}
