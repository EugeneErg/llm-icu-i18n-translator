<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Translation;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceMessage;
use EugeneErg\IcuI18nTranslator\Plural\PluralRules;
use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use Locale;

use function array_slice;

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
     * The names of one message that go to the model: a "Save" of a hundred forms is a button by the first few.
     */
    private const MAX_KEYS = 5;

    private const MESSAGE_RULES = <<<'EOD'
        You translate user interface messages of a software product, written in ICU MessageFormat.
        Rules:
        - Translate the meaning naturally, as a native speaker would write it in an interface; keep it about as short as the original.
        - Translate only the text. Keep every argument ({name}, {count, number}, {d, date, short}) and every keyword (plural, select, selectordinal, offset, number, date, time) exactly as written; never translate, rename, add or remove arguments.
        - select: keep the same selector and the same branch keys; translate the text of each branch.
        - plural and selectordinal: use the categories of the target language listed below. Add the ones it needs, drop the ones it does not have, always keep "other", keep explicit branches like =0 as they are, and keep # where the number is shown.
        - Agree the words with the number and the gender each branch stands for; you may move arguments and # where the grammar requires.
        - Keep ICU quoting as in the original: '' is one apostrophe, a quoted '{' is a literal brace. Keep HTML or other markup, line breaks and punctuation style.
        - Do not add explanations, quotes or notes. Answer with each message translated whole, under the same id.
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

    public static function messagesSchema(): JsonSchema
    {
        return new JsonSchema('messages', [
            'type' => 'object',
            'properties' => [
                'translations' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['id' => ['type' => 'string'], 'message' => ['type' => 'string']],
                        'required' => ['id', 'message'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['translations'],
            'additionalProperties' => false,
        ]);
    }

    /**
     * The plural categories of a language with sample numbers, as the model should use them.
     *
     * @param 'plural'|'selectordinal' $type
     */
    public static function categories(string $locale, string $type = 'plural'): string
    {
        $samples = (new PluralRules())->samples($locale, $type);
        $categories = [];

        foreach (PluralRules::CATEGORIES as $category) { // in the CLDR order
            if (isset($samples[$category])) {
                $categories[] = $category . ' (' . implode(', ', $samples[$category]) . ')';
            }
        }

        return implode(', ', $categories);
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
     * @param array<int, string> $rejected id => why its last translation was not taken: the model sees its mistake
     */
    public function batch(array $texts, string $fromLocale, string $toLocale, string|null $context, array $rejected = []): Prompt
    {
        $items = [];

        foreach ($texts as $id => $text) {
            $items[] = ['id' => $id, 'text' => $text] + (isset($rejected[$id]) ? ['rejected' => $rejected[$id]] : []);
        }

        return new Prompt(
            $this->system('Translate every text from ' . self::language($fromLocale) . ' into ' . self::language($toLocale) . '.', $context),
            'Translate these texts and answer with the translation of each, under the same id.'
            . ($rejected === [] ? '' : ' A text with "rejected" was translated before, and that translation was not taken for the '
                . 'reason given: translate it again without that mistake, every placeholder written exactly as in the text.')
            . "\n" . self::json(['texts' => $items]),
        );
    }

    /**
     * @param array<string, SourceMessage> $messages id => message
     */
    public function messages(array $messages, string $fromLocale, string $toLocale): Prompt
    {
        $items = [];
        $ordinal = false;

        foreach ($messages as $id => $message) {
            $item = ['id' => $id, 'message' => $message->message];

            if ($message->context !== null && $message->context !== '') {
                $item['context'] = $message->context;
            }

            if ($message->note !== null && $message->note !== '') {
                $item['note'] = $message->note;
            }

            if ($message->keys !== []) {
                $item['keys'] = array_slice($message->keys, 0, self::MAX_KEYS);
            }

            $items[] = $item;
            $ordinal = $ordinal || str_contains($message->message, 'selectordinal');
        }

        $language = self::language($toLocale);
        $task = 'Translate every message from ' . self::language($fromLocale) . ' into ' . $language . ".\n\n" . self::MESSAGE_RULES
            . "\n\nPlural categories of {$language}, with numbers that fall into each: " . self::categories($toLocale) . '.';

        if ($ordinal) {
            $task .= "\nOrdinal (selectordinal) categories of {$language}: " . self::categories($toLocale, 'selectordinal') . '.';
        }

        return new Prompt(
            $this->withInstructions($task),
            "Translate these messages (context says where a message is used, note is what its author explains to a translator, keys are its names in the program: hints of what a short or ambiguous text is, never to be translated or repeated; with several keys give one translation that fits them all) and answer with each translated whole, under the same id:\n"
            . self::json(['messages' => $items]),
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

        return $this->withInstructions($system);
    }

    private function withInstructions(string $system): string
    {
        return $this->instructions === '' ? $system : $system . "\n\nAdditional instructions:\n" . $this->instructions;
    }
}
