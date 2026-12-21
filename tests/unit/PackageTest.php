<?php

declare(strict_types=1);

namespace MwCli\Tests;

use MwCli\ExitException;
use MwCli\Package;
use MwCli\Runner;
use PHPUnit\Framework\TestCase;

class PackageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mw-cli-pkg-' . uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            exec('rmdir /s /q ' . escapeshellarg($this->dir));
            return;
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testEmptyPackagesDir(): void
    {
        $this->assertSame([], Package::commands("$this->dir/missing"));
        $this->assertSame([], Package::rows("$this->dir/missing", true));
    }

    public function testCommandsAndListFromInstalledJson(): void
    {
        $pkgDir = "$this->dir/.mw/packages";
        mkdir("$pkgDir/vendor/composer", 0777, true);
        file_put_contents(
            "$pkgDir/vendor/autoload.php",
            "<?php\n"
                . 'class DummyPkgCmd extends \MwCli\Command '
                . '{ public function __invoke(array $a, array $o): void {} }' . "\n"
        );
        file_put_contents(
            "$pkgDir/composer.json",
            json_encode(['require' => ['acme/hello' => '@dev']])
        );
        file_put_contents(
            "$pkgDir/vendor/composer/installed.json",
            json_encode([
                'packages' => [
                    [
                        'name' => 'acme/hello',
                        'version' => 'dev-main',
                        'extra' => [
                            'mw-cli' => [
                                'commands' => [
                                    'hello' => 'DummyPkgCmd',
                                    'bad' => 'stdClass',
                                ],
                            ],
                        ],
                    ],
                    [
                        'name' => 'acme/dep',
                        'version' => '1.0.0',
                    ],
                    'invalid-entry',
                ],
            ])
        );

        $commands = Package::commands($pkgDir);
        $this->assertSame('DummyPkgCmd', $commands['hello'] ?? null);
        $this->assertArrayNotHasKey('bad', $commands);

        $row = Package::rows($pkgDir, false)[0];
        $this->assertSame(
            ['acme/hello', 'dev-main', '', 'hello, bad'],
            [$row['name'], $row['version'], $row['update'], $row['commands']]
        );
    }

    public function testUninstallMissingPackageFails(): void
    {
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Package 'acme/missing' is not installed.");
        Package::uninstall($this->dir, 'acme/missing');
    }

    public function testGetWithoutFilesFails(): void
    {
        file_put_contents("$this->dir/composer.json", '{"require": {"acme/gone": "@dev"}}');
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage('but its files are missing.');
        Package::get($this->dir, 'acme/gone', false);
    }

    public function testPackagesDirWithoutHomeFails(): void
    {
        $runner = new Runner(['package', 'list'], $this->dir, null);
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage('nor HOME is set.');
        $runner->packagesDir();
    }

    public function testUnknownCommandDefersOnlyWhenWikiExists(): void
    {
        $wiki = "$this->dir/wiki";
        mkdir("$wiki/maintenance", 0777, true);
        mkdir("$wiki/includes", 0777, true);
        touch("$wiki/maintenance/run.php");
        touch("$wiki/includes/Defines.php");

        $withWiki = new Runner(['ext-cmd'], $wiki, $this->dir);
        $this->assertTrue($withWiki->needsWiki());
        $withWiki->validate();

        $helpWithWiki = new Runner(['help', 'ext-cmd'], $wiki, $this->dir);
        $this->assertTrue($helpWithWiki->needsWiki());

        $withPath = new Runner(['ext-cmd', '--path=/some/wiki'], $this->dir, $this->dir);
        $this->assertTrue($withPath->needsWiki());

        $withoutWiki = new Runner(['ext-cmd'], $this->dir, $this->dir);
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("'ext-cmd' is not a registered mw command.");
        $withoutWiki->needsWiki();
    }

    public function testInstallValidationErrors(): void
    {
        $file = "$this->dir/not-a-dir";
        touch($file);
        try {
            Package::install($file, 'acme/pkg');
            $this->fail('Expected ExitException');
        } catch (ExitException $exception) {
            $this->assertStringContainsString(
                "Can't create package directory",
                $exception->getMessage()
            );
        }

        // A path that isn't UTF-8 can't go into composer.json.
        $latin1 = "$this->dir/pkg-\xE9";
        if (@mkdir($latin1)) {
            file_put_contents("$latin1/composer.json", '{"name": "acme/latin1"}');
            try {
                Package::install("$this->dir/pkgs", $latin1);
                $this->fail('Expected ExitException');
            } catch (ExitException $exception) {
                $this->assertStringContainsString('Malformed UTF-8', $exception->getMessage());
            }
            $this->assertSame(
                ['repositories' => []],
                json_decode((string) file_get_contents("$this->dir/pkgs/composer.json"), true)
            );
        }

        $emptyPkg = "$this->dir/empty-pkg";
        mkdir($emptyPkg, 0777, true);
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("No valid package name in '");
        Package::install("$this->dir/pkgs", $emptyPkg);
    }

    public function testBuiltinAndSshDoNotLoadPackages(): void
    {
        $pkgDir = "$this->dir/.mw/packages";
        mkdir("$pkgDir/vendor", 0777, true);
        file_put_contents(
            "$pkgDir/vendor/autoload.php",
            "<?php\ntouch(__DIR__ . '/loaded');\n"
        );

        $builtin = new Runner(['package', 'list'], $this->dir, $this->dir);
        $this->assertFalse($builtin->needsWiki());
        $builtin->validate();
        new Runner(['help', 'page'], $this->dir, $this->dir);
        $ssh = new Runner(['--ssh=deploy@wiki.example.org', 'hello'], $this->dir, $this->dir);
        $this->assertNotNull($ssh->sshCommand(false));
        $this->assertFileDoesNotExist("$pkgDir/vendor/loaded");

        new Runner(['help'], $this->dir, $this->dir);
        $this->assertFileExists("$pkgDir/vendor/loaded");
    }

    public function testBrokenAutoloaderSkipsPackages(): void
    {
        mkdir("$this->dir/vendor", 0777, true);
        file_put_contents(
            "$this->dir/vendor/autoload.php",
            "<?php\nthrow new \\RuntimeException('Broken.');\n"
        );
        $this->assertSame([], Package::commands($this->dir));
    }
}
