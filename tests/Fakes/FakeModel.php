<?php

declare(strict_types=1);

namespace Tests\Fakes;

use Closure;
use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Completion\StructuredCompletionInterface;

use const JSON_THROW_ON_ERROR;

/**
 * A model that answers through a closure and remembers what it was asked.
 */
final class FakeModel implements StructuredCompletionInterface
{
    /**
     * @var list<array{prompt: Prompt, schema: JsonSchema}>
     */
    public array $requests = [];

    /**
     * @param Closure(Prompt, JsonSchema): array<mixed> $answer
     */
    public function __construct(private readonly Closure $answer)
    {
    }

    /**
     * A model that upper-cases every text it is given (placeholders survive as they are).
     */
    public static function upperCasing(): self
    {
        return new self(static fn (Prompt $prompt): array => ['translations' => array_map(
            static fn (array $item): array => ['id' => $item['id'], 'text' => self::upper($item['text'])],
            self::texts($prompt),
        )]);
    }

    public static function upper(string $text): string
    {
        return (string) preg_replace_callback(
            '/\\{\\{\\d+\\}\\}|[^{]+|\\{/u',
            static fn (array $match): string => str_starts_with($match[0], '{{') ? $match[0] : mb_strtoupper($match[0]),
            $text,
        );
    }

    /**
     * The texts of a batch prompt.
     *
     * @return list<array{id: int, text: string, context?: string, note?: string, keys?: list<string>, terms?: list<array{term: string, translation: string}>, rejected?: string}>
     */
    public static function texts(Prompt $prompt): array
    {
        /** @var array{texts: list<array{id: int, text: string, context?: string, note?: string, keys?: list<string>, terms?: list<array{term: string, translation: string}>, rejected?: string}>} $data */
        $data = json_decode(substr($prompt->user, (int) strpos($prompt->user, '{')), true, flags: JSON_THROW_ON_ERROR);

        return $data['texts'];
    }

    public function completeJson(Prompt $prompt, JsonSchema $schema): array
    {
        $this->requests[] = ['prompt' => $prompt, 'schema' => $schema];

        return ($this->answer)($prompt, $schema);
    }
}
