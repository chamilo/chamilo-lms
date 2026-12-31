<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use PHPUnit\Framework\TestCase;

/**
 * The legacy page cannot be requested from PHPUnit: pin what keeps its answer independent of the account.
 */
final class LostPasswordPageTest extends TestCase
{
    public function testThePasswordRecoveryPageAnswersTheSameWayForEveryAccount(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/auth/lostPassword.php');

        $this->assertStringNotContainsString('There is no account with this user', $source);
        $this->assertStringContainsString('1500000000 - hrtime(true)', $source);
    }
}
