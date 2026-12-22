<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * "No limit" (memory_limit -1, max_execution_time 0) must survive a call that asks for more memory and time. The
 * functions used to trade it for 256M and 1800 seconds, and a limit that is lowered stays so for the rest of the
 * process: every later test of a PHPUnit run, or every later task of a long-running worker.
 */
class ApiRuntimeLimitsTest extends TestCase
{
    private string $memoryLimit;
    private string $maxExecutionTime;

    protected function setUp(): void
    {
        $this->memoryLimit = (string) \ini_get('memory_limit');
        $this->maxExecutionTime = (string) \ini_get('max_execution_time');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoryLimit);
        ini_set('max_execution_time', $this->maxExecutionTime);
    }

    public function testAnUnlimitedMemoryLimitIsNotLowered(): void
    {
        ini_set('memory_limit', '-1');

        $this->assertFalse(api_set_memory_limit('256M'));
        $this->assertSame('-1', \ini_get('memory_limit'));
    }

    public function testASmallerMemoryLimitIsRaised(): void
    {
        ini_set('memory_limit', '-1');
        $usage = (int) ceil(memory_get_usage(true) / 1048576);
        $start = max(128, $usage + 32);
        ini_set('memory_limit', $start.'M');

        $this->assertTrue(api_set_memory_limit(($start + 64).'M'));
        $this->assertSame(($start + 64).'M', \ini_get('memory_limit'));
    }

    public function testNoTimeLimitIsNotTradedForOneThatEnds(): void
    {
        ini_set('max_execution_time', '0');

        api_set_more_memory_and_time_limits();

        $this->assertSame('0', \ini_get('max_execution_time'));
    }

    public function testAShorterTimeLimitIsRaised(): void
    {
        ini_set('max_execution_time', '30');

        api_set_more_memory_and_time_limits();

        $this->assertSame('1800', \ini_get('max_execution_time'));
    }
}
