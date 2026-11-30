<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Transport;

use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Completion\TextCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Process\ProcessRunnerInterface;
use EugeneErg\LlmIcuI18nTranslator\Process\ProcRunner;

/**
 * A model behind a command-line tool that reads the prompt from stdin and prints
 * the answer: `claude -p`, `codex exec -`, `gemini`, `ollama run <model>` and so on.
 * The tool uses its own sign-in, the library never sees credentials.
 *
 * Text only: wrap it in PromptedJson for the translator.
 */
final readonly class Cli implements TextCompletionInterface
{
    /**
     * @param non-empty-list<string> $command the program and its arguments, run without a shell
     * @param string|null $workingDirectory where to run it; tools that read configuration from the
     *                                      current directory (hooks, plugins) are safer in an empty one
     */
    public function __construct(
        private array $command,
        private float $timeoutSeconds = 300.0,
        private ProcessRunnerInterface $runner = new ProcRunner(),
        private string|null $workingDirectory = null,
    ) {
    }

    public function completeText(Prompt $prompt): string
    {
        $result = $this->runner->run($this->command, $prompt->toText(), $this->timeoutSeconds, $this->workingDirectory);

        if ($result->exitCode !== 0) {
            throw new TransportException(
                "{$this->command[0]} exited with code {$result->exitCode}: " . mb_substr(trim($result->errorOutput), 0, 500),
                $result->exitCode,
            );
        }

        return $result->output;
    }
}
