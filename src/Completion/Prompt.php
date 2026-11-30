<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Completion;

/**
 * What the model is asked: standing instructions and the task itself.
 */
final readonly class Prompt
{
    public function __construct(
        public string $system,
        public string $user,
    ) {
    }

    /**
     * One text for transports that have no separate system message (command-line tools).
     */
    public function toText(): string
    {
        return $this->system === '' ? $this->user : $this->system . "\n\n" . $this->user;
    }
}
