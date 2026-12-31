<?php

namespace HalimJr\AssetMinifierBundle\Binary;

use HalimJr\AssetMinifierBundle\Exception\EsbuildTimeoutException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs a command with the given input and collects its result.
 *
 * On Windows, Symfony's Process starts an extra cmd.exe and only checks for completion every 200 ms,
 * which is many times longer than esbuild needs per file. There the command is started directly.
 *
 * @internal
 */
final class EsbuildRunner
{
    /**
     * @param list<string> $command
     *
     * @return array{int, string, string} Exit code, output and error output
     *
     * @throws \RuntimeException If the command cannot be run or does not finish in time
     */
    public static function run(array $command, string $input, float $timeout): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return self::runDirectly($command, $input, $timeout);
        }

        $process = new Process($command, null, null, $input, $timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw new EsbuildTimeoutException($timeout, $e);
        }

        return [$process->getExitCode() ?? -1, $process->getOutput(), $process->getErrorOutput()];
    }

    /**
     * Uses temporary files instead of pipes: PHP cannot read pipes without blocking on Windows,
     * so a stuck process could otherwise never be timed out.
     *
     * @param list<string> $command
     *
     * @return array{int, string, string}
     */
    private static function runDirectly(array $command, string $input, float $timeout): array
    {
        $files = [];

        try {
            for ($i = 0; $i < 3; ++$i) {
                // Deleted automatically when closed.
                $files[$i] = @tmpfile() ?: throw new \RuntimeException('Could not create a temporary file.');
            }

            if (@fwrite($files[0], $input) !== \strlen($input) || !rewind($files[0])) {
                throw new \RuntimeException('Could not write the input to a temporary file. Is the disk full?');
            }

            $process = @proc_open($command, $files, $pipes, null, null, ['bypass_shell' => true, 'suppress_errors' => true]);

            if (!\is_resource($process)) {
                throw new \RuntimeException(sprintf('Could not start "%s".', $command[0]));
            }

            try {
                $deadline = microtime(true) + $timeout;

                while (($status = proc_get_status($process))['running']) {
                    if (microtime(true) > $deadline) {
                        proc_terminate($process);

                        throw new EsbuildTimeoutException($timeout);
                    }

                    usleep(1000);
                }
            } finally {
                proc_close($process);
            }

            return [$status['exitcode'], self::read($files[1]), self::read($files[2])];
        } finally {
            array_map('fclose', $files);
        }
    }

    /**
     * @param resource $file
     */
    private static function read($file): string
    {
        $content = rewind($file) ? stream_get_contents($file) : false;

        return $content !== false ? $content : throw new \RuntimeException('Could not read the output of esbuild.');
    }
}
