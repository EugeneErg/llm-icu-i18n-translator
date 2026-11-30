<?php

declare(strict_types=1);

namespace EugeneErg\LlmIcuI18nTranslator\Process;

use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;

use function is_resource;
use function strlen;

/**
 * Runs a program with proc_open: arguments are passed as a list, so nothing is
 * interpreted by a shell; the input goes to stdin, which avoids argument length limits.
 */
final readonly class ProcRunner implements ProcessRunnerInterface
{
    public function run(array $command, string $input, float $timeoutSeconds, string|null $workingDirectory = null): ProcessResult
    {
        $process = @proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $workingDirectory);

        if (!is_resource($process)) {
            throw new TransportException("Cannot start {$command[0]}.");
        }

        [$stdin, $stdout, $stderr] = $pipes;
        stream_set_blocking($stdin, false);
        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);
        $deadline = microtime(true) + $timeoutSeconds;
        $output = '';
        $errorOutput = '';
        $written = 0;

        while (true) {
            if ($written < strlen($input)) {
                $written += (int) @fwrite($stdin, substr($input, $written, 65536));
            }

            if ($written >= strlen($input) && is_resource($stdin)) {
                fclose($stdin);
            }

            $output .= (string) stream_get_contents($stdout);
            $errorOutput .= (string) stream_get_contents($stderr);

            if (feof($stdout) && feof($stderr)) {
                break;
            }

            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);

                throw new TransportException("{$command[0]} did not finish in {$timeoutSeconds} s.");
            }

            usleep(10_000);
        }

        fclose($stdout);
        fclose($stderr);
        $status = proc_close($process);

        return new ProcessResult($status, $output, $errorOutput);
    }
}
