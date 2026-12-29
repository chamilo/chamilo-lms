<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\UserUpdateImportService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The import gives a session administrator no more than the user form does: they change the password, the e-mail
 * and the status only of the accounts they may log in as.
 */
final class UserUpdateImportCredentialsTest extends WebTestCase
{
    use ChamiloTestTrait;

    /**
     * @param array<string, string> $change
     */
    #[DataProvider('rows')]
    public function testCredentialsFollowTheLoginAs(string $targetRole, string $loginAsTeacher, array $change, bool $allowed): void
    {
        $client = self::createClient();
        $actor = $this->createUser('update_import_actor', '', '', 'ROLE_SESSION_MANAGER');
        $target = $this->createUser('update_import_target', '', '', $targetRole)->setStatus('ROLE_STUDENT' === $targetRole ? STUDENT : COURSEMANAGER);
        $this->getEntityManager()->flush();
        $client->loginUser($actor);
        // The first request gives the legacy functions their context.
        $client->request('GET', '/admin/user-edit-data', ['user_id' => $target->getId()]);
        self::assertResponseIsSuccessful();
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        self::getContainer()->get(SettingsManager::class)->updateSetting('session.allow_session_admin_login_as_teacher', $loginAsTeacher);

        $result = self::getContainer()->get(UserUpdateImportService::class)->updateRow(
            ['UserName' => 'update_import_target'] + $change,
            $target->getId(),
            $this->getAccessUrl(),
            $actor,
            false,
            false,
            false,
            false,
            false,
            []
        );

        self::assertSame($allowed ? 'success' : 'error', $result['status'], implode(' ', $result['messages']));
    }

    public static function rows(): iterable
    {
        yield 'password of a teacher' => ['ROLE_TEACHER', 'false', ['Password' => 'Str0ng-Passw0rd!'], false];

        yield 'e-mail of a teacher' => ['ROLE_TEACHER', 'false', ['Email' => 'somebody.else@example.com'], false];

        yield 'status of a teacher' => ['ROLE_TEACHER', 'false', ['Status' => 'user'], false];

        yield 'phone of a teacher' => ['ROLE_TEACHER', 'false', ['PhoneNumber' => '555-0100'], true];

        yield 'password of a teacher, with the setting' => ['ROLE_TEACHER', 'true', ['Password' => 'Str0ng-Passw0rd!'], true];

        yield 'password of a learner' => ['ROLE_STUDENT', 'false', ['Password' => 'Str0ng-Passw0rd!'], true];
    }
}
