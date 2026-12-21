<?php

declare(strict_types=1);

namespace Tests;

use Closure;
use EugeneErg\IcuI18nTranslator\BatchTranslatorInterface;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;
use EugeneErg\IcuI18nTranslator\Exceptions\PartialBatchException;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\UntranslatableTextException;
use EugeneErg\LlmIcuI18nTranslator\LlmTranslator;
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
    #[Test]
    public function batchIsOneRequestInTheOriginalOrder(): void
    {
        $model = FakeModel::upperCasing();
        $translator = new LlmTranslator($model);

        $result = $translator->translateBatch([['Hello'], [new Variable(0), ' items'], ['Bye, ', new Variable(1), '!']], 'en', 'ru', 'cart');

        $this->assertEquals([['HELLO'], [new Variable(0), ' ITEMS'], ['BYE, ', new Variable(1), '!']], $result);
        $this->assertCount(1, $model->requests);
        $this->assertStringContainsString('Where the texts are used: cart', $model->requests[0]['prompt']->system);
        $this->assertSame('translations', $model->requests[0]['schema']->name);
    }

    #[Test]
    public function itIsABatchProvider(): void
    {
        $this->assertContains(BatchTranslatorInterface::class, class_implements(LlmTranslator::class));
    }

    #[Test]
    public function textsWithoutWordsDoNotGoToTheModel(): void
    {
        $model = FakeModel::upperCasing();

        $result = (new LlmTranslator($model))->translateBatch([[new Variable(0), ' %'], ['ok']], 'en', 'ru');

        $this->assertEquals([[new Variable(0), ' %'], ['OK']], $result);
        $this->assertSame([['id' => 1, 'text' => 'ok']], FakeModel::texts($model->requests[0]['prompt']));
    }

    #[Test]
    public function nothingToTranslateMeansNoRequest(): void
    {
        $model = FakeModel::upperCasing();

        $this->assertSame([['42']], (new LlmTranslator($model))->translateBatch([['42']], 'en', 'ru'));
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

        $result = (new LlmTranslator($model))->translateBatch(
            [['hello'], [new Variable(0), ' lost'], [new Variable(0), ' twice'], [new Variable(0), ' missing']],
            'en',
            'ru',
        );

        $this->assertEquals([['ПРИВЕТ'], ['fixed ', new Variable(0)], ['fixed ', new Variable(0)], ['fixed ', new Variable(0)]], $result);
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

        $this->assertSame([['A'], ['B']], (new LlmTranslator($model))->translateBatch([['a'], ['b']], 'en', 'ru'));
        $this->assertCount(3, $model->requests);
    }

    #[Test]
    public function aTextThatFailsOnItsOwnIsLeftToTheNextProvider(): void
    {
        $model = new FakeModel(static fn (Prompt $prompt): array => ['translations' => count(FakeModel::texts($prompt)) > 1
            ? [['id' => 0, 'text' => 'A']]
            : []]);

        try {
            (new LlmTranslator($model))->translateBatch([['a'], ['b']], 'en', 'ru');
            self::fail('expected an exception');
        } catch (PartialBatchException $partial) {
            $this->assertSame([0 => ['A']], $partial->translated);
            $this->assertSame('The model gave no valid translation of "b": the answer has no translation under its id 1. The answer: "{"translations":[]}"', $partial->getMessage());
        }
    }

    /**
     * @param Closure(Prompt): array<mixed> $answer
     */
    #[DataProvider('provideTheFailureSaysWhyTheAnswerWasNotTakenCases')]
    #[Test]
    public function theFailureSaysWhyTheAnswerWasNotTaken(Closure $answer, string $message): void
    {
        $this->expectException(InvalidResponseException::class);
        $this->expectExceptionMessage($message);

        (new LlmTranslator(new FakeModel($answer)))->translate(['Hello, ', new Variable(0)], 'en', 'ru');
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

        $this->assertEquals(['Привет, ', new Variable(0)], (new LlmTranslator($model))->translate(['Hello, ', new Variable(0)], 'en', 'ru'));
        $this->assertCount(2, $model->requests);
        $this->assertSame(
            [['id' => 0, 'text' => 'Hello, {{0}}', 'rejected' => 'The placeholders of "Hello, {{0}}" were changed in "Привет, {{0}".']],
            FakeModel::texts($model->requests[1]['prompt']),
        );
        $this->assertStringContainsString('translate it again without that mistake', $model->requests[1]['prompt']->user);
    }

    #[Test]
    public function aSingleTextIsAskedAgainOnceOnly(): void
    {
        $model = new FakeModel(static fn (): array => ['nonsense' => true]);

        try {
            (new LlmTranslator($model))->translate(['hello'], 'en', 'ru');
            self::fail('expected an exception');
        } catch (InvalidResponseException) {
            $this->assertCount(2, $model->requests);
        }
    }

    #[Test]
    public function theTextsItTranslatedAreKeptWhenOthersFail(): void
    {
        $model = new FakeModel(static fn (Prompt $prompt): array => ['translations' => array_map(
            static fn (array $text): array => ['id' => $text['id'], 'text' => $text['text'] === 'b' ? '' : mb_strtoupper($text['text'])],
            FakeModel::texts($prompt),
        )]);

        try {
            (new LlmTranslator($model))->translateBatch([['a'], ['b'], ['c']], 'en', 'ru');
            self::fail('expected an exception');
        } catch (PartialBatchException $partial) {
            $this->assertSame([0 => ['A'], 2 => ['C']], $partial->translated);
            $this->assertInstanceOf(InvalidResponseException::class, $partial->getPrevious());
            $this->assertStringContainsString('no valid translation of "b"', $partial->getMessage());
        }
    }

    #[Test]
    public function transportFailuresAreNotRetriedByTheTranslator(): void
    {
        $model = new FakeModel(static fn (): array => throw new TransportException('down'));

        $this->expectException(TransportException::class);

        (new LlmTranslator($model))->translateBatch([['a'], ['b']], 'en', 'ru');
    }

    #[Test]
    public function placeholderLikeTextIsRefusedBeforeAnyRequest(): void
    {
        $model = FakeModel::upperCasing();

        try {
            (new LlmTranslator($model))->translate(['Type {{1}}'], 'en', 'ru');
            self::fail('expected an exception');
        } catch (UntranslatableTextException) {
            $this->assertSame([], $model->requests);
        }
    }

    #[Test]
    public function batchesAreSplitByCountAndLength(): void
    {
        $model = FakeModel::upperCasing();
        $patterns = [['aaaa'], ['bbbb'], ['cccc'], ['dddddddddd'], ['e']];

        $result = (new LlmTranslator($model, maxBatchTexts: 2, maxBatchCharacters: 10))->translateBatch($patterns, 'en', 'ru');

        $this->assertSame([['AAAA'], ['BBBB'], ['CCCC'], ['DDDDDDDDDD'], ['E']], $result);
        $this->assertSame(
            [[0, 1], [2], [3], [4]],
            array_map(static fn (array $request): array => array_column(FakeModel::texts($request['prompt']), 'id'), $model->requests),
        );
    }

    #[Test]
    public function translateIsABatchOfOne(): void
    {
        $this->assertEquals(['HI ', new Variable(0)], (new LlmTranslator(FakeModel::upperCasing()))->translate(['hi ', new Variable(0)], 'en', 'ru'));
    }

    #[Test]
    public function detectedLanguageIsAnIcuLocale(): void
    {
        $model = new FakeModel(static fn (): array => ['language' => ' pt-BR ', 'translation' => 'Hello {{0}}']);

        $translated = (new LlmTranslator($model))->translateWithDetect(['Olá ', new Variable(0)], 'en', 'greeting');

        $this->assertSame('pt_BR', $translated->locale);
        $this->assertEquals(['Hello ', new Variable(0)], $translated->pattern);
        $this->assertSame('detected_translation', $model->requests[0]['schema']->name);
        $this->assertStringContainsString('greeting', $model->requests[0]['prompt']->system);
    }

    #[Test]
    public function anUnknownLanguageIsEmpty(): void
    {
        foreach (['Portuguese', '', null] as $language) {
            $model = new FakeModel(static fn (): array => ['language' => $language, 'translation' => 'Hello']);

            $this->assertSame('', (new LlmTranslator($model))->translateWithDetect(['Olá'], 'en')->locale);
        }
    }

    #[Test]
    public function detectionWithoutWordsAsksNothing(): void
    {
        $model = FakeModel::upperCasing();

        $translated = (new LlmTranslator($model))->translateWithDetect([new Variable(0), '!'], 'en');

        $this->assertSame('', $translated->locale);
        $this->assertEquals([new Variable(0), '!'], $translated->pattern);
        $this->assertSame([], $model->requests);
    }

    #[Test]
    public function detectionWithoutATranslationFails(): void
    {
        $this->expectException(InvalidResponseException::class);

        (new LlmTranslator(new FakeModel(static fn (): array => ['language' => 'pt'])))->translateWithDetect(['Olá'], 'en');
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
