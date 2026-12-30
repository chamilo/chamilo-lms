<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelItem;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use SkillModel;

/**
 * A course teacher only awards or revokes the skills of their own course, to its own members.
 */
final class SkillAssignmentScopeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private ?string $originalSetting = null;

    protected function setUp(): void
    {
        parent::setUp();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $settings = $container->get(SettingsManager::class);
        $this->originalSetting = (string) $settings->getSetting('skill.allow_skill_rel_items');
        $settings->updateSetting('skill.allow_skill_rel_items', 'true');
    }

    protected function tearDown(): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('skill.allow_skill_rel_items', (string) $this->originalSetting)
        ;
        parent::tearDown();
    }

    public function testSkillOfTheCourseForItsOwnMemberOnly(): void
    {
        $course = $this->createCourse('Skill scope course');
        $other = $this->createCourse('Skill scope other course');
        $member = $this->createUser('skill_scope_member');
        $outsider = $this->createUser('skill_scope_outsider');
        $this->subscribe($member, $course);
        $item = $this->skillItem('linked', $course);
        $foreign = $this->skillItem('foreign', $other);

        $this->assertTrue(SkillModel::canAssignCourseSkill($item->getSkill(), $member, $course, null));
        $this->assertFalse(SkillModel::canAssignCourseSkill($item->getSkill(), $outsider, $course, null));
        $this->assertFalse(SkillModel::canAssignCourseSkill($foreign->getSkill(), $member, $course, null));

        $this->assertTrue(SkillModel::canAssignCourseSkillItem($item, $member, $course, null));
        $this->assertFalse(SkillModel::canAssignCourseSkillItem($item, $outsider, $course, null));
        $this->assertFalse(SkillModel::canAssignCourseSkillItem($foreign, $member, $course, null));
    }

    public function testSessionScope(): void
    {
        $course = $this->createCourse('Skill scope session course');
        $session = $this->createSession('Skill scope session');
        $otherSession = $this->createSession('Skill scope other session');
        $student = $this->createUser('skill_scope_session_student');

        $repo = self::getContainer()->get(SessionRepository::class);
        $session->addCourse($course);
        $repo->update($session);
        $repo->addUserInCourse(Session::STUDENT, $student, $course, $session);
        $repo->update($session);

        $baseItem = $this->skillItem('base', $course);
        $otherItem = $this->skillItem('other_session', $course, $otherSession);

        $this->assertTrue(SkillModel::canAssignCourseSkillItem($baseItem, $student, $course, $session));
        $this->assertFalse(SkillModel::canAssignCourseSkillItem($otherItem, $student, $course, $session));
        $this->assertFalse(SkillModel::canAssignCourseSkillItem($baseItem, $student, $course, $otherSession));
    }

    private function subscribe(User $user, Course $course): void
    {
        $course->addSubscriptionForUser($user, 0, null, 5);
        $this->getEntityManager()->flush();
    }

    private function skillItem(string $name, Course $course, ?Session $session = null): SkillRelItem
    {
        $em = $this->getEntityManager();
        $skill = (new Skill())
            ->setTitle('scope_'.$name)
            ->setShortCode('scope_'.$name)
            ->setDescription('')
            ->setAccessUrlId(1)
            ->setIcon('')
        ;
        $item = (new SkillRelItem())
            ->setItemType(1)
            ->setItemId(1)
            ->setCourseId($course->getId())
            ->setCreatedBy(1)
            ->setUpdatedBy(1)
        ;
        if (null !== $session) {
            $item->setSessionId($session->getId());
        }
        $skill->addItem($item);
        $em->persist($skill);
        $em->persist($item);
        $em->flush();

        return $item;
    }
}
