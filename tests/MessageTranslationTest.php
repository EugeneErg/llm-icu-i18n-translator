<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceMessage;
use EugeneErg\IcuI18nTranslator\MessageTranslatorInterface;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\LlmTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeModel;

use function count;

use const JSON_THROW_ON_ERROR;

/**
 * Whole ICU messages: one request per chunk, answers that are not messages asked again once.
 *
 * @internal
 */
final class MessageTranslationTest extends TestCase
{
    private const POSTS = '{count, plural, one {# post} other {# posts}}';

    private const POSTS_RU = '{count, plural, one {# пост} few {# поста} many {# постов} other {# поста}}';

    /**
     * @return list<array{id: string, message: string, context?: string, note?: string, keys?: list<string>, terms?: list<array{term: string, translation: string}>, names?: list<string>, rejected?: array{translation: string, why: string}}>
     */
    private static function messages(Prompt $prompt): array
    {
        /** @var array{messages: list<array{id: string, message: string, context?: string, note?: string, keys?: list<string>, terms?: list<array{term: string, translation: string}>, names?: list<string>, rejected?: array{translation: string, why: string}}>} $data */
        $data = json_decode(substr($prompt->user, (int) strpos($prompt->user, '{"messages"')), true, flags: JSON_THROW_ON_ERROR);

        return $data['messages'];
    }

    /**
     * @param array<string, string> $answers message => translation
     */
    private static function answering(array $answers): FakeModel
    {
        return new FakeModel(static fn (Prompt $prompt): array => ['translations' => array_map(
            static fn (array $item): array => ['id' => $item['id'], 'message' => $answers[$item['message']] ?? $item['message']],
            self::messages($prompt),
        )]);
    }

    #[Test]
    public function itIsAProviderOfMessages(): void
    {
        $this->assertContains(MessageTranslatorInterface::class, class_implements(LlmTranslator::class));
    }

    #[Test]
    public function messagesGoInOneRequestWithTheirContext(): void
    {
        $model = self::answering([self::POSTS => self::POSTS_RU, 'Hello' => 'Привет']);

        $result = (new LlmTranslator($model))->translateMessages(
            ['m1' => new SourceMessage(self::POSTS, 'blog', 'Under a post'), 'm2' => new SourceMessage('Hello', '', '')],
            'en',
            'ru',
        );

        $this->assertSame(['m1' => self::POSTS_RU, 'm2' => 'Привет'], $result);
        $this->assertCount(1, $model->requests);
        $this->assertSame('messages', $model->requests[0]['schema']->name);
        $this->assertSame(
            [['id' => 'm1', 'message' => self::POSTS, 'context' => 'blog', 'note' => 'Under a post'], ['id' => 'm2', 'message' => 'Hello']],
            self::messages($model->requests[0]['prompt']),
        );
        $this->assertStringContainsString('Write every plural with all of these branches: one, few, many, other.', $model->requests[0]['prompt']->system);
        $this->assertStringContainsString('Plural categories of Russian (ru), with numbers that fall into each: one (1, 21, 31', $model->requests[0]['prompt']->system);
        $this->assertStringNotContainsString('Ordinal', $model->requests[0]['prompt']->system);
    }

    #[Test]
    public function ordinalCategoriesAreGivenWhenAMessageNeedsThem(): void
    {
        $model = self::answering([]);

        (new LlmTranslator($model))->translateMessages(['m1' => new SourceMessage('{n, selectordinal, one {#st} other {#th}}')], 'en', 'en_GB');

        $this->assertStringContainsString('Ordinal (selectordinal) categories of English (United Kingdom) (en_GB): one (1, 21', $model->requests[0]['prompt']->system);
    }

    #[Test]
    public function badAnswersAreAskedAgainOnceAndThenLeftOut(): void
    {
        $model = new FakeModel(static function (Prompt $prompt): array {
            $messages = self::messages($prompt);

            if (count($messages) === 2) { // the second request: only what was missing
                return ['translations' => [['id' => 'm2', 'message' => 'Пока'], ['id' => 'm3', 'message' => '{broken']]];
            }

            return ['translations' => [
                ['id' => 'm1', 'message' => 'Привет'],
                ['id' => 'm2', 'message' => '{unclosed'],
                ['id' => 'm3', 'message' => 'дважды'],
                ['id' => 'm3', 'message' => 'дважды снова'],
                ['id' => 'm9', 'message' => 'unknown id'],
                ['id' => 4, 'message' => 'not a string id'],
                'not an object',
            ]];
        });

        $result = (new LlmTranslator($model))->translateMessages(
            ['m1' => new SourceMessage('Hello'), 'm2' => new SourceMessage('Bye'), 'm3' => new SourceMessage('Twice')],
            'en',
            'ru',
        );

        $this->assertSame(['m1' => 'Привет', 'm2' => 'Пока'], $result);
        $this->assertCount(2, $model->requests);
        $this->assertSame(['m2', 'm3'], array_column(self::messages($model->requests[1]['prompt']), 'id'));
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('provideTheModelMendsAMistakeItIsToldOfCases')]
    #[Test]
    public function theModelMendsAMistakeItIsToldOf(string $message, string $first, string $why, string $second, array $names = []): void
    {
        $asked = 0;
        $model = new FakeModel(static function () use (&$asked, $first, $second): array {
            return ['translations' => [['id' => 'm1', 'message' => $asked++ === 0 ? $first : $second], ['id' => 'm2', 'message' => 'Привет']]];
        });

        $result = (new LlmTranslator($model))->translateMessages(['m1' => new SourceMessage($message, names: $names), 'm2' => new SourceMessage('Hello')], 'en', 'ru');

        $this->assertSame(['m1' => $second, 'm2' => 'Привет'], [...['m1' => ''], ...$result]);
        $this->assertCount(2, $model->requests);
        $again = self::messages($model->requests[1]['prompt']);
        $this->assertSame(['m1'], array_column($again, 'id'), 'only what is wrong');
        $this->assertSame([['translation' => $first, 'why' => $why]], array_column($again, 'rejected'));
        $this->assertStringContainsString('mend that', $model->requests[1]['prompt']->user);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4?: list<string>}>
     */
    public static function provideTheModelMendsAMistakeItIsToldOfCases(): iterable
    {
        yield 'a text for one number' => [
            '{n, plural, one {This page} other {# pages}}',
            '{n, plural, one {Эта страница} few {# страницы} many {# страниц} other {# страницы}}',
            'the branch "one" of n is shown for 1, 21, 31, 41, 51 and more, and its text is for one alone. Do not translate the original\'s "one" for it, nor add a number to it: translate this instead, "21 pages", the verb and the words agreed with that number, and write # for the number.',
            '{n, plural, one {# страница} few {# страницы} many {# страниц} other {# страницы}}',
        ];

        yield 'missing branches' => [
            '{n, plural, one {# page} other {# pages}}',
            '{n, plural, one {# страница} other {# страниц}}',
            'the plural over n has no branch for many (0, 5, 6, 7, 8), few (2, 3, 4, 22, 23).',
            '{n, plural, one {# страница} few {# страницы} many {# страниц} other {# страницы}}',
        ];

        yield 'a lost name' => ['Pay with Acme', 'Оплатить через Акме', 'these names must stay as they are written: Acme.', 'Оплатить через Acme', ['Acme']];
    }

    #[Test]
    public function aMistakeThatStaysIsLeftToTheTranslator(): void
    {
        $answer = '{n, plural, one {Эта страница} few {# страницы} many {# страниц} other {# страницы}}';
        $model = self::answering(['{n, plural, one {This page} other {# pages}}' => $answer]);

        $this->assertSame(['m1' => $answer], (new LlmTranslator($model))->translateMessages(['m1' => new SourceMessage('{n, plural, one {This page} other {# pages}}')], 'en', 'ru'));
        $this->assertCount(2, $model->requests);
    }

    #[Test]
    public function whatIsRightIsNotAskedAgain(): void
    {
        foreach ([
            ['de', '{n, plural, one {This page} other {# pages}}', '{n, plural, one {Diese Seite} other {# Seiten}}'],
            ['fr', '{n, plural, one {# page} other {# pages}}', '{n, plural, one {# page} other {# pages}}'],
            ['ru', '{unclosed', 'Не сообщение'],
            ['ru', '{n, selectordinal, one {#st} other {#th}} {g, select, f {her} other {his}}', '#-й {g, select, f {её} other {его}}'],
        ] as [$locale, $message, $answer]) {
            $model = self::answering([$message => $answer]);

            $this->assertSame(['m1' => $answer], (new LlmTranslator($model))->translateMessages(['m1' => new SourceMessage($message)], 'en', $locale));
            $this->assertCount(1, $model->requests, $locale);
        }
    }

    #[Test]
    public function aTranslationWithAMistakeIsKeptWhenTheQuotaEnds(): void
    {
        $asked = 0;
        $answer = '{n, plural, one {# страница} other {# страниц}}';
        $model = new FakeModel(static function () use (&$asked, $answer): array {
            return $asked++ === 0 ? ['translations' => [['id' => 'm1', 'message' => $answer]]] : throw new TransportException('quota');
        });

        $this->assertSame(['m1' => $answer], (new LlmTranslator($model))->translateMessages(['m1' => new SourceMessage('{n, plural, one {# page} other {# pages}}')], 'en', 'ru'));
    }

    #[Test]
    public function answerThatIsNotJsonCountsAsNothing(): void
    {
        $model = new FakeModel(static fn (): array => throw new InvalidResponseException('not JSON'));

        $this->assertSame([], (new LlmTranslator($model))->translateMessages(['m1' => new SourceMessage('Hello')], 'en', 'ru'));
        $this->assertCount(2, $model->requests);
    }

    #[Test]
    public function whatIsTranslatedBeforeTheQuotaEndsIsKept(): void
    {
        $model = new FakeModel(static fn (Prompt $prompt): array => match (self::messages($prompt)[0]['message']) {
            'Hello' => ['translations' => [['id' => 'm1', 'message' => 'Привет']]],
            default => throw new TransportException('quota'),
        });
        $translator = new LlmTranslator($model, maxBatchTexts: 1);

        $this->assertSame(['m1' => 'Привет'], $translator->translateMessages(['m1' => new SourceMessage('Hello'), 'm2' => new SourceMessage('Bye'), 'm3' => new SourceMessage('Thanks')], 'en', 'ru'));
        $this->assertCount(2, $model->requests);

        $this->expectException(TransportException::class);
        $translator->translateMessages(['m2' => new SourceMessage('Bye')], 'en', 'ru');
    }

    #[Test]
    public function emptyAnswerIsNotATranslation(): void
    {
        $model = new FakeModel(static fn (Prompt $prompt): array => ['translations' => [['id' => 'm1', 'message' => ' ']]]);

        $this->assertSame([], (new LlmTranslator($model))->translateMessages(['m1' => new SourceMessage('Hello')], 'en', 'ru'));
    }

    #[Test]
    public function largeSetsAreSplitIntoChunks(): void
    {
        $model = self::answering([]);
        $messages = [];

        for ($i = 1; $i <= 5; ++$i) {
            $messages['m' . $i] = new SourceMessage('Message ' . $i);
        }

        $result = (new LlmTranslator($model, maxBatchTexts: 2))->translateMessages($messages, 'en', 'ru');

        $this->assertCount(5, $result);
        $this->assertSame([2, 2, 1], array_map(static fn (array $request): int => count(self::messages($request['prompt'])), $model->requests));
    }

    #[Test]
    public function nothingToTranslateMeansNoRequest(): void
    {
        $model = self::answering([]);

        $this->assertSame([], (new LlmTranslator($model))->translateMessages([], 'en', 'ru'));
        $this->assertSame([], $model->requests);
    }

    #[Test]
    public function theTermsAndNamesOfAMessageGoWithIt(): void
    {
        $model = new FakeModel(static fn (): array => ['messages' => []]);

        (new LlmTranslator($model))->translateMessages([
            'm1' => new SourceMessage('Acme Pay at checkout', terms: ['checkout' => 'оформление заказа'], names: ['Acme Pay']),
        ], 'en', 'ru');

        $this->assertSame([
            ['id' => 'm1', 'message' => 'Acme Pay at checkout', 'terms' => [['term' => 'checkout', 'translation' => 'оформление заказа']], 'names' => ['Acme Pay']],
        ], self::messages($model->requests[0]['prompt']));
    }

    #[Test]
    public function theKeysOfAMessageGoWithItUpToFive(): void
    {
        $model = new FakeModel(static fn (): array => ['messages' => []]);

        (new LlmTranslator($model))->translateMessages([
            'm1' => new SourceMessage('Open', keys: ['menu.open', 'status.open']),
            'm2' => new SourceMessage('Save', keys: ['a.save', 'b.save', 'c.save', 'd.save', 'e.save', 'f.save']),
            'm3' => new SourceMessage('Close'),
        ], 'en', 'ru');

        $this->assertSame([
            ['id' => 'm1', 'message' => 'Open', 'keys' => ['menu.open', 'status.open']],
            ['id' => 'm2', 'message' => 'Save', 'keys' => ['a.save', 'b.save', 'c.save', 'd.save', 'e.save']],
            ['id' => 'm3', 'message' => 'Close'],
        ], self::messages($model->requests[0]['prompt']));
    }
}
