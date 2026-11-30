<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Completion;

use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;

/**
 * A model that answers with a JSON object. The translator works only with this
 * interface; a text-only model becomes one through PromptedJson.
 */
interface StructuredCompletionInterface
{
    /**
     * @return array<mixed> the decoded object; its content is checked by the caller
     *
     * @throws TransportException the model could not be reached
     * @throws InvalidResponseException the answer is not a JSON object
     */
    public function completeJson(Prompt $prompt, JsonSchema $schema): array;
}
