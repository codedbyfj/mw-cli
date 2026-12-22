<?php

declare(strict_types=1);

namespace MwCli\Tests;

use MwCli\PharUpdater;
use PHPUnit\Framework\TestCase;

class CliUpdateTest extends TestCase
{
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

        $this->assertSame(
            '2.0.0',
            PharUpdater::selectRelease($releases, '0.1.0')['version'] ?? ''
        );
        $this->assertSame(
            '0.1.2',
            PharUpdater::selectRelease($releases, '0.1.0', 'patch')['version'] ?? ''
        );
        $this->assertSame(
            '0.2.0',
            PharUpdater::selectRelease($releases, '0.1.0', 'minor')['version'] ?? ''
        );
        $this->assertSame(
            '2.0.0',
            PharUpdater::selectRelease($releases, '0.1.0', 'major')['version'] ?? ''
        );
        $this->assertNull(PharUpdater::selectRelease($releases, '2.0.0', null));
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
