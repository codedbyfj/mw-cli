<?php

declare(strict_types=1);

namespace MwCli\Tests;

use MwCli\ExitException;
use MwCli\ExtensionInstaller;
use MwCli\Package;
use PHPUnit\Framework\TestCase;

class ExtensionInstallerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mw-swap-' . bin2hex(random_bytes(4));
        mkdir("$this->dir/new/A", 0755, true);
        mkdir("$this->dir/A", 0755, true);
        file_put_contents("$this->dir/A/version", 'old');
        file_put_contents("$this->dir/new/A/version", 'new');
    }

    protected function tearDown(): void
    {
        Package::removeDir($this->dir);
    }

    public function testSwapReplacesTargetsAndKeepsTheOldOnes(): void
    {
        ExtensionInstaller::swap(
            ["$this->dir/A" => ["$this->dir/new/A", "$this->dir/old-A"]],
            fn () => $this->fail('Undone')
        );
        $this->assertSame('new', file_get_contents("$this->dir/A/version"));
        $this->assertSame('old', file_get_contents("$this->dir/old-A/version"));
    }

    public function testSwapUndoesEarlierMovesWhenOneFails(): void
    {
        $undone = false;
        try {
            ExtensionInstaller::swap([
                "$this->dir/A" => ["$this->dir/new/A", "$this->dir/old-A"],
                "$this->dir/B" => ["$this->dir/new/missing", "$this->dir/old-B"],
            ], static function () use (&$undone): void {
                $undone = true;
            });
            $this->fail('Expected ExitException');
        } catch (ExitException $exception) {
            $this->assertSame(
                "Can't move '$this->dir/new/missing' to '$this->dir/B'.",
                $exception->getMessage()
            );
        }
        $this->assertSame('old', file_get_contents("$this->dir/A/version"));
        $this->assertSame('new', file_get_contents("$this->dir/new/A/version"));
        $this->assertFileDoesNotExist("$this->dir/old-A");
        $this->assertTrue($undone);
    }

    public function testRemoveDirSkipsWhatItCantRead(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root reads every directory.');
        }
        mkdir("$this->dir/A/locked/inner", 0755, true);
        chmod("$this->dir/A/locked", 0);
        try {
            Package::removeDir("$this->dir/A");
            $this->assertFileExists("$this->dir/A/locked");
            $this->assertFileDoesNotExist("$this->dir/A/version");
        } finally {
            chmod("$this->dir/A/locked", 0755);
        }
    }

    public function testRemoveDirRemovesALinkButNotWhatItPointsTo(): void
    {
        symlink("$this->dir/A", "$this->dir/link");
        Package::removeDir("$this->dir/link");
        $this->assertFalse(is_link("$this->dir/link"));
        $this->assertSame('old', file_get_contents("$this->dir/A/version"));
    }
}
