<?php

declare(strict_types=1);

namespace MwCli\Tests;

use MwCli\Command\Cli;
use MwCli\ExitException;
use PHPUnit\Framework\TestCase;

class CliUpdateTest extends TestCase
{
    public function testSelectReleaseStaysWithinMajorUnlessAllowed(): void
    {
        $releases = [
            $this->release('v1.0.0', 'mw.phar', 'https://example.org/1.0.0.phar'),
            $this->release('v0.2.0', 'mw.phar', 'https://example.org/0.2.0.phar'),
            $this->release('v0.3.0', 'mw.phar', 'https://example.org/0.3.0.phar', draft: true),
            $this->release('v0.4.0', 'mw.phar', 'https://example.org/0.4.0.phar', prerelease: true),
            $this->release('nightly', 'mw.phar', 'https://example.org/nightly.phar'),
            $this->release('v0.5.0', 'other.zip', 'https://example.org/0.5.0.zip'),
        ];

        $this->assertSame(
            ['version' => '0.2.0', 'url' => 'https://example.org/0.2.0.phar'],
            Cli::selectRelease($releases, '0.1.0', false)
        );
        $this->assertSame(
            ['version' => '1.0.0', 'url' => 'https://example.org/1.0.0.phar'],
            Cli::selectRelease($releases, '0.1.0', true)
        );
        $this->assertNull(Cli::selectRelease($releases, '1.0.0', false));
        $this->assertNull(Cli::selectRelease($releases, '1.0.0', true));
        $this->assertNull(Cli::selectRelease([], '0.1.0', false));
    }

    public function testFetchReadsContentAndRejectsMissingFile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mw-cli-fetch-');
        $this->assertIsString($tmp);
        file_put_contents($tmp, 'ok');
        try {
            $this->assertSame('ok', Cli::fetch('file://' . $tmp));
        } finally {
            unlink($tmp);
        }

        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Can't download 'file:///nonexistent-mw-cli-test'.");
        Cli::fetch('file:///nonexistent-mw-cli-test');
    }

    public function testReplacePharRejectsUnwritablePath(): void
    {
        $missing = sys_get_temp_dir() . '/mw-cli-missing-' . bin2hex(random_bytes(4)) . '.phar';
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Can't write '$missing'.");
        Cli::replacePhar($missing, 'data');
    }

    /**
     * @return array<string, mixed>
     */
    private function release(
        string $tag,
        string $assetName,
        string $url,
        bool $draft = false,
        bool $prerelease = false
    ): array {

        return [
            'tag_name' => $tag,
            'draft' => $draft,
            'prerelease' => $prerelease,
            'assets' => [
                [
                    'name' => $assetName,
                    'browser_download_url' => $url,
                ],
            ],
        ];
    }
}
