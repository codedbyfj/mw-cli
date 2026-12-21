<?php

declare(strict_types=1);

namespace MwCli\Tests;

use MwCli\Command\Config;
use MwCli\ExitException;
use PHPUnit\Framework\TestCase;

class ConfigSetTest extends TestCase
{
    public function testFormatValueFormatsStringsAndRaw(): void
    {
        $this->assertSame("'My Wiki'", Config::formatValue('My Wiki', false));
        $this->assertSame('$wgServer . "/w"', Config::formatValue('$wgServer . "/w"', true));
    }

    public function testFormatValueRejectsEmptyRaw(): void
    {
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage('Raw value cannot be empty.');
        Config::formatValue('   ', true);
    }

    public function testRewriteUpdatesSafeTopLevelAssignmentAndHandlesClosuresAndCloseTag(): void
    {
        $input = "<?php\n\$wgSitename = 'Old; Name';\n"
            . "\$wgSitename = [\n\t'cb' => static function () { return 1; },\n];\n";
        $expected = "<?php\n\$wgSitename = 'Old; Name';\n\$wgSitename = 'New';\n";

        $this->assertSame([$expected, false], Config::rewrite($input, 'wgSitename', "'New'"));
        $this->assertSame(
            ["<?php\n\$wgSitename = 'New'; ?>\n", false],
            Config::rewrite("<?php\n\$wgSitename = 'Old' ?>\n", 'wgSitename', "'New'")
        );
    }

    public function testRewriteAllowsLaterReadsAndDetectsLaterWrites(): void
    {
        $withRead = "<?php\n\$wgScriptPath = '/w';\n"
            . "\$wgResourceBasePath = \$wgScriptPath;\n"
            . "\$s = \"\$wgScriptPath/x\";\n";
        $this->assertSame(
            [
                "<?php\n\$wgScriptPath = '/wiki';\n"
                    . "\$wgResourceBasePath = \$wgScriptPath;\n"
                    . "\$s = \"\$wgScriptPath/x\";\n",
                false,
            ],
            Config::rewrite($withRead, 'wgScriptPath', "'/wiki'")
        );

        $withSubscriptWrite = "<?php\n\$wgA = [];\n\$wgA['x'] = 1;\n";
        $this->assertSame(
            ["{$withSubscriptWrite}\$wgA = 'B';\n", true],
            Config::rewrite($withSubscriptWrite, 'wgA', "'B'")
        );

        $withInc = "<?php\n\$wgN = 1;\n++\$wgN;\n";
        $this->assertSame(
            ["{$withInc}\$wgN = 5;\n", true],
            Config::rewrite($withInc, 'wgN', '5')
        );

        $this->assertSame(
            ["<?php\n\$wgA = 2;\n\$wgA", false],
            Config::rewrite("<?php\n\$wgA = 1;\n\$wgA", 'wgA', '2')
        );
    }

    public function testRewriteAppendsWhenConditionalOrAltSyntax(): void
    {
        $conditional = "<?php\nif (\$x) \$wgSitename = 'A';\n";
        $this->assertSame(
            ["{$conditional}\$wgSitename = 'B';\n", true],
            Config::rewrite($conditional, 'wgSitename', "'B'")
        );

        $altSyntax = "<?php\nif (\$x):\n\t\$wgSitename = 'A';\nendif;\n";
        $this->assertSame(
            ["{$altSyntax}\$wgSitename = 'B';\n", true],
            Config::rewrite($altSyntax, 'wgSitename', "'B'")
        );
    }

    public function testRewriteAppendsWhenMissingAndBeforeCloseTag(): void
    {
        $this->assertSame(
            ["<?php\n\$wgSitename = 'Wiki';\n\$wgEnableUploads = true;\n", true],
            Config::rewrite("<?php\n\$wgSitename = 'Wiki';", 'wgEnableUploads', 'true')
        );
        $this->assertSame(
            ["<?php\n\$wgEnableUploads = true;\n?>\n", true],
            Config::rewrite("<?php\n?>\n", 'wgEnableUploads', 'true')
        );
        $reopened = "<?php\n\$a = 1;\n?>\n<p>x</p>\n<?php\n\$b = 2;\n";
        $this->assertSame(
            ["$reopened\$wgEnableUploads = true;\n", true],
            Config::rewrite($reopened, 'wgEnableUploads', 'true')
        );
        $this->assertSame(
            ["<?php\nif (\$x) { ?>\n<p>x</p>\n<?php }\n\$wgEnableUploads = true;\n", true],
            Config::rewrite("<?php\nif (\$x) { ?>\n<p>x</p>\n<?php }\n", 'wgEnableUploads', 'true')
        );
        foreach (["<?php\n\$wgSitename", "<?php\n\$wgSitename = 'W' ?>\n"] as $input) {
            try {
                Config::rewrite($input, 'wgEnableUploads', 'true');
                $this->fail('Expected ExitException');
            } catch (ExitException $exception) {
                $this->assertSame(
                    'The end of the file is not at a top-level statement boundary. Use --anchor.',
                    $exception->getMessage()
                );
            }
        }
    }

    public function testRewriteAppendsInsteadOfDroppingChainedAssignment(): void
    {
        $input = "<?php\n\$wgA = \$wgB = 1;\n";
        $this->assertSame(
            ["$input\$wgA = 2;\n", true],
            Config::rewrite($input, 'wgA', '2')
        );
    }

    public function testFormatValueRejectsUndefinedConstant(): void
    {
        $this->assertSame(' TRUE ', Config::formatValue(' TRUE ', true));
        $this->assertSame('PHP_INT_MAX', Config::formatValue('PHP_INT_MAX', true));
        $this->assertSame('__DIR__', Config::formatValue('__DIR__', true));
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Undefined constant 'yes'. Leave out --raw for a string.");
        Config::formatValue(' yes', true);
    }

    public function testRewriteAnchorPlacesBeforeAndAfterAndIgnoresReads(): void
    {
        $input = "<?php\n\$wgSitename = 'Wiki';\n\$wgServer = \$wgEnableUploads;\n";
        $this->assertSame(
            [
                "<?php\n\$wgSitename = 'Wiki';\n"
                    . "\$wgEnableUploads = true;\n\$wgServer = \$wgEnableUploads;\n",
                true,
            ],
            Config::rewrite($input, 'wgEnableUploads', 'true', '$wgServer =', 'before')
        );
        $this->assertSame(
            [
                "<?php\n\$wgSitename = 'Wiki';\n"
                    . "\$wgEnableUploads = true;\n\$wgServer = 'http://localhost';\n",
                true,
            ],
            Config::rewrite(
                "<?php\n\$wgSitename = 'Wiki';\n\$wgServer = 'http://localhost';\n",
                'wgEnableUploads',
                'true',
                '$wgSitename =',
                'after'
            )
        );
    }

    public function testRewriteAnchorRejectsInvalidLocationsAndLaterWrite(): void
    {
        $input = "<?php\n\$wgC = 1;\n\$wgC = 2;\n\$wgB = 3;\n"
            . "if (\$x) {\n\t\$wgInside = 1;\n}\n"
            . "/* start\n * comment line\n */\n"
            . "if (\$y) {\n\t\$wgA = 2;\n}\n"
            . "?>\n<html>\n";
        foreach (
            [
                ['nope', "Anchor 'nope' not found."],
                ['$wgC =', "Anchor '\$wgC =' matched multiple lines."],
                ['$wgInside =', "Anchor '\$wgInside =' is not at a top-level statement boundary."],
                ['comment line', "Anchor 'comment line' is not at a top-level statement boundary."],
                ['<html>', "Anchor '<html>' is not at a top-level statement boundary."],
                ['$wgB =', "Setting 'wgA' is written later in the file."],
            ] as [$anchor, $message]
        ) {
            try {
                Config::rewrite($input, 'wgA', '9', $anchor, 'after');
                $this->fail("Expected ExitException for $anchor");
            } catch (ExitException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    public function testUpdateFileChecksExtensionMissingAndSyntax(): void
    {
        try {
            Config::updateFile('/tmp/settings.yaml', 'wgSitename', "'Wiki'");
            $this->fail('Expected ExitException');
        } catch (ExitException $exception) {
            $this->assertStringContainsString(
                'only PHP settings files are supported',
                $exception->getMessage()
            );
        }

        try {
            Config::updateFile('/nonexistent/LocalSettings.php', 'wgSitename', "'Wiki'");
            $this->fail('Expected ExitException');
        } catch (ExitException $exception) {
            $this->assertSame(
                "Can't read '/nonexistent/LocalSettings.php'.",
                $exception->getMessage()
            );
        }

        $file = sys_get_temp_dir() . '/mw-cli-config-test-' . getmypid() . '.php';
        file_put_contents($file, "<?php\n\$wgSitename = 'Wiki';\n");
        try {
            $this->expectException(ExitException::class);
            Config::updateFile($file, 'wgMaxUploadSize', '5 // comment');
        } finally {
            $this->assertSame("<?php\n\$wgSitename = 'Wiki';\n", file_get_contents($file));
            @unlink($file);
        }
    }

    public function testAnchorWithBlankLineAndIndentation(): void
    {
        $input = "<?php\n\$wgSitename = 'Wiki';\n\n  \$wgLogo = '/logo.png';\n";
        [$contents, $added] = Config::rewrite(
            $input,
            'wgAllowSiteCSSOnRestrictedPages',
            'true',
            '$wgSitename =',
            'after'
        );
        $this->assertTrue($added);
        [$contents, $added] = Config::rewrite(
            $contents,
            'wgReadOnly',
            "'Maintenance'",
            '$wgLogo =',
            'before'
        );
        $this->assertTrue($added);
        [$contents, $added] = Config::rewrite(
            $contents,
            'wgEnableUploads',
            'true',
            '$wgLogo =',
            'after'
        );
        $this->assertTrue($added);
        $this->assertSame(
            "<?php\n\$wgSitename = 'Wiki';\n\$wgAllowSiteCSSOnRestrictedPages = true;\n\n"
                . "\$wgReadOnly = 'Maintenance';\n  \$wgLogo = '/logo.png';\n"
                . "\$wgEnableUploads = true;\n",
            $contents
        );
    }

    public function testAltSyntaxElseAndBracelessTernaryDoNotLeakDepth(): void
    {
        $input = "<?php\nif (false):\n    \$wgA = 1;\nelseif (false):\n    \$wgA = 2;\n"
            . "else:\n    \$wgA = 3;\nendif;\n"
            . "if (false) \$wgB = true ? 1 : 2;\n\$wgSitename = 'Old';\n";
        [$contents, $added] = Config::rewrite($input, 'wgSitename', "'New'");
        $this->assertFalse($added);
        $this->assertStringContainsString("\$wgSitename = 'New';", $contents);
    }

    public function testWithStatementsAppendsLinesOrFailsInsideAStatement(): void
    {
        $file = sys_get_temp_dir() . '/mw-append-' . bin2hex(random_bytes(4)) . '.php';
        try {
            file_put_contents($file, "<?php\n\$wgSitename = 'W';");
            $this->assertSame(
                ["<?php\n\$wgSitename = 'W';", "<?php\n\$wgSitename = 'W';\nx();\ny();\n"],
                Config::withStatements($file, ['x();', 'y();'])
            );
            file_put_contents($file, "<?php\n\$wgSitename");
            $this->expectException(ExitException::class);
            $this->expectExceptionMessage("The end of '$file' is not at a statement boundary.");
            Config::withStatements($file, ['x();']);
        } finally {
            unlink($file);
        }
    }
}
