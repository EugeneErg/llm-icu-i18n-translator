<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Completion;

use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;

/**
 * A model that answers with plain text.
 */
interface TextCompletionInterface
{
    /**
     * @throws TransportException the model could not be reached
     */
    public function completeText(Prompt $prompt): string;
}
