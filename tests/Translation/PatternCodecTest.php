<?php

declare(strict_types=1);

namespace Tests\Translation;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\Variable;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\UntranslatableTextException;
use EugeneErg\LlmIcuI18nTranslator\Translation\PatternCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class PatternCodecTest extends TestCase
{
    #[Test]
    public function variablesBecomePlaceholders(): void
    {
        $this->assertSame('{{0}} items, {{12}} left', PatternCodec::encode([new Variable(0), ' items, ', new Variable(12), ' left']));
    }

    #[Test]
    public function textWithAPlaceholderLikeTokenIsRefused(): void
    {
        $this->expectException(UntranslatableTextException::class);

        PatternCodec::encode(['Type {{1}} to confirm']);
    }

    #[Test]
    public function onlyTextsWithLettersNeedAModel(): void
    {
        $this->assertTrue(PatternCodec::hasWords(['Привет']));
        $this->assertFalse(PatternCodec::hasWords([new Variable(0), ' / 100 %']));
        $this->assertFalse(PatternCodec::hasWords([]));
    }

    #[Test]
    public function translationIsDecodedWithTheSpacesOfTheSource(): void
    {
        $this->assertEquals(
            ['  Осталось ', new Variable(0), ' шт. '],
            PatternCodec::decode('Осталось {{0}} шт.', ['  ', new Variable(0), ' items left ']),
        );
    }

    #[Test]
    public function placeholdersMayMove(): void
    {
        $this->assertEquals(
            [new Variable(1), ' прислал ', new Variable(0)],
            PatternCodec::decode('{{1}} прислал {{0}}', [new Variable(0), ' sent by ', new Variable(1)]),
        );
    }

    #[DataProvider('provideBrokenPlaceholdersAreRejectedCases')]
    #[Test]
    public function brokenPlaceholdersAreRejected(string $translation): void
    {
        $this->expectException(InvalidResponseException::class);

        PatternCodec::decode($translation, [new Variable(0), ' items left']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideBrokenPlaceholdersAreRejectedCases(): iterable
    {
        yield 'lost' => ['Осталось товаров'];

        yield 'added' => ['Осталось {{0}} из {{1}}'];

        yield 'duplicated' => ['{{0}}: осталось {{0}}'];

        yield 'renumbered' => ['Осталось {{1}}'];

        yield 'empty' => ['  '];
    }
}
