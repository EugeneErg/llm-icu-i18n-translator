<?php

declare(strict_types=1);

namespace Tests\Fakes;

use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Completion\TextCompletionInterface;

final class FakeTextModel implements TextCompletionInterface
{
    public Prompt|null $prompt = null;

    public function __construct(private readonly string $answer)
    {
    }

    public function completeText(Prompt $prompt): string
    {
        $this->prompt = $prompt;

        return $this->answer;
    }
}
