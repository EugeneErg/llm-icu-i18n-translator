<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Process;

use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;

interface ProcessRunnerInterface
{
    /**
     * @param non-empty-list<string> $command the program and its arguments, run without a shell
     * @param string|null $workingDirectory where to run it; null is the current directory
     *
     * @throws TransportException the program could not be started or ran out of time
     */
    public function run(array $command, string $input, float $timeoutSeconds, string|null $workingDirectory = null): ProcessResult;
}
