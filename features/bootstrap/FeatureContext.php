<?php

declare(strict_types=1);

namespace MwCli\Tests\Behat;

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use RuntimeException;

/**
 * Commands run inside the test wiki container (docker-compose.yml),
 * in /var/www/html unless a step changes that. Override the prefix with MW_CLI_EXEC.
 */
class FeatureContext implements Context
{
    private string $stdout = '';
    private string $stderr = '';
    private int $code = 0;

    /**
     * @BeforeScenario
     */
    public function resetWiki(): void
    {
        $this->exec('reset-wiki');
        if ($this->code !== 0) {
            throw new RuntimeException(
                'Could not reset the test wiki. Is it running (docker compose up -d)?'
                    . "\n$this->stderr"
            );
        }
    }

    /**
     * @Given a wiki
     */
    public function aWiki(): void
    {
        // Reset by resetWiki(); the step exists so scenarios state their precondition.
    }

    /**
     * @Given a file :path with:
     */
    public function aFileWith(string $path, PyStringNode $content): void
    {
        $file = escapeshellarg($path);
        $this->exec("mkdir -p \"$(dirname $file)\" && cat > $file", $content->getRaw() . "\n");
        if ($this->code !== 0) {
            throw new RuntimeException("Could not write $path:\n$this->stderr");
        }
    }

    /**
     * @When I run :command
     */
    public function iRun(string $command): void
    {
        $this->iTry($command);
        if ($this->code !== 0) {
            throw new RuntimeException(
                "'$command' failed with code $this->code.\n"
                    . "STDOUT:\n$this->stdout\nSTDERR:\n$this->stderr"
            );
        }
    }

    /**
     * @When I try :command
     */
    public function iTry(string $command): void
    {
        $this->exec($command);
        // The test wiki sets $wgDevelopmentWarnings, so deprecated calls print a PHP notice.
        $output = "$this->stdout\n$this->stderr";
        if (preg_match('/^(PHP )?(Deprecated|Notice): .*/m', $output, $match)) {
            throw new RuntimeException("'$command' printed a PHP notice:\n$match[0]");
        }
    }

    /**
     * @Then STDOUT should be:
     */
    public function stdoutShouldBe(PyStringNode $expected): void
    {
        $this->assertSame($expected->getRaw(), rtrim($this->stdout, "\n"), 'STDOUT');
    }

    /**
     * @Then STDOUT should be like:
     */
    public function stdoutShouldBeLike(PyStringNode $expected): void
    {
        // Like "should be", but {id} stands for any ID (a positive number), e.g. one the
        // install assigns, {timestamp} for any 'Y-m-d H:i:s' timestamp, and {seconds} for any
        // duration in seconds.
        $pattern = strtr(preg_quote($expected->getRaw(), '#'), [
            '\{id\}' => '[1-9][0-9]*',
            '\{timestamp\}' => '\d{4}-\d\d-\d\d \d\d:\d\d:\d\d',
            '\{seconds\}' => '\d+(?:\.\d+)?',
        ]);
        if (!preg_match("#^$pattern$#", rtrim($this->stdout, "\n"))) {
            throw new RuntimeException(
                "STDOUT is:\n$this->stdout\nExpected ({id} is any ID, {timestamp} any time, "
                    . "{seconds} any duration):\n"
                    . "{$expected->getRaw()}\n\n"
                    . "STDERR:\n$this->stderr"
            );
        }
    }

    /**
     * @Then STDOUT should contain:
     */
    public function stdoutShouldContain(PyStringNode $expected): void
    {
        $this->assertContains($expected->getRaw(), $this->stdout, 'STDOUT');
    }

    /**
     * @Then STDOUT should not contain:
     */
    public function stdoutShouldNotContain(PyStringNode $unexpected): void
    {
        if (str_contains($this->stdout, $unexpected->getRaw())) {
            throw new RuntimeException(
                "STDOUT contains:\n{$unexpected->getRaw()}\n\nSTDOUT:\n$this->stdout\n"
                    . "STDERR:\n$this->stderr"
            );
        }
    }

    /**
     * @Then STDERR should contain:
     */
    public function stderrShouldContain(PyStringNode $expected): void
    {
        $this->assertContains($expected->getRaw(), $this->stderr, 'STDERR');
    }

    /**
     * @Then the return code should be :code
     */
    public function theReturnCodeShouldBe(int $code): void
    {
        $this->assertSame((string) $code, (string) $this->code, 'Return code');
    }

    private function exec(string $command, ?string $stdin = null): void
    {
        $prefix = getenv('MW_CLI_EXEC') ?: 'docker compose exec -T -w /var/www/html wiki';
        // stderr goes to a file: reading two pipes one after the other can deadlock.
        $stderr = tempnam(sys_get_temp_dir(), 'mw-cli-stderr')
            ?: throw new RuntimeException('Could not create a temp file for stderr.');
        $pipes = [];
        $proc = proc_open(
            "$prefix sh -c " . escapeshellarg($command),
            [['pipe', 'r'], ['pipe', 'w'], ['file', $stderr, 'w']],
            $pipes,
            dirname(__DIR__, 2)
        );
        fwrite($pipes[0], $stdin ?? '');
        fclose($pipes[0]);
        $this->stdout = (string) stream_get_contents($pipes[1]);
        $this->code = proc_close($proc);
        $this->stderr = (string) file_get_contents($stderr);
        unlink($stderr);
    }

    private function assertSame(string $expected, string $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(
                "$what is:\n$actual\n\nExpected:\n$expected\n\nSTDERR:\n$this->stderr"
            );
        }
    }

    private function assertContains(string $needle, string $haystack, string $what): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException("$what does not contain:\n$needle\n\n$what:\n$haystack");
        }
    }
}
