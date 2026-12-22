<?php

declare(strict_types=1);

namespace Tests\Translation;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceText;
use EugeneErg\LlmIcuI18nTranslator\Translation\Prompts;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class PromptsTest extends TestCase
{
    #[Test]
    public function languagesAreNamedForTheModel(): void
    {
        $this->assertSame('Russian (ru)', Prompts::language('ru'));
        $this->assertSame('Portuguese (Brazil) (pt_BR)', Prompts::language('pt_BR'));
        $this->assertSame('qqq', Prompts::language('qqq'));
    }

    #[Test]
    public function batchSendsTextsAsJsonWithIds(): void
    {
        $prompt = (new Prompts('Address the user formally.'))->batch(
            [3 => 'Say "hi"', 7 => "Two\nlines"],
            [3 => new SourceText(['Say "hi"'], 'checkout page'), 7 => new SourceText(["Two\nlines"])],
            'en',
            'ru',
        );

        $this->assertStringContainsString('from English (en) into Russian (ru)', $prompt->system);
        $this->assertStringContainsString("Additional instructions:\nAddress the user formally.", $prompt->system);
        $this->assertStringContainsString('{"texts":[{"id":3,"text":"Say \\"hi\\"","context":"checkout page"},{"id":7,"text":"Two\\nlines"}]}', $prompt->user);
    }

    #[Test]
    public function emptyContextAndInstructionsAreLeftOut(): void
    {
        $system = (new Prompts())->detect('Hola', new SourceText(['Hola'], ''), 'en')->system;

        $this->assertStringContainsString('Detect the language of the text and translate it into English (en).', $system);
        $this->assertStringNotContainsString('Additional instructions', $system);
    }

    #[Test]
    public function detectAsksForABcp47Code(): void
    {
        $prompt = (new Prompts())->detect('Hola', new SourceText(['Hola']), 'en');

        $this->assertStringContainsString('BCP 47', $prompt->user);
        $this->assertStringEndsWith('{"text":"Hola"}', $prompt->user);
    }

    #[Test]
    public function schemasAreStrictObjects(): void
    {
        foreach ([Prompts::batchSchema(), Prompts::detectSchema()] as $schema) {
            $this->assertSame('object', $schema->schema['type']);
            $this->assertFalse($schema->schema['additionalProperties']);
        }

        $this->assertSame('translations', Prompts::batchSchema()->name);
        $this->assertSame('detected_translation', Prompts::detectSchema()->name);
    }
}
