<?php

declare(strict_types=1);

namespace Tests;

use Closure;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceText;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationRequest;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationResult;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;
use EugeneErg\IcuI18nTranslator\ValueObjects\Translated;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\UntranslatableTextException;
use EugeneErg\LlmIcuI18nTranslator\LlmTranslator;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeModel;

use function count;

/**
 * @internal
 */
final class LlmTranslatorTest extends TestCase
{
    /**
     * @param list<list<string|Variable>> $patterns
     */
    private static function request(array $patterns, string|null $fromLocale = 'en', string $toLocale = 'ru', string|null $context = null): TranslationRequest
    {
        return new TranslationRequest(
            array_map(static fn (array $pattern): SourceText => new SourceText($pattern, $context), $patterns),
            $toLocale,
            $fromLocale,
        );
    }

    /**
     * @return array<int, list<string|Variable>>
     */
    private static function patterns(TranslationResult $result): array
    {
        return array_map(static fn (Translated $translated): array => $translated->pattern, $result->translated);
    }

    #[Test]
    public function batchIsOneRequestInTheOriginalOrder(): void
    {
        $model = FakeModel::upperCasing();
        $translator = new LlmTranslator($model);

        $result = $translator->translate(self::request([['Hello'], [new Variable(0), ' items'], ['Bye, ', new Variable(1), '!']]));

        $this->assertEquals([['HELLO'], [new Variable(0), ' ITEMS'], ['BYE, ', new Variable(1), '!']], self::patterns($result));
        $this->assertSame([], $result->failures);
        $this->assertCount(1, $model->requests);
        $this->assertSame('translations', $model->requests[0]['schema']->name);
    }

    #[Test]
    public function whatIsKnownOfATextGoesWithIt(): void
    {
        $model = FakeModel::upperCasing();

        (new LlmTranslator($model))->translate(new TranslationRequest([
            new SourceText(['Open'], 'state of an order', 'Shown in the list', ['status.open']),
            new SourceText(['Open'], '', '', ['a', 'b', 'c', 'd', 'e', 'f']),
        ], 'ru', 'en'));

        $this->assertSame([
            ['id' => 0, 'text' => 'Open', 'context' => 'state of an order', 'note' => 'Shown in the list', 'keys' => ['status.open']],
            ['id' => 1, 'text' => 'Open', 'keys' => ['a', 'b', 'c', 'd', 'e']],
        ], FakeModel::texts($model->requests[0]['prompt']));
        $this->assertStringContainsString('context says where a text is used', $model->requests[0]['prompt']->user);
    }

    #[Test]
    public function theTermsOfATextGoWithIt(): void
    {
        $model = FakeModel::upperCasing();

        (new LlmTranslator($model))->translate(new TranslationRequest([new SourceText(['Checkout 404'], terms: ['checkout' => 'оформление заказа', 404 => 'не найдено'])], 'ru', 'en'));

        $this->assertSame([
            ['id' => 0, 'text' => 'Checkout 404', 'terms' => [
                ['term' => 'checkout', 'translation' => 'оформление заказа'],
                ['term' => '404', 'translation' => 'не найдено'],
            ]],
        ], FakeModel::texts($model->requests[0]['prompt']));
        $this->assertStringContainsString('in the case, number and gender the sentence needs', $model->requests[0]['prompt']->user);
    }

    #[Test]
    public function textsWithoutWordsDoNotGoToTheModel(): void
    {
        $model = FakeModel::upperCasing();

        $result = (new LlmTranslator($model))->translate(self::request([[new Variable(0), ' %'], ['ok']]));

        $this->assertEquals([1 => ['OK'], 0 => [new Variable(0), ' %']], self::patterns($result));
        $this->assertSame([['id' => 1, 'text' => 'ok']], FakeModel::texts($model->requests[0]['prompt']));
    }

    #[Test]
    public function nothingToTranslateMeansNoRequest(): void
    {
        $model = FakeModel::upperCasing();

        $this->assertSame([['42']], self::patterns((new LlmTranslator($model))->translate(self::request([['42']]))));
        $this->assertSame([], $model->requests);
    }

    #[Test]
    public function aBadItemIsAskedAgainOnItsOwn(): void
    {
        $model = new FakeModel(static function (Prompt $prompt): array {
            $texts = FakeModel::texts($prompt);

            if (count($texts) === 1) {
                return ['translations' => [['id' => $texts[0]['id'], 'text' => 'fixed {{0}}']]];
            }

            return ['translations' => [
                ['id' => 0, 'text' => 'ПРИВЕТ'],
                ['id' => 1, 'text' => 'lost the placeholder'],
                ['id' => 2, 'text' => 'twice {{0}}'],
                ['id' => 2, 'text' => 'twice again {{0}}'],
                ['id' => 9, 'text' => 'unknown id'],
                'not an item',
                ['id' => '0', 'text' => 'id is a string'],
            ]];
        });

        $result = (new LlmTranslator($model))->translate(self::request(
            [['hello'], [new Variable(0), ' lost'], [new Variable(0), ' twice'], [new Variable(0), ' missing']],
        ));

        $this->assertEquals([['ПРИВЕТ'], ['fixed ', new Variable(0)], ['fixed ', new Variable(0)], ['fixed ', new Variable(0)]], self::patterns($result));
        $this->assertCount(4, $model->requests, 'the batch, then the lost, duplicated and missing texts one by one');
    }

    #[Test]
    public function anUnreadableBatchIsAskedTextByText(): void
    {
        $model = new FakeModel(static function (Prompt $prompt): array {
            $texts = FakeModel::texts($prompt);

            if (count($texts) > 1) {
                throw new InvalidResponseException('not JSON');
            }

            return ['translations' => [['id' => $texts[0]['id'], 'text' => FakeModel::upper($texts[0]['text'])]]];
        });

        $this->assertSame([['A'], ['B']], self::patterns((new LlmTranslator($model))->translate(self::request([['a'], ['b']]))));
        $this->assertCount(3, $model->requests);
    }

    #[Test]
    public function aTextThatFailsOnItsOwnIsLeftToTheNextProvider(): void
    {
        $model = new FakeModel(static fn (Prompt $prompt): array => ['translations' => count(FakeModel::texts($prompt)) > 1
            ? [['id' => 0, 'text' => 'A']]
            : []]);

        $result = (new LlmTranslator($model))->translate(self::request([['a'], ['b']]));

        $this->assertSame([0 => ['A']], self::patterns($result));
        $this->assertSame([1], array_keys($result->failures));
        $this->assertInstanceOf(InvalidResponseException::class, $result->failures[1]);
        $this->assertSame('The model gave no valid translation of "b": the answer has no translation under its id 1. The answer: "{"translations":[]}"', $result->failures[1]->getMessage());
        $this->assertCount(2, $model->requests, 'asked again once only');
    }

    /**
     * @param Closure(Prompt): array<mixed> $answer
     */
    #[DataProvider('provideTheFailureSaysWhyTheAnswerWasNotTakenCases')]
    #[Test]
    public function theFailureSaysWhyTheAnswerWasNotTaken(Closure $answer, string $message): void
    {
        $result = (new LlmTranslator(new FakeModel($answer)))->translate(self::request([['Hello, ', new Variable(0)]]));

        $this->assertSame([], $result->translated);
        $this->assertStringContainsString($message, $result->failures[0]->getMessage());
    }

    /**
     * @return iterable<string, array{Closure(Prompt): array<mixed>, string}>
     */
    public static function provideTheFailureSaysWhyTheAnswerWasNotTakenCases(): iterable
    {
        yield 'a changed placeholder' => [
            static fn (Prompt $prompt): array => ['translations' => [['id' => 0, 'text' => 'Привет, {0}']]],
            'The model gave no valid translation of "Hello, {{0}}": The placeholders of "Hello, {{0}}" were changed in "Привет, {0}".',
        ];

        yield 'two translations' => [
            static fn (Prompt $prompt): array => ['translations' => [['id' => 0, 'text' => 'Привет, {{0}}'], ['id' => 0, 'text' => 'Здравствуй, {{0}}']]],
            'The model gave no valid translation of "Hello, {{0}}": the answer has two translations of it.',
        ];

        yield 'no answer at all' => [
            static fn (Prompt $prompt): array => throw new InvalidResponseException('The answer is not what was asked: it has no JSON object. The answer: "Sorry"'),
            'The model gave no valid translation of "Hello, {{0}}": The answer is not what was asked: it has no JSON object. The answer: "Sorry"',
        ];
    }

    #[Test]
    public function aTextIsAskedAgainWithWhyItsTranslationWasNotTaken(): void
    {
        $model = new FakeModel(static function (Prompt $prompt): array {
            $text = FakeModel::texts($prompt)[0];

            // the first answer breaks the placeholder, the second, shown the mistake, does not
            return ['translations' => [['id' => 0, 'text' => isset($text['rejected']) ? 'Привет, {{0}}' : 'Привет, {{0}']]];
        });

        $this->assertEquals([['Привет, ', new Variable(0)]], self::patterns((new LlmTranslator($model))->translate(self::request([['Hello, ', new Variable(0)]]))));
        $this->assertCount(2, $model->requests);
        $this->assertSame(
            [['id' => 0, 'text' => 'Hello, {{0}}', 'rejected' => 'The placeholders of "Hello, {{0}}" were changed in "Привет, {{0}".']],
            FakeModel::texts($model->requests[1]['prompt']),
        );
        $this->assertStringContainsString('translate it again without that mistake', $model->requests[1]['prompt']->user);
    }

    #[Test]
    public function transportFailuresAreNotRetriedByTheTranslator(): void
    {
        $model = new FakeModel(static fn (): array => throw new TransportException('down'));

        $this->expectException(TransportException::class);

        (new LlmTranslator($model))->translate(self::request([['a'], ['42']]));
    }

    #[Test]
    public function whatIsTranslatedBeforeTheQuotaEndsIsKept(): void
    {
        $model = new FakeModel(static fn (Prompt $prompt): array => match (FakeModel::texts($prompt)[0]['text']) {
            'a' => ['translations' => [['id' => 0, 'text' => 'A']]],
            default => throw new TransportException('quota'),
        });

        $result = (new LlmTranslator($model, maxBatchTexts: 1))->translate(self::request([['a'], ['b'], ['c']]));

        $this->assertSame([['A']], self::patterns($result));
        $this->assertSame([1 => 'quota', 2 => 'quota'], array_map(static fn (Exception $failure): string => $failure->getMessage(), $result->failures));
        $this->assertCount(2, $model->requests, 'the last text is not worth asking');
    }

    #[Test]
    public function theQuotaMayEndOnTheSecondTry(): void
    {
        $answer = static fn (string|null $first): FakeModel => new FakeModel(static fn (Prompt $prompt): array => match (true) {
            isset(FakeModel::texts($prompt)[0]['rejected']) => throw new TransportException('quota'),
            $first === null => [],
            default => ['translations' => [['id' => 0, 'text' => $first]]],
        });

        $result = (new LlmTranslator($answer('A')))->translate(self::request([['a'], ['b'], ['c']]));
        $this->assertSame([['A']], self::patterns($result));
        $this->assertSame([1, 2], array_keys($result->failures));

        $this->expectException(TransportException::class);
        (new LlmTranslator($answer(null)))->translate(self::request([['a'], ['b']]));
    }

    #[Test]
    public function placeholderLikeTextIsRefusedBeforeAnyRequest(): void
    {
        $model = FakeModel::upperCasing();

        $result = (new LlmTranslator($model))->translate(self::request([['Type {{1}}'], ['ok']]));

        $this->assertSame([1 => ['OK']], self::patterns($result));
        $this->assertInstanceOf(UntranslatableTextException::class, $result->failures[0]);
        $this->assertCount(1, $model->requests);
    }

    #[Test]
    public function batchesAreSplitByCountAndLength(): void
    {
        $model = FakeModel::upperCasing();
        $patterns = [['aaaa'], ['bbbb'], ['cccc'], ['dddddddddd'], ['e']];

        $result = (new LlmTranslator($model, maxBatchTexts: 2, maxBatchCharacters: 10))->translate(self::request($patterns));

        $this->assertSame([['AAAA'], ['BBBB'], ['CCCC'], ['DDDDDDDDDD'], ['E']], self::patterns($result));
        $this->assertSame(
            [[0, 1], [2], [3], [4]],
            array_map(static fn (array $request): array => array_column(FakeModel::texts($request['prompt']), 'id'), $model->requests),
        );
    }

    #[Test]
    public function detectedLanguageIsAnIcuLocale(): void
    {
        $model = new FakeModel(static fn (): array => ['language' => ' pt-BR ', 'translation' => 'Hello {{0}}']);

        $translated = (new LlmTranslator($model))->translate(self::request([['Olá ', new Variable(0)]], null, 'en', 'greeting'))->translated[0];

        $this->assertSame('pt_BR', $translated->locale);
        $this->assertEquals(['Hello ', new Variable(0)], $translated->pattern);
        $this->assertSame('detected_translation', $model->requests[0]['schema']->name);
        $this->assertStringContainsString('greeting', $model->requests[0]['prompt']->user);
    }

    #[Test]
    public function anUnknownLanguageIsNone(): void
    {
        foreach (['Portuguese', '', null] as $language) {
            $model = new FakeModel(static fn (): array => ['language' => $language, 'translation' => 'Hello']);

            $this->assertSame('', (string) (new LlmTranslator($model))->translate(self::request([['Olá']], null, 'en'))->translated[0]->locale);
        }
    }

    #[Test]
    public function detectionWithoutWordsAsksNothing(): void
    {
        $model = FakeModel::upperCasing();

        $result = (new LlmTranslator($model))->translate(self::request([[new Variable(0), '!']], null, 'en'));

        $this->assertEquals([new Translated([new Variable(0), '!'])], $result->translated);
        $this->assertSame([], $model->requests);
    }

    #[Test]
    public function theLanguageOfEveryTextIsDetectedOnItsOwn(): void
    {
        $model = new FakeModel(static fn (Prompt $prompt): array => match (true) {
            str_contains($prompt->user, 'Olá') => ['language' => 'pt', 'translation' => 'Hello'],
            str_contains($prompt->user, 'Hola') => ['language' => 'es', 'translation' => 'Hello'],
            default => ['language' => 'pt'],
        });

        $result = (new LlmTranslator($model))->translate(self::request([['Olá'], ['Hola'], ['Oi']], null, 'en'));

        $this->assertEquals([new Translated(['Hello'], 'pt'), new Translated(['Hello'], 'es')], $result->translated);
        $this->assertSame('The answer has no translation.', $result->failures[2]->getMessage());
    }

    #[Test]
    public function anyRealLanguageCanBeTranslatedByDefault(): void
    {
        $translator = new LlmTranslator(FakeModel::upperCasing());

        $this->assertTrue($translator->canTranslate('ru_RU', 'en'));
        $this->assertTrue($translator->canTranslate('zh-Hant-TW'));
        $this->assertFalse($translator->canTranslate(''));
        $this->assertFalse($translator->canTranslate('ru', '12'));
    }

    #[Test]
    public function aListOfLanguagesLimitsBothDirections(): void
    {
        $translator = new LlmTranslator(FakeModel::upperCasing(), ['en_US', 'RU', 'ru-RU']);

        $this->assertTrue($translator->canTranslate('ru', 'en_GB'));
        $this->assertFalse($translator->canTranslate('de', 'en'));
        $this->assertFalse($translator->canTranslate('ru', 'de'));
    }

    #[Test]
    public function languageIsThePrimarySubtag(): void
    {
        $this->assertSame('pt', LlmTranslator::language('pt-BR'));
        $this->assertSame('zh', LlmTranslator::language('zh_Hant_TW'));
        $this->assertSame('en', LlmTranslator::language('EN'));
    }
}
