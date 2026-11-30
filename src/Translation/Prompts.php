<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Translation;

use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use Locale;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * What is asked of the model. Texts travel as JSON, so quotes, new lines and
 * markup in them cannot be confused with the instructions.
 */
final readonly class Prompts
{
    private const RULES = <<<'EOD'
        You translate user interface texts of a software product.
        Rules:
        - Translate the meaning naturally, as a native speaker would write it in an interface; keep it about as short as the original.
        - Placeholders like {{0}} are values inserted by the program. Keep every placeholder exactly as written, as many times as in the original; never translate, rename, add or remove them. Move them only where the grammar of the target language requires.
        - Keep HTML or other markup, line breaks and punctuation style.
        - Do not add explanations, quotes or notes. A text that needs no translation (a name, a code) is returned unchanged.
        EOD;

    /**
     * @param string $instructions added to the rules: tone, form of address, a glossary
     */
    public function __construct(private string $instructions = '')
    {
    }

    public static function language(string $locale): string
    {
        $name = Locale::getDisplayName($locale, 'en');

        return $name === false || $name === $locale ? $locale : "{$name} ({$locale})";
    }

    public static function batchSchema(): JsonSchema
    {
        return new JsonSchema('translations', [
            'type' => 'object',
            'properties' => [
                'translations' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['id' => ['type' => 'integer'], 'text' => ['type' => 'string']],
                        'required' => ['id', 'text'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['translations'],
            'additionalProperties' => false,
        ]);
    }

    public static function detectSchema(): JsonSchema
    {
        return new JsonSchema('detected_translation', [
            'type' => 'object',
            'properties' => ['language' => ['type' => 'string'], 'translation' => ['type' => 'string']],
            'required' => ['language', 'translation'],
            'additionalProperties' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<int, string> $texts id => text
     */
    public function batch(array $texts, string $fromLocale, string $toLocale, string|null $context): Prompt
    {
        $items = [];

        foreach ($texts as $id => $text) {
            $items[] = ['id' => $id, 'text' => $text];
        }

        return new Prompt(
            $this->system('Translate every text from ' . self::language($fromLocale) . ' into ' . self::language($toLocale) . '.', $context),
            "Translate these texts and answer with the translation of each, under the same id:\n" . self::json(['texts' => $items]),
        );
    }

    public function detect(string $text, string $toLocale, string|null $context): Prompt
    {
        return new Prompt(
            $this->system('Detect the language of the text and translate it into ' . self::language($toLocale) . '.', $context),
            "Give the language of this text as a BCP 47 code (for example en, pt-BR, zh-Hant) and its translation:\n"
            . self::json(['text' => $text]),
        );
    }

    private function system(string $task, string|null $context): string
    {
        $system = $task . "\n\n" . self::RULES;

        if ($context !== null && $context !== '') {
            $system .= "\n\nWhere the texts are used: " . $context;
        }

        if ($this->instructions !== '') {
            $system .= "\n\nAdditional instructions:\n" . $this->instructions;
        }

        return $system;
    }
}
