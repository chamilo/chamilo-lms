<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CoreBundle\Repository\TrackEOnlineRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * track_e_online holds current presence, not login history: a unique index on
 * (login_user_id, access_url_id) guarantees at most one row per pair, and
 * TrackEOnlineRepository::touchOnlineSession() upserts into that single row instead of the
 * previous fetch-everything-and-delete-duplicates behaviour. These tests pin that a heartbeat
 * never creates more than one row per user/portal, and that course/session context set by an
 * earlier call survives a later context-less heartbeat.
 */
class TrackEOnlineRepositoryTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTouchOnlineSessionCreatesExactlyOneRow(): void
    {
        /** @var TrackEOnlineRepository $repo */
        $repo = self::getContainer()->get(TrackEOnlineRepository::class);
        $accessUrl = $this->getAccessUrl();
        $user = $this->createUser('teo_single_'.uniqid());

        $repo->touchOnlineSession($user, '127.0.0.1', null, null, (int) $accessUrl->getId());

        $rows = $repo->findBy(['loginUserId' => $user->getId(), 'accessUrlId' => $accessUrl->getId()]);
        $this->assertCount(1, $rows);
    }

    public function testTouchOnlineSessionUpdatesTheSameRowInsteadOfCreatingDuplicates(): void
    {
        /** @var TrackEOnlineRepository $repo */
        $repo = self::getContainer()->get(TrackEOnlineRepository::class);
        $accessUrl = $this->getAccessUrl();
        $user = $this->createUser('teo_repeat_'.uniqid());

        $repo->touchOnlineSession($user, '127.0.0.1', null, null, (int) $accessUrl->getId());
        $firstRow = $repo->findOneBy(['loginUserId' => $user->getId(), 'accessUrlId' => $accessUrl->getId()]);

        $repo->touchOnlineSession($user, '127.0.0.1', null, null, (int) $accessUrl->getId());

        $rows = $repo->findBy(['loginUserId' => $user->getId(), 'accessUrlId' => $accessUrl->getId()]);
        $this->assertCount(1, $rows);
        $this->assertSame($firstRow->getLoginId(), $rows[0]->getLoginId());
    }

    public function testTouchOnlineSessionPreservesLastKnownContextWhenNotProvided(): void
    {
        /** @var TrackEOnlineRepository $repo */
        $repo = self::getContainer()->get(TrackEOnlineRepository::class);
        $accessUrl = $this->getAccessUrl();
        $user = $this->createUser('teo_context_'.uniqid());

        // A page load with real course/session context.
        $repo->touchOnlineSession($user, '127.0.0.1', 5, 7, (int) $accessUrl->getId());

        // A later global SPA heartbeat has no course/session context (null, null) and must not
        // reset the ones already recorded.
        $repo->touchOnlineSession($user, '127.0.0.1', null, null, (int) $accessUrl->getId());

        $row = $repo->findOneBy(['loginUserId' => $user->getId(), 'accessUrlId' => $accessUrl->getId()]);
        $this->assertSame(5, $row->getCId());
        $this->assertSame(7, $row->getSessionId());
    }

    public function testTouchOnlineSessionOverwritesContextWhenExplicitlyProvided(): void
    {
        /** @var TrackEOnlineRepository $repo */
        $repo = self::getContainer()->get(TrackEOnlineRepository::class);
        $accessUrl = $this->getAccessUrl();
        $user = $this->createUser('teo_overwrite_'.uniqid());

        $repo->touchOnlineSession($user, '127.0.0.1', 5, 7, (int) $accessUrl->getId());
        $repo->touchOnlineSession($user, '127.0.0.1', 9, 11, (int) $accessUrl->getId());

        $row = $repo->findOneBy(['loginUserId' => $user->getId(), 'accessUrlId' => $accessUrl->getId()]);
        $this->assertSame(9, $row->getCId());
        $this->assertSame(11, $row->getSessionId());
    }

    public function testUsersInACourseAreTheOnesWithThatStatusAndACourseSet(): void
    {
        /** @var TrackEOnlineRepository $repo */
        $repo = self::getContainer()->get(TrackEOnlineRepository::class);
        $accessUrl = $this->getAccessUrl();
        $teacherInCourse = $this->createUser('teo_in_teacher_'.uniqid());
        $teacherOutside = $this->createUser('teo_out_teacher_'.uniqid());
        $studentInCourse = $this->createUser('teo_in_student_'.uniqid());
        $conn = $this->getEntityManager()->getConnection();
        $conn->update('user', ['status' => 1], ['id' => $teacherInCourse->getId()]);
        $conn->update('user', ['status' => 1], ['id' => $teacherOutside->getId()]);
        $conn->update('user', ['status' => 5], ['id' => $studentInCourse->getId()]);
        $repo->touchOnlineSession($teacherInCourse, '127.0.0.1', 1, 0, (int) $accessUrl->getId());
        $repo->touchOnlineSession($teacherOutside, '127.0.0.1', 0, 0, (int) $accessUrl->getId());
        $repo->touchOnlineSession($studentInCourse, '127.0.0.1', 1, 0, (int) $accessUrl->getId());

        $teachers = $repo->findLoginUserIdsInCourse(1);
        $students = $repo->findLoginUserIdsInCourse(5);

        $this->assertContains($teacherInCourse->getId(), $teachers);
        $this->assertNotContains($teacherOutside->getId(), $teachers, 'c_id 0 means not in a course');
        $this->assertNotContains($studentInCourse->getId(), $teachers, 'another status');
        $this->assertContains($studentInCourse->getId(), $students);
    }

    public function testLeavingTheCourseResetsOnlyThatUser(): void
    {
        /** @var TrackEOnlineRepository $repo */
        $repo = self::getContainer()->get(TrackEOnlineRepository::class);
        $accessUrl = $this->getAccessUrl();
        $leaving = $this->createUser('teo_leave_'.uniqid());
        $staying = $this->createUser('teo_stay_'.uniqid());
        $repo->touchOnlineSession($leaving, '127.0.0.1', 1, 0, (int) $accessUrl->getId());
        $repo->touchOnlineSession($staying, '127.0.0.1', 1, 0, (int) $accessUrl->getId());

        $repo->leaveCourse($leaving->getId());

        $conn = $this->getEntityManager()->getConnection();
        $this->assertSame(0, (int) $conn->fetchOne('SELECT c_id FROM track_e_online WHERE login_user_id = ?', [$leaving->getId()]));
        $this->assertSame(1, (int) $conn->fetchOne('SELECT c_id FROM track_e_online WHERE login_user_id = ?', [$staying->getId()]));
    }
}
