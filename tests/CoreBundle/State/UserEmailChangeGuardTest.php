<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State;

use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The user API applies profile.changeable_options to the e-mail address.
 */
final class UserEmailChangeGuardTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAUserCannotChangeTheirEmailWhenThePlatformForbidsIt(): void
    {
        $user = $this->createUser('email_guard');
        self::getContainer()->get(SettingsManager::class)->updateSetting('profile.changeable_options', ['name']);

        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('PATCH', '/api/users/'.$user->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['email' => 'other@example.org'],
        ]);

        $this->assertResponseStatusCodeSame(403);
    }
}
