<?php

declare(strict_types=1);

namespace Mercurius\McpA2a\Test;

use Mercurius\McpA2a\Files;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Files of the client go to Mercurius by their path; files of an answer land in one folder under a safe name.
 *
 * spec: brief/network.md#мост-mcpa2a
 */
final class FilesTest extends TestCase {
    private string $dir;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/a2a-files-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void {
        foreach ([$this->dir . '/out/*', $this->dir . '/*'] as $pattern) {
            $found = glob($pattern);
            foreach ($found === false ? [] : $found as $file) {
                is_dir($file) ? rmdir($file) : unlink($file);
            }
        }
        is_dir($this->dir) && rmdir($this->dir);
    }

    public function testAFileIsReadWithItsName(): void {
        mkdir($this->dir);
        file_put_contents($this->dir . '/report.txt', 'отчёт');

        self::assertSame(['name' => 'report.txt', 'bytes' => 'отчёт'], (new Files($this->dir . '/out'))->read($this->dir . '/report.txt'));
    }

    public function testAMissingFileIsRefused(): void {
        $this->expectException(RuntimeException::class);
        (new Files($this->dir . '/out'))->read($this->dir . '/none.txt');
    }

    public function testATooLargeFileIsRefused(): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('20 MB');
        (new Files($this->dir . '/out', 4))->read(__FILE__);
    }

    public function testAnAnswerFileStaysInsideItsFolder(): void {
        $files = new Files($this->dir . '/out');

        $path = $files->save('../../etc/passwd', 'x');
        $again = $files->save('../../etc/passwd', 'y');

        self::assertSame(realpath($this->dir . '/out'), realpath(dirname($path)));
        self::assertSame('passwd', basename($path));
        self::assertNotSame($path, $again, 'a second file of the same name does not overwrite the first');
        self::assertSame('x', file_get_contents($path));
    }
}
