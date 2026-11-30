<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Process;

final readonly class ProcessResult
{
    public function __construct(
        public int $exitCode,
        public string $output,
        public string $errorOutput,
    ) {
    }
}
