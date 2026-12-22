<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Translation;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceMessage;
use EugeneErg\IcuI18nTranslator\Plural\PluralRules;
use EugeneErg\IcuI18nTranslator\Plural\SampledVariant;
use EugeneErg\IcuI18nTranslator\Plural\SlotKey;
use EugeneErg\IcuI18nTranslator\Plural\WiderForms;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Plural;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\ICUMessageFormatParser\Parser;
use Throwable;

use function array_filter;
use function array_key_exists;
use function implode;
use function is_int;
use function str_contains;

/**
 * What a model has to mend in its translation of a whole message.
 *
 * These are the mistakes the translator does not take, or patches with a text translated apart from the message: said
 * to the model with the message, it mends them itself, in the same words as the rest.
 *
 * @internal
 */
final readonly class MessageCheck
{
    /**
     * A category of larger numbers only (French "many" is a million) is not worth a request.
     */
    private const COMMON = 1000;

    public function __construct(
        private Parser $parser = new Parser(),
        private WiderForms $widerForms = new WiderForms(),
        private PluralRules $rules = new PluralRules(),
    ) {
    }

    /**
     * @return string|null null when nothing is wrong
     */
    public function mistake(SourceMessage $source, string $translation, string $from, string $to): string|null
    {
        $lost = array_filter($source->names, static fn (string $name): bool => !str_contains($translation, $name));

        if ($lost !== []) {
            return 'these names must stay as they are written: ' . implode(', ', $lost) . '.';
        }

        try {
            $message = $this->parser->parse($source->message);
            $translated = $this->parser->parse($translation);
        } catch (Throwable) {
            return null; // PHP formats it: the translator, which parses it too, is to decide
        }

        return $this->missing($translated, $to) ?? $this->numberless($message, $translated, $from, $to);
    }

    /**
     * Plural branches of the language that the translation has not.
     */
    private function missing(Types $translated, string $to): string|null
    {
        foreach ($translated->getSelectors() as $plural) {
            if (!$plural instanceof Plural) {
                continue;
            }

            $options = $plural->getOptions();
            $missing = [];

            foreach ($this->rules->samples($to) as $category => $samples) {
                $common = array_filter($samples, static fn (float|int $sample): bool => is_int($sample) && $sample <= self::COMMON);

                if ($common !== [] && !array_key_exists($category, $options)) {
                    $missing[] = $category . ' (' . implode(', ', $common) . ')';
                }
            }

            if ($missing !== []) {
                return "the plural over {$plural->value} has no branch for " . implode(', ', $missing) . '.';
            }
        }

        return null;
    }

    /**
     * A branch written for one number, as in the original, that has more numbers in the language.
     */
    private function numberless(Types $message, Types $translated, string $from, string $to): string|null
    {
        $cases = $this->parser->typesToCases($message);

        foreach ($this->widerForms->of($cases, $from, $to) as $form) {
            foreach (SlotKey::parts($form) as [$type, $variable, $category]) {
                foreach ($translated->getAllVariants() as $variant) {
                    if (($variant->cases[$type][$variable] ?? null) === $category && !SampledVariant::showsNumber($variant->types, $variable)) {
                        $numbers = implode(', ', $this->rules->samples($to, $type === 'selectordinal' ? 'selectordinal' : 'plural')[$category] ?? []);
                        $text = SampledVariant::of($cases->types[SlotKey::base($form)], $form, $to)?->types;

                        // the text itself: told only that the number is missing, a model puts it into what it wrote
                        // ("Tomorrow is the last day 21")
                        return "the branch \"{$category}\" of {$variable} is shown for {$numbers} and more, and its text is for one alone. "
                            . "Do not translate the original's \"{$category}\" for it, nor add a number to it: translate this instead, \"{$text}\", "
                            . 'the verb and the words agreed with that number, and write # for the number.';
                    }
                }
            }
        }

        return null;
    }
}
