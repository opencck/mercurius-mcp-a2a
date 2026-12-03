<?php

declare(strict_types=1);

namespace Mercurius\McpA2a;

use Mercurius\Peer\A2a;
use RuntimeException;

/**
 * Files between the client of MCP and Mercurius: the client names a file of its own by its path, a file of an answer
 * is kept in one folder under its own name without the directories, and a second file of the same name gets a prefix
 * instead of overwriting the first.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class Files {
    public function __construct(private readonly string $folder, private readonly int $max = A2a::FILE_MAX) {}

    /**
     * @return array{name: string, bytes: string}
     * @throws RuntimeException
     */
    public function read(string $path): array {
        $size = is_file($path) && is_readable($path) ? filesize($path) : false;
        if ($size === false) {
            throw new RuntimeException('no readable file ' . $path);
        }
        if ($size > $this->max) {
            throw new RuntimeException('the file ' . basename($path) . ' is larger than ' . intdiv(A2a::FILE_MAX, 1_000_000) . ' MB');
        }
        $bytes = file_get_contents($path);
        return $bytes === false ? throw new RuntimeException('no readable file ' . $path) : ['name' => basename($path), 'bytes' => $bytes];
    }

    /** @throws RuntimeException */
    public function save(string $name, string $bytes): string {
        if (!is_dir($this->folder) && !@mkdir($this->folder, 0700, true) && !is_dir($this->folder)) {
            throw new RuntimeException('cannot make the folder ' . $this->folder);
        }
        $name = A2a::fileName(basename(str_replace('\\', '/', $name)));
        $path = $this->folder . '/' . $name;
        while (file_exists($path)) {
            $path = $this->folder . '/' . bin2hex(random_bytes(3)) . '-' . $name;
        }
        if (file_put_contents($path, $bytes) === false) {
            throw new RuntimeException('cannot write ' . $path);
        }
        return $path;
    }
}
