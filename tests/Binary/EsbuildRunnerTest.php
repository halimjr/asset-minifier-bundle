<?php

namespace HalimJr\AssetMinifierBundle\Tests\Binary;

use HalimJr\AssetMinifierBundle\Binary\EsbuildRunner;
use HalimJr\AssetMinifierBundle\Exception\EsbuildTimeoutException;
use PHPUnit\Framework\TestCase;

class EsbuildRunnerTest extends TestCase
{
    public function testReturnsExitCodeAndBothOutputs(): void
    {
        $code = 'echo strrev(stream_get_contents(STDIN)); fwrite(STDERR, "problem"); exit(3);';

        $this->assertSame([3, 'cba', 'problem'], EsbuildRunner::run([PHP_BINARY, '-n', '-r', $code], 'abc', 20));
    }

    public function testDoesNotBlockWhenInputIsNeverRead(): void
    {
        [$exitCode, $output] = EsbuildRunner::run([PHP_BINARY, '-n', '-r', 'echo str_repeat("x", 3000000);'], str_repeat('y', 3000000), 20);

        $this->assertSame(0, $exitCode);
        $this->assertSame(3000000, \strlen($output));
    }

    public function testStopsAProcessThatHangs(): void
    {
        $start = microtime(true);

        try {
            EsbuildRunner::run([PHP_BINARY, '-n', '-r', 'sleep(20);'], str_repeat('y', 3000000), 1);
            $this->fail('Expected a timeout.');
        } catch (EsbuildTimeoutException $e) {
            $this->assertSame('esbuild did not finish within 1 seconds.', $e->getMessage());
        }

        $this->assertLessThan(10, microtime(true) - $start);
    }

    public function testDoesNotLeakOpenFilesOrProcesses(): void
    {
        gc_collect_cycles();
        $before = \count(get_resources());

        for ($i = 0; $i < 5; ++$i) {
            EsbuildRunner::run([PHP_BINARY, '-n', '-r', '1;'], 'x', 20);
        }

        gc_collect_cycles();
        $this->assertCount($before, get_resources());
    }
}
