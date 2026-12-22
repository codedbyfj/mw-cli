<?php

declare(strict_types=1);

namespace MwCli\Tests;

use MwCli\Command\Cli;
use MwCli\ExitException;
use PHPUnit\Framework\TestCase;

class CliUpdateTest extends TestCase
{
    public function testUpdateScopeValidatesFlags(): void
    {
        $this->assertNull(Cli::updateScope([]));
        $this->assertSame('patch', Cli::updateScope(['patch' => true]));
        $this->assertSame('minor', Cli::updateScope(['minor' => true]));
        $this->assertSame('major', Cli::updateScope(['major' => true]));

        $this->expectException(ExitException::class);
        $this->expectExceptionMessage('Pass only one of --patch, --minor or --major.');
        Cli::updateScope(['patch' => true, 'minor' => true]);
    }

    public function testSelectReleaseRespectsScopesAndSecurityChecks(): void
    {
        $releases = [
            $this->release('v0.1.2', 'https://example.org/0.1.2'),
            $this->release('v0.2.0', 'https://example.org/0.2.0'),
            $this->release('v2.0.0', 'https://example.org/2.0.0'),
            $this->release('v0.1.9', 'https://example.org/0.1.9', draft: true),
            $this->release('v0.1.8', 'https://example.org/0.1.8', prerelease: true),
            $this->release('v0.1.7', 'http://example.org/0.1.7'),
            $this->release('v0.1.6', 'https://example.org/0.1.6', withChecksum: false),
            $this->release('nightly', 'https://example.org/nightly'),
        ];

        $this->assertSame('2.0.0', Cli::selectRelease($releases, '0.1.0', null)['version'] ?? '');
        $this->assertSame(
            '0.1.2',
            Cli::selectRelease($releases, '0.1.0', 'patch')['version'] ?? ''
        );
        $this->assertSame(
            '0.2.0',
            Cli::selectRelease($releases, '0.1.0', 'minor')['version'] ?? ''
        );
        $this->assertSame(
            '2.0.0',
            Cli::selectRelease($releases, '0.1.0', 'major')['version'] ?? ''
        );
        $this->assertNull(Cli::selectRelease($releases, '2.0.0', null));
    }

    public function testVerifyChecksumAcceptsValidHashAndRejectsBadInput(): void
    {
        $hash = hash('sha256', 'hello');
        Cli::verifyChecksum('hello', "$hash  mw.phar\n");
        Cli::verifyChecksum('hello', $hash);

        try {
            Cli::verifyChecksum('hello', 'not-a-hash');
            $this->fail('Expected ExitException for malformed checksum.');
        } catch (ExitException $exception) {
            $this->assertSame('Invalid SHA-256 checksum file.', $exception->getMessage());
        }

        $this->expectException(ExitException::class);
        $this->expectExceptionMessage('Downloaded file does not match the SHA-256 checksum.');
        Cli::verifyChecksum('tampered', $hash);
    }

    public function testAssertHttpsUrlRejectsNonHttps(): void
    {
        Cli::assertHttpsUrl('https://example.org/mw.phar');
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Refusing non-HTTPS URL 'http://example.org/mw.phar'.");
        Cli::assertHttpsUrl('http://example.org/mw.phar');
    }

    public function testReplacePharValidatesAndCleansUp(): void
    {
        $missing = sys_get_temp_dir() . '/mw-cli-missing-' . bin2hex(random_bytes(4)) . '.phar';
        try {
            Cli::replacePhar($missing, 'data');
            $this->fail('Expected ExitException for unwritable path.');
        } catch (ExitException $exception) {
            $this->assertSame("Can't write '$missing'.", $exception->getMessage());
        }

        $dir = sys_get_temp_dir() . '/mw-cli-phar-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $target = "$dir/mw.phar";
        $buildScript = dirname(__DIR__, 2) . '/tools/build-phar.php';
        $exitCode = 1;
        exec(
            escapeshellarg(PHP_BINARY) . ' -d phar.readonly=0 '
                . escapeshellarg($buildScript) . ' ' . escapeshellarg($target),
            $output,
            $exitCode
        );
        $this->assertSame(0, $exitCode);
        $validBytes = file_get_contents($target);
        $this->assertIsString($validBytes);

        try {
            Cli::replacePhar($target, 'not a phar');
            $this->fail('Expected ExitException for invalid phar.');
        } catch (ExitException $exception) {
            $this->assertSame(
                'Downloaded file is not a valid phar archive.',
                $exception->getMessage()
            );
            $this->assertSame(['.', '..', 'mw.phar'], scandir($dir));
        }

        Cli::replacePhar($target, $validBytes);
        $this->assertSame($validBytes, file_get_contents($target));
        unlink($target);
        rmdir($dir);
    }

    /**
     * @return array<string, mixed>
     */
    private function release(
        string $tag,
        string $baseUrl,
        bool $draft = false,
        bool $prerelease = false,
        bool $withChecksum = true
    ): array {

        $assets = [
            [
                'name' => 'mw.phar',
                'browser_download_url' => "$baseUrl.phar",
            ],
        ];
        if ($withChecksum) {
            $assets[] = [
                'name' => 'mw.phar.sha256',
                'browser_download_url' => "$baseUrl.phar.sha256",
            ];
        }
        return [
            'tag_name' => $tag,
            'draft' => $draft,
            'prerelease' => $prerelease,
            'assets' => $assets,
        ];
    }
}
