<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Sending an announcement to all sessions or to HR managers is kept to teachers.
 */
final class AnnouncementWiderRecipientsTest extends TestCase
{
    public function testWiderRecipientsDependOnEditRights(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/announcements/announcements.php');

        $this->assertStringContainsString('$canWidenRecipients && isset($data[\'send_to_users_in_session\'])', $source);
        $this->assertStringContainsString('$canWidenRecipients && isset($data[\'send_to_hrm_users\'])', $source);
    }
}
