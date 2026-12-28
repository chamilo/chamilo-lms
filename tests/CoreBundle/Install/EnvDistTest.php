<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Install;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

/**
 * The installer copies .env.dist to .env and keeps its environment, so what this template says is
 * what an installed platform runs with.
 */
final class EnvDistTest extends TestCase
{
    public function testInstalledPlatformsRunWithoutDebugTools(): void
    {
        $values = (new Dotenv())->parse((string) file_get_contents(\dirname(__DIR__, 3).'/.env.dist'));

        self::assertSame('prod', $values['APP_ENV']);
        self::assertSame('0', $values['APP_DEBUG']);
    }
}
