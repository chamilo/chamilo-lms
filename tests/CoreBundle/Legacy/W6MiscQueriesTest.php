<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\TrackELogin;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use Doctrine\DBAL\Connection;
use Event;
use Statistics;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use SystemAnnouncementManager;
use UserManager;

/**
 * Queries moved off Database::query() in the last sweep (W6): the portal session statistics count, the learning path
 * runtime logout stamp, the system announcement groups and the profile page update. Fixtures start with "w6m_".
 */
final class W6MiscQueriesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    public function testSessionStudentCountIsScopedToUrlRelationAndDateWindowAndCountsEachUserOnce(): void
    {
        $em = $this->getEntityManager();
        $url = $this->getAccessUrl();
        $session = $this->createSession('w6m_session');
        $other = $this->createSession('w6m_other_session');
        $in = $this->createUser('w6m_in');
        $late = $this->createUser('w6m_late');
        $coach = $this->createUser('w6m_coach');
        $foreign = $this->createUser('w6m_foreign');
        // createUser may already attach the user to the main URL: make the membership explicit.
        $this->conn()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id IN (?, ?, ?, ?)', [
            $in->getId(), $late->getId(), $coach->getId(), $foreign->getId(),
        ], [1, 1, 1, 1]);
        foreach ([$in, $late, $coach] as $user) {
            $this->conn()->insert('access_url_rel_user', ['access_url_id' => $url->getId(), 'user_id' => $user->getId()]);
        }

        $session->addUserInSession(SessionEntity::STUDENT, $in);
        $session->addUserInSession(SessionEntity::STUDENT, $late);
        $session->addUserInSession(SessionEntity::STUDENT, $foreign);
        $session->addUserInSession(SessionEntity::COURSE_COACH, $coach);
        $other->addUserInSession(SessionEntity::STUDENT, $in);
        $em->flush();
        $this->conn()->executeStatement(
            'UPDATE session_rel_user SET registered_at = ? WHERE user_id = ? AND relation_type = ?',
            ['2030-01-10 10:00:00', $in->getId(), SessionEntity::STUDENT]
        );
        $this->conn()->executeStatement(
            'UPDATE session_rel_user SET registered_at = ? WHERE user_id = ?',
            ['2031-06-01 10:00:00', $late->getId()]
        );
        $this->conn()->executeStatement(
            'UPDATE session_rel_user SET registered_at = ? WHERE user_id IN (?, ?)',
            ['2030-01-10 10:00:00', $coach->getId(), $foreign->getId()]
        );

        // A user attached twice to the URL is still one student.
        $this->conn()->insert('access_url_rel_user', ['access_url_id' => $url->getId(), 'user_id' => $in->getId()]);

        $count = static fn (int $sessionId, string $start, string $end): int => Statistics::countSessionStudentsRegisteredBetween(
            $sessionId,
            (int) $url->getId(),
            $start,
            $end
        );

        // "in" only: "late" registered after the window, the coach is not a student, "foreign" has no URL row.
        $this->assertSame(1, $count($session->getId(), '2030-01-01 00:00:00', '2030-12-31 23:59:59'));
        // The window ends inclusive on both sides.
        $this->assertSame(1, $count($session->getId(), '2030-01-10 10:00:00', '2030-01-10 10:00:00'));
        $this->assertSame(2, $count($session->getId(), '2030-01-01 00:00:00', '2031-12-31 23:59:59'));
        $this->assertSame(0, $count($session->getId(), '2032-01-01 00:00:00', '2032-12-31 23:59:59'));
        // The other session only has "in".
        $this->assertSame(1, $count($other->getId(), '2000-01-01 00:00:00', '2099-12-31 23:59:59'));
        // A URL without users counts nothing.
        $this->assertSame(
            0,
            Statistics::countSessionStudentsRegisteredBetween(
                (int) $session->getId(),
                999999,
                '2000-01-01 00:00:00',
                '2099-12-31 23:59:59'
            )
        );
    }

    public function testCloseLastLoginStampsOnlyTheLatestLoginOfTheUser(): void
    {
        $em = $this->getEntityManager();
        $user = $this->createUser('w6m_login');
        $bystander = $this->createUser('w6m_login_other');
        $make = static function (object $owner, string $date) use ($em): TrackELogin {
            $login = (new TrackELogin())
                ->setUser($owner)
                ->setLoginDate(new DateTime($date))
                ->setUserIp('127.0.0.1')
            ;
            $em->persist($login);

            return $login;
        };
        $old = $make($user, '2020-01-01 10:00:00');
        $latest = $make($user, '2021-01-01 10:00:00');
        $foreign = $make($bystander, '2022-01-01 10:00:00');
        $em->flush();
        $ids = [$old->getLoginId(), $latest->getLoginId(), $foreign->getLoginId()];

        Event::closeLastLogin((int) $user->getId());

        $logout = fn (int $id) => $this->conn()->fetchOne('SELECT logout_date FROM track_e_login WHERE login_id = ?', [$id]);
        $this->assertNull($logout($ids[0]) ?: null, 'older login untouched');
        $this->assertNotNull($logout($ids[1]) ?: null, 'latest login stamped');
        $this->assertNull($logout($ids[2]) ?: null, 'login of another user untouched');

        // A user without any login is a no-op.
        Event::closeLastLogin(999999);
        $this->addToAssertionCount(1);
    }

    public function testSystemAnnouncementGroupsAreReplacedAndTheFirstOneIsReturned(): void
    {
        $groupA = $this->createUserGroup('w6m_group_a');
        $groupB = (new Usergroup())
            ->setTitle('w6m_group_b')
            ->setDescription('desc')
            ->setCreator($groupA->getCreator())
            ->addAccessUrl($this->getAccessUrl())
        ;
        $this->getEntityManager()->persist($groupB);
        $this->getEntityManager()->flush();
        $announcementId = 987650;
        $otherAnnouncementId = 987651;

        $this->assertSame([], SystemAnnouncementManager::get_announcement_groups($announcementId));
        $this->assertSame([], SystemAnnouncementManager::get_announcement_groups(0));

        $this->assertTrue(SystemAnnouncementManager::announcement_for_groups($otherAnnouncementId, [$groupA->getId()]));
        $this->assertTrue(SystemAnnouncementManager::announcement_for_groups($announcementId, [$groupB->getId(), 0]));
        $found = SystemAnnouncementManager::get_announcement_groups($announcementId);
        $this->assertSame((int) $groupB->getId(), (int) $found['group_id']);
        $this->assertSame('w6m_group_b', $found['group_name']);

        // Saving again replaces the previous association and leaves the other announcement alone.
        $this->assertTrue(SystemAnnouncementManager::announcement_for_groups($announcementId, [$groupA->getId()]));
        $this->assertSame((int) $groupA->getId(), (int) SystemAnnouncementManager::get_announcement_groups($announcementId)['group_id']);
        $this->assertSame(
            1,
            (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM announcement_rel_group WHERE announcement_id = ?', [$announcementId])
        );
        $this->assertSame(
            (int) $groupA->getId(),
            (int) SystemAnnouncementManager::get_announcement_groups($otherAnnouncementId)['group_id']
        );

        // With several groups the one with the lowest id is the one the edit form shows.
        $this->assertTrue(SystemAnnouncementManager::announcement_for_groups($announcementId, [$groupB->getId(), $groupA->getId()]));
        $this->assertSame((int) $groupA->getId(), (int) SystemAnnouncementManager::get_announcement_groups($announcementId)['group_id']);

        // An empty selection removes every group.
        $this->assertTrue(SystemAnnouncementManager::announcement_for_groups($announcementId, []));
        $this->assertSame([], SystemAnnouncementManager::get_announcement_groups($announcementId));
    }

    public function testProfileUpdateWritesOnlyTheColumnsAUserMayEditAndBindsTheValues(): void
    {
        $user = $this->createUser('w6m_profile');
        $bystander = $this->createUser('w6m_profile_other');
        $before = $this->conn()->fetchAssociative('SELECT password, status, active FROM user WHERE id = ?', [$user->getId()]);

        UserManager::updateOwnProfileFields((int) $user->getId(), [
            'firstname' => "O'Brien'; DROP TABLE user; --",
            'phone' => '123',
            'locale' => 'fr_FR',
            // Not editable by the user himself, and not columns at all.
            'password' => 'plain',
            'status' => 1,
            'active' => 0,
            'language' => 'fr',
            'id' => (int) $bystander->getId(),
            'firstname`, status = `1' => 'x',
        ]);

        $row = $this->conn()->fetchAssociative('SELECT firstname, phone, locale, password, status, active FROM user WHERE id = ?', [$user->getId()]);
        $this->assertSame("O'Brien'; DROP TABLE user; --", $row['firstname']);
        $this->assertSame('123', $row['phone']);
        $this->assertSame('fr_FR', $row['locale']);
        $this->assertSame($before['password'], $row['password']);
        $this->assertEquals($before['status'], $row['status']);
        $this->assertEquals($before['active'], $row['active']);
        $this->assertNotSame('123', $this->conn()->fetchOne('SELECT phone FROM user WHERE id = ?', [$bystander->getId()]));

        // Nothing editable: no query, no error.
        UserManager::updateOwnProfileFields((int) $user->getId(), ['password' => 'x']);
        $this->addToAssertionCount(1);
    }
}
