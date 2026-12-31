<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\SessionLoginTrait;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * ctrl-m-z-05: /push-notifications/send-gotify accepted any HTTP method (so a plain CSRF GET
 * triggered it) and had no role check at all, letting any logged-in user make the server POST
 * to the administrator's configured Gotify channel.
 */
final class PushNotificationControllerTest extends AbstractApiTest
{
    use SessionLoginTrait;
    use ChamiloTestTrait;

    public function testSendGotifyRequiresAdmin(): void
    {
        $student = $this->createUser('pngotify_student_'.uniqid());

        $this->createClientWithCredentials($this->getUserTokenFromUser($student))->request(
            'POST',
            '/push-notifications/send-gotify'
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testSendGotifyRejectsNonPostMethod(): void
    {
        $admin = $this->createUser('pngotify_admin_'.uniqid(), '', '', 'ROLE_ADMIN');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request(
            'GET',
            '/push-notifications/send-gotify'
        );

        $this->assertResponseStatusCodeSame(405);
    }

    public function testSendGotifyStillReachableForAdminViaPost(): void
    {
        $admin = $this->createUser('pngotify_admin2_'.uniqid(), '', '', 'ROLE_ADMIN');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request(
            'POST',
            '/push-notifications/send-gotify'
        );

        // Not over-blocked: an admin still reaches the business logic (which then fails because
        // no Gotify settings are configured by default -- an environment detail, not a security one).
        $this->assertResponseStatusCodeSame(500);
    }
}
