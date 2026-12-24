<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container as LegacyContainer;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\UsernameHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use UserManager;

/**
 * The lookups used in src must give the same answers as the UserManager functions public/main still calls.
 */
final class UserLookupsMatchLegacyTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        LegacyContainer::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
    }

    #[DataProvider('locales')]
    public function testCompleteName(string $locale, string $expected): void
    {
        $request = Request::create('/');
        $request->setLocale($locale);
        self::getContainer()->get('request_stack')->push($request);
        $user = (new User())->setFirstname('Ana')->setLastname('Paz')->setUsername('apaz');
        $helper = self::getContainer()->get(NameConventionHelper::class);

        self::assertSame($expected, $helper->getCompleteName($user));
        self::assertSame(api_get_person_name('Ana', 'Paz', null, null, $locale), $helper->getCompleteName($user));
        self::assertSame(api_is_western_name_order(null, $locale), $helper->isFirstNameFirst());
        self::assertSame(api_sort_by_first_name($locale), $helper->isSortedByFirstName());
        self::assertSame('Ana Paz', $user->getFullName(), 'Reading the name must not change the user.');
    }

    public static function locales(): iterable
    {
        yield 'English' => ['en_US', 'Ana Paz'];

        yield 'Spanish' => ['es', 'Ana Paz'];

        yield 'regional variant' => ['es_MX', 'Ana Paz'];

        yield 'Hungarian' => ['hu_HU', 'Paz Ana'];

        yield 'Japanese, language part only' => ['ja', 'Paz Ana'];

        yield 'unknown language' => ['xx', 'Ana Paz'];
    }

    public function testUsernameIsAddedUnlessTheSettingHidesIt(): void
    {
        $user = (new User())->setFirstname('Ana')->setLastname('Paz')->setUsername('apaz');
        $settings = self::getContainer()->get(SettingsManager::class);
        $helper = self::getContainer()->get(NameConventionHelper::class);

        $settings->updateSetting('profile.hide_username_with_complete_name', 'false');
        self::assertSame('Ana Paz (apaz)', $helper->getCompleteName($user, true));
        self::assertSame(UserManager::formatUserFullName($user, true), $helper->getCompleteName($user, true));

        $settings->updateSetting('profile.hide_username_with_complete_name', 'true');
        self::assertSame('Ana Paz', $helper->getCompleteName($user, true));
        self::assertSame(UserManager::formatUserFullName($user, true), $helper->getCompleteName($user, true));
    }

    #[DataProvider('usernames')]
    public function testUsernameRules(string $username, string $loginIsEmail, string $purified, bool $valid): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('profile.login_is_email', $loginIsEmail);
        $helper = self::getContainer()->get(UsernameHelper::class);

        self::assertSame($purified, $helper->purify($username));
        self::assertSame($valid, $helper->isValid($username));
        self::assertSame($valid, UserManager::is_username_valid($username));
    }

    public static function usernames(): iterable
    {
        yield 'plain' => ['ana.paz_1', 'false', 'ana.paz_1', true];

        yield 'dash' => ['ana-paz', 'false', 'ana-paz', true];

        yield 'dash refused when the login is the e-mail' => ['ana-paz', 'true', 'anapaz', false];

        yield 'e-mail' => ['ana@example.org', 'true', 'ana@example.org', true];

        yield 'accents and spaces' => ['ána paz', 'false', 'napaz', false];

        yield 'empty' => ['', 'false', '', false];

        yield 'zero' => ['0', 'false', '0', false];
    }

    #[DataProvider('names')]
    public function testUsernameFromName(string $firstname, string $lastname, string $expected): void
    {
        self::assertSame($expected, UsernameHelper::createFromName($firstname, $lastname));
    }

    public static function names(): iterable
    {
        yield 'first word of the last name' => ['Ana', 'Paz Soto', 'apaz'];

        yield 'accents are dropped' => ['Ángel', 'Núñez', 'nnez'];

        yield 'nothing usable' => ['王', '伟', 'user'];

        yield 'both empty' => ['', '', ''];
    }

    public function testUniqueUsernameGetsANumberWhenTaken(): void
    {
        $this->createUser('zqpaz');
        $this->createUser('zqpaz2');
        $helper = self::getContainer()->get(UsernameHelper::class);

        self::assertSame('zqpaz3', $helper->createUniqueFromName('Zoe', 'qpaz'));
        self::assertSame(UserManager::create_unique_username('Zoe', 'qpaz'), $helper->createUniqueFromName('Zoe', 'qpaz'));
    }

    public function testBossesAndFollowedUsers(): void
    {
        $repository = self::getContainer()->get(UserRepository::class);
        $accessUrlHelper = self::getContainer()->get(AccessUrlHelper::class);
        $student = $this->createUser('lookup_student');
        $other = $this->createUser('lookup_other');
        $boss = $this->createUser('lookup_boss');
        $secondBoss = $this->createUser('lookup_boss2');
        $hrm = $this->createUser('lookup_hrm');
        $em = $this->getEntityManager();
        foreach ([[$student, $secondBoss, UserRelUser::USER_RELATION_TYPE_BOSS], [$student, $boss, UserRelUser::USER_RELATION_TYPE_BOSS], [$student, $hrm, UserRelUser::USER_RELATION_TYPE_HRM], [$other, $hrm, UserRelUser::USER_RELATION_TYPE_HRM]] as [$user, $friend, $type]) {
            $em->persist((new UserRelUser())->setUser($user)->setFriend($friend)->setRelationType($type));
        }
        $em->flush();

        self::assertSame([$secondBoss->getId(), $boss->getId()], $repository->getStudentBossIds($student->getId()));
        self::assertEqualsCanonicalizing(
            array_map('intval', array_column(UserManager::getStudentBossList($student->getId()), 'boss_id')),
            $repository->getStudentBossIds($student->getId())
        );
        self::assertSame([], $repository->getStudentBossIds($boss->getId()));

        // The boss is the second argument here and the first one in the legacy function.
        self::assertTrue($repository->isUserBossOfStudent($student->getId(), $boss->getId()));
        self::assertTrue(UserManager::userIsBossOfStudent($boss->getId(), $student->getId()));
        self::assertFalse($repository->isUserBossOfStudent($boss->getId(), $student->getId()));

        $followed = $repository->getUsersFollowedByHrm($hrm->getId(), $accessUrlHelper->getCurrentId(), true);
        self::assertCount(2, $followed);
        self::assertSame(
            array_map('intval', array_keys(UserManager::get_users_followed_by_hrm($hrm->getId()))),
            array_map(static fn (User $user): int => (int) $user->getId(), $followed)
        );
    }

    public function testAdministrators(): void
    {
        $repository = self::getContainer()->get(UserRepository::class);
        $inactive = $this->createUser('lookup_admin', '', '', 'ROLE_ADMIN');
        $inactive->setActive(User::INACTIVE);
        $this->getEntityManager()->flush();
        $legacy = UserManager::get_all_administrators();

        self::assertEqualsCanonicalizing(array_keys($legacy), $repository->getAdministratorIds(true));
        self::assertContains($inactive->getId(), $repository->getAdministratorIds(true));
        self::assertNotContains($inactive->getId(), $repository->getAdministratorIds());
    }

    public function testTeachersOfAnAccessUrl(): void
    {
        $this->createUser('lookup_teacher', '', '', 'ROLE_TEACHER')->setStatus(1);
        $this->getEntityManager()->flush();
        $urlId = self::getContainer()->get(AccessUrlHelper::class)->getCurrentId();

        foreach ([true, false] as $firstNameFirst) {
            self::assertSame(
                array_map('intval', array_column(UserManager::getActiveTeacherRowsForTutorSelection($firstNameFirst, $urlId), 'user_id')),
                array_map(
                    static fn (User $user): int => (int) $user->getId(),
                    self::getContainer()->get(UserRepository::class)->findActiveTeachers($urlId, $firstNameFirst)
                )
            );
        }
    }
}
