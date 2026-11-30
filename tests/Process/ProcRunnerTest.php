<?php

declare(strict_types=1);

namespace Tests\Process;

use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Process\ProcRunner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function strlen;

use const PHP_BINARY;

/**
 * @internal
 */
final class ProcRunnerTest extends TestCase
{
    #[Test]
    public function largeInputGoesThroughStdin(): void
    {
        $input = str_repeat('Привет мир. ', 50_000); // 1 MB: far over any argument length limit

        $result = (new ProcRunner())->run([PHP_BINARY, '-r', 'echo strlen(stream_get_contents(STDIN));'], $input, 30.0);

        $this->assertSame(0, $result->exitCode);
        $this->assertSame((string) strlen($input), $result->output);
    }

    #[Test]
    public function argumentsAreNotInterpretedByAShell(): void
    {
        $result = (new ProcRunner())->run([PHP_BINARY, '-r', 'echo $argv[1];', '$(echo hacked); `id`'], '', 30.0);

        $this->assertSame('$(echo hacked); `id`', $result->output);
    }

    #[Test]
    public function itRunsInTheGivenDirectory(): void
    {
        $directory = (string) realpath(sys_get_temp_dir());

        $this->assertSame($directory, (new ProcRunner())->run([PHP_BINARY, '-r', 'echo getcwd();'], '', 30.0, $directory)->output);
    }

    #[Test]
    public function exitCodeAndErrorsAreReturned(): void
    {
        $result = (new ProcRunner())->run([PHP_BINARY, '-r', 'fwrite(STDERR, "bad"); exit(3);'], '', 30.0);

        $this->assertSame(3, $result->exitCode);
        $this->assertSame('bad', $result->errorOutput);
    }

    #[Test]
    public function aHangingCommandIsStopped(): void
    {
        $start = microtime(true);

        try {
            (new ProcRunner())->run([PHP_BINARY, '-r', 'sleep(10);'], '', 0.3);
            self::fail('expected an exception');
        } catch (TransportException $exception) {
            $this->assertStringContainsString('did not finish in 0.3 s', $exception->getMessage());
            $this->assertLessThan(5.0, microtime(true) - $start);
        }
    }

    #[Test]
    public function aMissingProgramFails(): void
    {
        // depending on the platform proc_open fails at once or the child exits with 127
        try {
            $this->assertNotSame(0, (new ProcRunner())->run(['/nonexistent/llm-cli'], 'x', 30.0)->exitCode);
        } catch (TransportException $exception) {
            $this->assertSame('Cannot start /nonexistent/llm-cli.', $exception->getMessage());
        }
    }
}
