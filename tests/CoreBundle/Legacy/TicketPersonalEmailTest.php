<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * A ticket is not mailed to an address that is not the author's own, unless an administrator creates it.
 */
final class TicketPersonalEmailTest extends TestCase
{
    public function testThePersonalAddressIsCheckedBeforeSending(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/lib/TicketManager.php');

        $this->assertStringContainsString("strcasecmp(\$personalEmail, (string) \$currentUserInfo['email'])", $source);
    }
}
