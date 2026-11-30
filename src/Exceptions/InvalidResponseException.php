<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Exceptions;

use RuntimeException;

/**
 * The model answered, but not with what was asked: not JSON, missing fields, lost placeholders.
 */
final class InvalidResponseException extends RuntimeException implements LlmExceptionInterface
{
}
