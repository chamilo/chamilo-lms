<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use SkillRelUserModel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The acquired skills of users (inc/lib/SkillRelUserModel.php): users who acquired some skills and skills acquired
 * by a user, optionally within a course and session.
 */
final class SkillRelUserModelTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function user(): int
    {
        return (int) $this->createUser('sru_'.(++$this->seq).'_'.uniqid())->getId();
    }

    private function skill(): int
    {
        $this->conn->insert('skill', [
            'title' => 'sru_skill_'.(++$this->seq),
            'short_code' => 'sru',
            'description' => '',
            'access_url_id' => 1,
            'icon' => '',
            'status' => 1,
            'acquirable' => 1,
            'updated_at' => '2020-01-01 00:00:00',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function acquired(int $userId, int $skillId, int $status = SkillRelUser::STATUS_ACQUIRED, ?int $courseId = null, ?int $sessionId = null): void
    {
        $this->conn->insert('skill_rel_user', [
            'user_id' => $userId,
            'skill_id' => $skillId,
            'course_id' => $courseId,
            'session_id' => $sessionId,
            'status' => $status,
            'acquired_skill_at' => '2020-01-01 00:00:00',
            'validation_status' => 0,
            'argumentation' => '',
            'argumentation_author_id' => 0,
        ]);
    }

    public function testUsersBySkillsAreThoseWhoAcquiredAnyOfTheGivenSkills(): void
    {
        $a = $this->skill();
        $b = $this->skill();
        $c = $this->skill();
        $u1 = $this->user();
        $u2 = $this->user();
        $u3 = $this->user();
        $u4 = $this->user();
        $this->acquired($u1, $a);
        $this->acquired($u2, $b);
        $this->acquired($u3, $a, SkillRelUser::STATUS_REMOVED);
        $this->acquired($u4, $c);

        $rows = (new SkillRelUserModel())->getUserBySkills([$a, (string) $b]);

        self::assertEqualsCanonicalizing([$u1, $u2], array_map('intval', array_column($rows, 'user_id')));
        self::assertSame(['user_id'], array_keys($rows[0]));
        self::assertSame([], (new SkillRelUserModel())->getUserBySkills([]));
    }

    public function testUserSkillsKeepOnlyTheAcquiredOnesOfThatUser(): void
    {
        $a = $this->skill();
        $b = $this->skill();
        $c = $this->skill();
        $user = $this->user();
        $other = $this->user();
        $this->acquired($user, $a);
        $this->acquired($user, $b, SkillRelUser::STATUS_REMOVED);
        $this->acquired($other, $c);

        $rows = (new SkillRelUserModel())->getUserSkills($user);

        self::assertSame([$a], array_map('intval', array_column($rows, 'skill_id')));
        self::assertSame(['skill_id'], array_keys($rows[0]));
        self::assertSame([], (new SkillRelUserModel())->getUserSkills(0));
    }

    public function testUserSkillsInACourseWithoutSessionOnlyMatchCourseLevelSkills(): void
    {
        $courseSkill = $this->skill();
        $sessionSkill = $this->skill();
        $otherCourseSkill = $this->skill();
        $noCourseSkill = $this->skill();
        $user = $this->user();
        $session = (int) $this->createSession('sru_session')->getId();
        $this->acquired($user, $courseSkill, SkillRelUser::STATUS_ACQUIRED, 1, null);
        $this->acquired($user, $sessionSkill, SkillRelUser::STATUS_ACQUIRED, 1, $session);
        $this->acquired($user, $otherCourseSkill, SkillRelUser::STATUS_ACQUIRED, 2, null);
        $this->acquired($user, $noCourseSkill);

        $model = new SkillRelUserModel();

        self::assertSame([$courseSkill], array_map('intval', array_column($model->getUserSkills($user, 1), 'skill_id')));
        self::assertSame([$sessionSkill], array_map('intval', array_column($model->getUserSkills($user, 1, $session), 'skill_id')));
        self::assertEqualsCanonicalizing(
            [$courseSkill, $sessionSkill, $otherCourseSkill, $noCourseSkill],
            array_map('intval', array_column($model->getUserSkills($user), 'skill_id'))
        );
        // A session without a course does not restrict anything.
        self::assertCount(4, $model->getUserSkills($user, 0, $session));
    }
}
