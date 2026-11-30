<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Exceptions;

use RuntimeException;

/**
 * The model could not be reached: network error, HTTP error status, failed command.
 */
final class TransportException extends RuntimeException implements LlmExceptionInterface
{
}
