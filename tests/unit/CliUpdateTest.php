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
            ['tag_name' => 'v0.1.5', 'assets' => 'invalid'],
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

    public function testRedirectLocationExtractsHeader(): void
    {
        $this->assertNull(Cli::redirectLocation(['HTTP/1.1 200 OK']));
        $this->assertNull(Cli::redirectLocation(['HTTP/1.1 302 Found']));
        $this->assertSame(
            'https://example.org/next.phar',
            Cli::redirectLocation(['HTTP/1.1 302 Found', 'Location: https://example.org/next.phar'])
        );
    }

    public function testFetchFollowsHttpsRedirectsAndRejectsFailures(): void
    {
        $body = Cli::fetch(
            'https://example.org/start',
            2,
            static fn (string $url): array => $url === 'https://example.org/start'
                ? [
                    'body' => '',
                    'headers' => ['HTTP/1.1 302 Found', 'Location: https://example.org/final'],
                ]
                : ['body' => 'ok', 'headers' => ['HTTP/1.1 200 OK']]
        );
        $this->assertSame('ok', $body);

        $this->assertFetchError(
            "Refusing non-HTTPS URL 'http://example.org/bad'.",
            'https://example.org/start',
            2,
            static fn (): array => [
                'body' => '',
                'headers' => ['HTTP/1.1 302 Found', 'Location: http://example.org/bad'],
            ]
        );
        $this->assertFetchError(
            "Too many redirects while downloading 'https://example.org/loop'.",
            'https://example.org/loop',
            0,
            static fn (): array => [
                'body' => '',
                'headers' => ['HTTP/1.1 302 Found', 'Location: https://example.org/loop'],
            ]
        );
        $this->assertFetchError(
            "Can't download 'https://example.org/empty'.",
            'https://example.org/empty',
            1,
            static fn (): array => ['body' => '', 'headers' => ['HTTP/1.1 200 OK']]
        );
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

        [$dir, $target, $validBytes] = $this->buildFixturePhar();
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

    public function testUpdateArchiveHandlesInvalidUpToDateAndValidRelease(): void
    {
        [$dir, $target, $validBytes] = $this->buildFixturePhar();
        $checksum = hash('sha256', $validBytes) . "  mw.phar\n";
        $releasesJson = json_encode([$this->release('v0.2.0', 'https://example.org/0.2.0')]);
        $this->assertIsString($releasesJson);

        try {
            Cli::updateArchive(
                $target,
                ['yes' => true],
                'https://example.org/r',
                static fn (): string => 'x'
            );
            $this->fail('Expected ExitException for invalid JSON.');
        } catch (ExitException $exception) {
            $this->assertSame(
                "Invalid release list from 'https://example.org/r'.",
                $exception->getMessage()
            );
        }

        ob_start();
        Cli::updateArchive($target, ['yes' => true], 'https://example.org/r', static fn () => '[]');
        $this->assertStringContainsString('already up to date.', (string) ob_get_clean());

        $fetcher = static fn (string $url): string => match ($url) {
            'https://example.org/r' => $releasesJson,
            'https://example.org/0.2.0.phar.sha256' => $checksum,
            default => $validBytes,
        };
        ob_start();
        Cli::updateArchive($target, ['yes' => true], 'https://example.org/r', $fetcher);
        $this->assertStringContainsString('Updated mw to 0.2.0.', (string) ob_get_clean());
        unlink($target);
        rmdir($dir);
    }

    private function assertFetchError(
        string $expectedMessage,
        string $url,
        int $redirectsLeft,
        callable $request
    ): void {

        try {
            Cli::fetch($url, $redirectsLeft, $request);
            $this->fail("Expected ExitException: $expectedMessage");
        } catch (ExitException $exception) {
            $this->assertSame($expectedMessage, $exception->getMessage());
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function buildFixturePhar(): array
    {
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
        return [$dir, $target, $validBytes];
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
