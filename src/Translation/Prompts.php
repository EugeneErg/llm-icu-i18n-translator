<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Translation;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceMessage;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceText;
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
        - Agree the words with the number beside them: in Russian 21 товар, 2 товара, 5 товаров.
        - Keep HTML or other markup, line breaks and punctuation style.
        - Do not add explanations, quotes or notes. A text that needs no translation (a name, a code) is returned unchanged.
        EOD;

    /**
     * The names of one message that go to the model: a "Save" of a hundred forms is a button by the first few.
     */
    private const MAX_KEYS = 5;

    private const HINTS = 'context says where a text is used, note is what its author explains to a translator, keys are its names in the program: hints of what a short or ambiguous text is, never to be translated or repeated; with several keys give one translation that fits them all; terms are words of the text with the translation the project wants for them: use it, in the case, number and gender the sentence needs; names are never translated, transliterated or inflected';

    private const MESSAGE_RULES = <<<'EOD'
        You translate user interface messages of a software product, written in ICU MessageFormat.
        Rules:
        - Translate the meaning naturally, as a native speaker would write it in an interface; keep it about as short as the original.
        - Translate only the text. Keep every argument ({name}, {count, number}, {d, date, short}) and every keyword (plural, select, selectordinal, offset, number, date, time) exactly as written; never translate, rename, add or remove arguments.
        - select: keep the same selector and the same branch keys; translate the text of each branch.
        - plural and selectordinal: use the categories of the target language listed below. Add the ones it needs, drop the ones it does not have, always keep "other", keep explicit branches like =0 as they are, and keep # where the number is shown. A category with several numbers needs a text true for each of them: English "one {One item} other {# items}" is only 1, Russian "one" is 1, 21, 31, so it is "one {# товар}", not "one {Один товар}"; "Delete this file?" for it is "Удалить # файл?".
        - Agree the words with the number and the gender each branch stands for; you may move arguments and # where the grammar requires.
        - Keep ICU quoting as in the original: '' is one apostrophe, a quoted '{' is a literal brace. Keep HTML or other markup, line breaks and punctuation style.
        - Do not add explanations, quotes or notes. Answer with each message translated whole, under the same id.
        EOD;

    /**
     * @param string $instructions added to the rules: tone, form of address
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
        $categories = [];

        foreach (self::ordered($locale, $type) as $category => $samples) {
            $categories[] = $category . ' (' . implode(', ', $samples) . ')';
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
     * The categories of a language in the CLDR order.
     *
     * @param 'plural'|'selectordinal' $type
     *
     * @return array<string, non-empty-list<float|int>> with sample numbers
     */
    private static function ordered(string $locale, string $type): array
    {
        $samples = (new PluralRules())->samples($locale, $type);
        $result = [];

        foreach (PluralRules::CATEGORIES as $category) {
            if (isset($samples[$category])) {
                $result[$category] = $samples[$category];
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }

    /**
     * What is known of a text, to put beside it.
     *
     * @return array{context?: string, note?: string, keys?: list<string>, terms?: list<array{term: string, translation: string}>, names?: list<string>}
     */
    private static function hints(SourceMessage|SourceText $source): array
    {
        $hints = [];

        if ($source->context !== null && $source->context !== '') {
            $hints['context'] = $source->context;
        }

        if ($source->note !== null && $source->note !== '') {
            $hints['note'] = $source->note;
        }

        if ($source->keys !== []) {
            $hints['keys'] = array_slice($source->keys, 0, self::MAX_KEYS);
        }

        foreach ($source->terms as $term => $translation) {
            $hints['terms'][] = ['term' => (string) $term, 'translation' => $translation];
        }

        // a text has placeholders for them
        if ($source instanceof SourceMessage && $source->names !== []) {
            $hints['names'] = $source->names;
        }

        return $hints;
    }

    /**
     * @param array<int, string> $texts id => text
     * @param array<int, SourceText> $sources id => what the text was made of
     * @param array<int, string> $rejected id => why its last translation was not taken: the model sees its mistake
     */
    public function batch(array $texts, array $sources, string $fromLocale, string $toLocale, array $rejected = []): Prompt
    {
        $items = [];

        foreach ($texts as $id => $text) {
            $items[] = ['id' => $id, 'text' => $text, ...self::hints($sources[$id]), ...(isset($rejected[$id]) ? ['rejected' => $rejected[$id]] : [])];
        }

        return new Prompt(
            $this->system('Translate every text from ' . self::language($fromLocale) . ' into ' . self::language($toLocale) . '.'),
            'Translate these texts (' . self::HINTS . ') and answer with the translation of each, under the same id.'
            . ($rejected === [] ? '' : ' A text with "rejected" was translated before, and that translation was not taken for the '
                . 'reason given: translate it again without that mistake, every placeholder written exactly as in the text.')
            . "\n" . self::json(['texts' => $items]),
        );
    }

    /**
     * @param array<string, SourceMessage> $messages id => message
     * @param array<string, array{translation: string, why: string}> $rejected id => its last translation and what is wrong with it
     */
    public function messages(array $messages, string $fromLocale, string $toLocale, array $rejected = []): Prompt
    {
        $items = [];
        $ordinal = false;

        foreach ($messages as $id => $message) {
            $items[] = ['id' => $id, 'message' => $message->message, ...self::hints($message), ...(isset($rejected[$id]) ? ['rejected' => $rejected[$id]] : [])];
            $ordinal = $ordinal || str_contains($message->message, 'selectordinal');
        }

        $language = self::language($toLocale);
        $task = 'Translate every message from ' . self::language($fromLocale) . ' into ' . $language . ".\n\n" . self::MESSAGE_RULES
            . "\n\nPlural categories of {$language}, with numbers that fall into each: " . self::categories($toLocale)
            . '. Write every plural with all of these branches: ' . implode(', ', array_keys(self::ordered($toLocale, 'plural'))) . '.';

        if ($ordinal) {
            $task .= "\nOrdinal (selectordinal) categories of {$language}: " . self::categories($toLocale, 'selectordinal') . '.';
        }

        return new Prompt(
            $this->withInstructions($task),
            'Translate these messages (' . self::HINTS . ') and answer with each translated whole, under the same id.'
            . ($rejected === [] ? '' : ' A message with "rejected" has its last translation and what is wrong with it: mend that, '
                . 'and keep the other branches in the same words.')
            . "\n" . self::json(['messages' => $items]),
        );
    }

    /**
     * @param string $text of the source, as the model sees it
     */
    public function detect(string $text, SourceText $source, string $toLocale): Prompt
    {
        return new Prompt(
            $this->system('Detect the language of the text and translate it into ' . self::language($toLocale) . '.'),
            'Give the language of this text (' . self::HINTS . ") as a BCP 47 code (for example en, pt-BR, zh-Hant) and its translation:\n"
            . self::json(['text' => $text, ...self::hints($source)]),
        );
    }

    private function system(string $task): string
    {
        return $this->withInstructions($task . "\n\n" . self::RULES);
    }

    private function withInstructions(string $system): string
    {
        return $this->instructions === '' ? $system : $system . "\n\nAdditional instructions:\n" . $this->instructions;
    }
}
