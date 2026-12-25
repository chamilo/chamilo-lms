<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\User;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\User\NewUser;
use Chamilo\CoreBundle\Service\User\UserAccountNotifier;
use Chamilo\CoreBundle\Service\User\UserChanges;
use Chamilo\CoreBundle\Service\User\UserDeleter;
use Chamilo\CoreBundle\Service\User\UserRefusedException;
use Chamilo\CoreBundle\Service\User\UserRoleOptions;
use Chamilo\CoreBundle\Service\User\UserWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class UserAccountsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private UserWriter $writer;
    private SettingsManager $settings;
    private HttpSession $httpSession;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $this->getEntityManager();
        Container::setContainer($container);
        Database::setManager($em);
        Database::setConnection($em->getConnection());
        $this->httpSession = new HttpSession(new MockArraySessionStorage());
        $this->httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = Request::create('/');
        $request->setSession($this->httpSession);
        $container->get('request_stack')->push($request);
        Container::setSession($this->httpSession);
        Container::$twig = $container->get('twig');
        $this->settings = $container->get(SettingsManager::class);
        $this->settings->setUrl($this->getAccessUrl());
        $this->settings->updateSetting('mail.mailer_from_email', 'platform@example.com');
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['HTTP_USER_AGENT'] ??= 'test';

        $this->logIn($this->getUser('admin'));
        $this->writer = $container->get(UserWriter::class);
    }

    public function testAUserIsCreatedInTheCurrentUrl(): void
    {
        $user = $this->writer->create($this->newUser('account_new', ['status' => COURSEMANAGER, 'locale' => 'xx']));

        self::assertGreaterThan(0, $user->getId());
        self::assertTrue($user->hasRole('ROLE_TEACHER'));
        self::assertSame($this->getUser('admin')->getId(), $user->getCreatorId());
        self::assertNotSame('xx', $user->getLocale(), 'A language that the platform does not have.');
        self::assertSame(['platform'], $user->getAuthSourcesAuthentications($this->getAccessUrl()));
        self::assertTrue(password_verify('Secret#12', $user->getPassword()));
        self::assertSame(1, $this->countRows('access_url_rel_user', ['user_id' => $user->getId()]));
        self::assertSame('1', $this->getExtraFieldValue($user, 'mail_notify_message'));
    }

    public function testTheAccountsThatAreRefused(): void
    {
        $this->writer->create($this->newUser('account_taken'));

        foreach ([['account_taken', 'Secret#12'], ['account_without_password', '']] as [$username, $password]) {
            try {
                $this->writer->create($this->newUser($username, ['password' => $password]));
                self::fail($username.' must be refused.');
            } catch (UserRefusedException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertSame(1, $this->countRows('user', ['username' => 'account_taken']));
        self::assertSame(0, $this->countRows('user', ['username' => 'account_without_password']));

        $user = $this->writer->create($this->newUser('account_ldap', ['password' => '', 'authSources' => ['ldap']]));
        self::assertFalse(password_verify('', $user->getPassword()));
        self::assertFalse(password_verify('ldap', $user->getPassword()));
    }

    public function testNobodyMakesHimselfAdministrator(): void
    {
        $creatorId = (int) $this->getUser('admin')->getId();
        self::getContainer()->get('security.token_storage')->setToken(null);
        $this->httpSession->remove('_user');

        $user = $this->writer->create(
            $this->newUser('account_visitor', ['status' => SESSIONADMIN, 'isAdmin' => true, 'creatorId' => $creatorId])
        );

        self::assertSame(['ROLE_STUDENT', 'ROLE_USER'], array_values($user->getRoles()));

        $this->expectException(UserRefusedException::class);
        $this->writer->create($this->newUser('account_without_creator'));
    }

    public function testTheLoginDataIsSentInOneOrTwoEmails(): void
    {
        $this->settings->updateSetting('mail.send_two_inscription_confirmation_mail', 'false');
        $this->writer->create($this->newUser('account_quiet'));
        self::assertSame([], $this->getMails());

        $this->writer->create($this->newUser('account_mail', ['sendMail' => true]));
        $mails = $this->getMails();
        self::assertCount(1, $mails);
        self::assertStringContainsString('account_mail', $mails[0]);
        self::assertStringContainsString('Secret#12', $mails[0]);

        $this->settings->updateSetting('mail.send_two_inscription_confirmation_mail', 'true');
        $this->writer->create($this->newUser('account_mails', ['sendMail' => true]));
        [, $first, $second] = $this->getMails();
        self::assertStringContainsString('account_mails', $first);
        self::assertStringNotContainsString('Secret#12', $first);
        self::assertStringContainsString('Secret#12', $second);
    }

    public function testATemplateOfTheAdministratorReplacesTheEmail(): void
    {
        $this->settings->updateSetting('mail.send_two_inscription_confirmation_mail', 'false');
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('mail_template', [
            'title' => 'Welcome',
            'type' => 'content_registration_platform.tpl',
            'template' => 'Hello {{ user.firstname }}',
            'default_template' => 0,
            'url_id' => $this->getAccessUrl()->getId(),
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        $this->writer->create($this->newUser('account_template', [
            'sendMail' => true,
            'mailTemplates' => ['content_registration_platform.tpl' => (string) $connection->lastInsertId()],
        ]));

        self::assertStringContainsString('Hello Ann', $this->getMails()[0]);
    }

    public function testTheChangesKeepThePasswordUnlessThereIsAnotherOne(): void
    {
        $user = $this->writer->create($this->newUser('account_edit', ['authSources' => ['platform', 'ldap']]));
        $this->writer->create($this->newUser('account_other'));
        $password = $user->getPassword();

        $this->writer->update($user, $this->changes('account_edited', ['active' => User::INACTIVE]));
        self::assertSame('account_edited', $user->getUsername());
        self::assertSame($password, $user->getPassword());
        self::assertSame(User::INACTIVE, $user->getActive());
        self::assertTrue($user->hasRole('ROLE_HR'));
        self::assertFalse($user->hasRole('ROLE_STUDENT'));
        self::assertCount(2, $user->getAuthSourcesAuthentications($this->getAccessUrl()));

        $this->writer->update($user, $this->changes('account_edited', ['password' => 'Other#123', 'authSources' => ['platform']]));
        self::assertTrue(password_verify('Other#123', $user->getPassword()));
        self::assertSame(['platform'], $user->getAuthSourcesAuthentications($this->getAccessUrl()));

        $this->expectException(UserRefusedException::class);
        $this->writer->update($user, $this->changes('account_other'));
    }

    public function testTheConfirmationLinkRemembersTheCourse(): void
    {
        $user = $this->writer->create($this->newUser('account_confirm'));
        $this->httpSession->set('course_redirect', 'ABC');

        self::getContainer()->get(UserAccountNotifier::class)->askConfirmation($user);

        self::assertNotEmpty($user->getConfirmationToken());
        self::assertMatchesRegularExpression(
            '/token='.$user->getConfirmationToken().'&(amp;)?c=ABC/',
            $this->getMails()[0]
        );
    }

    public function testTheOnlyTeacherOfACourseIsNotDeleted(): void
    {
        $deleter = self::getContainer()->get(UserDeleter::class);
        $teacher = $this->createUser('delete_teacher');
        $second = $this->createUser('delete_second');
        $course = $this->createCourse('Course with teachers');
        $this->addTeacher($course, $teacher);

        self::assertFalse($deleter->delete((int) $teacher->getId()));
        self::assertFalse($deleter->delete(999999999));

        $this->addTeacher($course, $second);
        self::assertTrue($deleter->delete((int) $teacher->getId()));
        self::assertSame(1, $this->countRows('user', ['id' => $teacher->getId(), 'active' => User::SOFT_DELETED]));
    }

    public function testWhatADestroyedUserCreatedGoesToTheFallbackUser(): void
    {
        $creator = $this->createUser('delete_creator');
        $creatorId = (int) $creator->getId();
        $created = $this->createUser('delete_created');
        $created->setCreatorId($creatorId);
        $this->getEntityManager()->flush();

        self::assertTrue(self::getContainer()->get(UserDeleter::class)->delete($creatorId, true));

        self::assertSame(0, $this->countRows('user', ['id' => $creatorId]));
        self::assertSame(1, $this->countRows('user', ['id' => $created->getId()]));
        self::assertSame(0, $this->countRows('user', ['creator_id' => $creatorId]));
    }

    public function testTheRolesDependOnWhoGivesThem(): void
    {
        $roles = self::getContainer()->get(UserRoleOptions::class);
        $this->settings->updateSetting('platform.user_status_show_options_enabled', 'false');
        $this->settings->updateSetting('admin.user_status_option_only_for_admin_enabled', 'false');
        self::assertTrue($roles->areAllowed(['ROLE_ADMIN', 'TEACHER']));
        self::assertFalse($roles->areAllowed(['ROLE_UNKNOWN']));

        $this->logIn($this->createUser('roles_session_admin', '', '', 'ROLE_SESSION_MANAGER'));
        self::assertTrue($roles->areAllowed(['ROLE_STUDENT', 'ROLE_HR']));
        self::assertFalse($roles->areAllowed(['ROLE_STUDENT', 'ROLE_ADMIN']));
        self::assertFalse($roles->areAllowed(['ROLE_GLOBAL_ADMIN']));

        $this->settings->updateSetting('platform.user_status_show_options_enabled', 'true');
        $this->settings->updateSetting('platform.user_status_show_option', '{"STUDENT":true,"DRH":false}');
        self::assertTrue($roles->areAllowed(['ROLE_STUDENT']));
        self::assertFalse($roles->areAllowed(['ROLE_HR']));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function newUser(string $username, array $values = []): NewUser
    {
        return new NewUser(...$values + [
            'firstname' => 'Ann',
            'lastname' => 'Doe',
            'username' => $username,
            'email' => $username.'@example.com',
            'password' => 'Secret#12',
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function changes(string $username, array $values = []): UserChanges
    {
        return new UserChanges(...$values + [
            'firstname' => 'Ann',
            'lastname' => 'Doe',
            'username' => $username,
            'email' => $username.'@example.com',
            'status' => DRH,
            'active' => User::ACTIVE,
            'locale' => 'en_US',
        ]);
    }

    private function logIn(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $this->httpSession->set('_user', ['id' => $user->getId()]);
    }

    private function addTeacher(Course $course, User $user): void
    {
        $this->getEntityManager()->persist(
            (new CourseRelUser())->setCourse($course)->setUser($user)->setStatus(CourseRelUser::TEACHER)
        );
        $this->getEntityManager()->flush();
    }

    /**
     * @param array<string, mixed> $criteria
     */
    private function countRows(string $table, array $criteria): int
    {
        $where = implode(' AND ', array_map(static fn (string $column): string => $column.' = ?', array_keys($criteria)));

        return (int) $this->getEntityManager()->getConnection()
            ->fetchOne("SELECT COUNT(*) FROM $table WHERE $where", array_values($criteria))
        ;
    }

    private function getExtraFieldValue(User $user, string $variable): mixed
    {
        return $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT v.field_value FROM extra_field_values v INNER JOIN extra_field f ON f.id = v.field_id
                WHERE f.item_type = ? AND f.variable = ? AND v.item_id = ?',
            [ExtraField::USER_FIELD_TYPE, $variable, $user->getId()]
        );
    }

    /**
     * @return list<string>
     */
    private function getMails(): array
    {
        return array_values(array_map(
            static fn (Email $email): string => (string) $email->getHtmlBody(),
            array_filter(self::getMailerMessages(), static fn (object $message): bool => $message instanceof Email)
        ));
    }
}
