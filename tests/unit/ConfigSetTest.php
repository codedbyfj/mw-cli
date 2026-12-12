<?php

declare(strict_types=1);

namespace MwCli\Tests;

use MwCli\Command\Config;
use MwCli\ExitException;
use PHPUnit\Framework\TestCase;

class ConfigSetTest extends TestCase
{
    public function testFormatValueFormatsStringsJsonAndRaw(): void
    {
        $this->assertSame("'My Wiki'", Config::formatValue('My Wiki', false, false));
        $this->assertSame('true', Config::formatValue('true', true, false));
        $this->assertSame(
            "array (\n  0 => 1,\n  1 => 2,\n)",
            Config::formatValue('[1,2]', true, false)
        );
        $this->assertSame(
            '$wgServer . "/w"',
            Config::formatValue('$wgServer . "/w"', false, true)
        );
    }

    public function testFormatValueRejectsEmptyRawAndInvalidJson(): void
    {
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage('Raw value cannot be empty.');
        Config::formatValue('   ', false, true);
    }

    public function testFormatValueRejectsInvalidJson(): void
    {
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage('Invalid JSON:');
        Config::formatValue('{', true, false);
    }

    public function testRewriteUpdatesLastTopLevelAssignment(): void
    {
        $input = "<?php\n\$wgSitename = 'Old; Name';\n"
            . "if (true) {\n\t\$wgSitename = 'Inside';\n}\n"
            . "\$wgSitename = [\n\t'a',\n];\n";
        $expected = "<?php\n\$wgSitename = 'Old; Name';\n"
            . "if (true) {\n\t\$wgSitename = 'Inside';\n}\n"
            . "\$wgSitename = 'New';\n";

        $this->assertSame($expected, Config::rewrite($input, 'wgSitename', "'New'"));
    }

    public function testRewriteAppendsWhenMissingAndBeforeCloseTag(): void
    {
        $this->assertSame(
            "<?php\n\$wgSitename = 'Wiki';\n\$wgEnableUploads = true;\n",
            Config::rewrite("<?php\n\$wgSitename = 'Wiki';", 'wgEnableUploads', 'true')
        );
        $this->assertSame(
            "<?php\n\$wgEnableUploads = true;\n?>\n",
            Config::rewrite("<?php\n?>\n", 'wgEnableUploads', 'true')
        );
    }

    public function testUpdateFileFailsWhenMissing(): void
    {
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Can't write '/nonexistent/LocalSettings.php'.");
        Config::updateFile('/nonexistent/LocalSettings.php', 'wgSitename', "'Wiki'");
    }
}
