<?php

declare(strict_types=1);

namespace Tests\Transport;

use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Process\ProcessResult;
use EugeneErg\LlmIcuI18nTranslator\Process\ProcessRunnerInterface;
use EugeneErg\LlmIcuI18nTranslator\Transport\Cli;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const PHP_BINARY;

/**
 * @internal
 */
final class CliTest extends TestCase
{
    #[Test]
    public function thePromptGoesToStdin(): void
    {
        $runner = $this->createMock(ProcessRunnerInterface::class);
        $runner->expects($this->once())
            ->method('run')
            ->with(['claude', '-p'], "rules\n\ntask", 60.0, '/tmp')
            ->willReturn(new ProcessResult(0, 'answer', ''));

        $this->assertSame('answer', (new Cli(['claude', '-p'], 60.0, $runner, '/tmp'))->completeText(new Prompt('rules', 'task')));
    }

    #[Test]
    public function aFailedCommandIsATransportError(): void
    {
        $runner = self::createStub(ProcessRunnerInterface::class);
        $runner->method('run')->willReturn(new ProcessResult(2, '', "  not logged in\n"));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('claude exited with code 2: not logged in');

        (new Cli(['claude'], runner: $runner))->completeText(new Prompt('', 'x'));
    }

    #[Test]
    public function aRealCommandWorks(): void
    {
        $cli = new Cli([PHP_BINARY, '-r', 'echo strtoupper(stream_get_contents(STDIN));']);

        $this->assertSame("RULES\n\nTASK", $cli->completeText(new Prompt('rules', 'task')));
    }
}
