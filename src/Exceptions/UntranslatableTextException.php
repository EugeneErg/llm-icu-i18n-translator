<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Exceptions;

use RuntimeException;

/**
 * The text cannot be sent safely, for example it already contains placeholder-like tokens.
 */
final class UntranslatableTextException extends RuntimeException implements LlmExceptionInterface
{
}
