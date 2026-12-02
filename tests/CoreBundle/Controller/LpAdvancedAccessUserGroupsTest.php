<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const STDERR;

/**
 * The classes subscribed to a learning path are links of its resource node to the usergroup: saved, read back
 * and removed through the advanced access endpoints, per course and session context, by the teachers only.
 */
class LpAdvancedAccessUserGroupsTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTheTeacherSavesReadsAndRemovesTheClassesOfThePath(): void
    {
        [$client, $teacher, $course, $lp, $class] = $this->setUp3();
        $client->loginUser($teacher);

        $this->assertSame([['id' => $class->getId(), 'title' => 'lpag_class', 'selected' => false]], $this->userGroups($client, $course, $lp));

        $this->post($client, $course, $lp, [(int) $class->getId()]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $this->linkCount($lp, $class));
        $this->assertTrue($this->userGroups($client, $course, $lp)[0]['selected']);

        // Saving the same selection again must not duplicate the link.
        $this->post($client, $course, $lp, [(int) $class->getId()]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $this->linkCount($lp, $class));

        $this->post($client, $course, $lp, []);
        $this->assertResponseIsSuccessful();
        fwrite(STDERR, json_encode($this->getEntityManager()->getConnection()->fetchAllAssociative('SELECT rl.id, rl.usergroup_id, rl.deleted_at FROM resource_link rl INNER JOIN c_lp lp ON lp.resource_node_id=rl.resource_node_id WHERE lp.iid = ?', [$lp->getIid()]))."\n");
        $this->assertSame(0, $this->linkCount($lp, $class));
        $this->assertFalse($this->userGroups($client, $course, $lp)[0]['selected']);
    }

    public function testTheSelectionIsPerSessionContext(): void
    {
        [$client, $teacher, $course, $lp, $class] = $this->setUp3();
        $session = $this->createSession('lpag_session');
        // A request that names a session must name one that contains the course.
        $session->addCourse($course);
        self::getContainer()->get(SessionRepository::class)->update($session);
        // Entering a session needs a role in it: the platform administrator has one everywhere.
        $client->loginUser($this->getAdmin());

        $this->post($client, $course, $lp, [(int) $class->getId()], (int) $session->getId());
        $this->assertResponseIsSuccessful();

        $this->assertTrue($this->userGroups($client, $course, $lp, $session->getId())[0]['selected']);
        $this->assertFalse($this->userGroups($client, $course, $lp)[0]['selected']);
        $this->assertSame(1, (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM resource_link WHERE usergroup_id = ? AND session_id = ? AND deleted_at IS NULL',
            [$class->getId(), $session->getId()]
        ));
    }

    public function testAStudentCannotSaveAndAClassOfAnotherCourseIsRefused(): void
    {
        [$client, $teacher, $course, $lp, $class] = $this->setUp3();
        $outside = (new Usergroup())->setTitle('lpag_outside')->setDescription('d')->setCreator($teacher)->addAccessUrl($this->getAccessUrl());
        $this->getEntityManager()->persist($outside);
        $this->getEntityManager()->flush();

        $client->loginUser($this->getUser('lpag_student'));
        $this->post($client, $course, $lp, [(int) $class->getId()]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->linkCount($lp, $class));

        $client->loginUser($teacher);
        $this->post($client, $course, $lp, [(int) $outside->getId()]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->linkCount($lp, $outside));
    }

    public function testNothingIsSavedWhenTheClassSubscriptionIsDisabled(): void
    {
        [$client, $teacher, $course, $lp, $class] = $this->setUp3(enabled: false);
        $client->loginUser($teacher);

        $this->post($client, $course, $lp, [(int) $class->getId()]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->linkCount($lp, $class));
    }

    /**
     * @return array{0: KernelBrowser, 1: User, 2: Course, 3: CLp, 4: Usergroup}
     */
    private function setUp3(bool $enabled = true): array
    {
        $client = static::createClient();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('lp.allow_lp_subscription_to_usergroups', $enabled ? 'true' : 'false')
        ;

        $teacher = $this->createUser('lpag_teacher');
        $student = $this->createUser('lpag_student');
        $course = $this->createCourse('lpag course');
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $lp = (new CLp())
            ->setTitle('lpag lp')
            ->setTheme('chamilo')
            ->setAuthor('author')
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        $class = $this->createUserGroup('lpag_class');
        $this->getEntityManager()->getConnection()->insert('usergroup_rel_course', [
            'usergroup_id' => $class->getId(),
            'course_id' => $course->getId(),
        ]);

        return [$client, $teacher, $course, $lp, $class];
    }

    /**
     * @param list<int> $ids
     */
    private function post(KernelBrowser $client, Course $course, CLp $lp, array $ids, int $sessionId = 0): void
    {
        $client->request(
            'POST',
            '/resources/lp/'.$lp->getIid().'/advanced-access/usergroups?cid='.$course->getId().($sessionId ? '&sid='.$sessionId : ''),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            json_encode(['selectedUserGroupIds' => $ids]),
        );
    }

    /**
     * @return list<array{id: int, title: string, selected: bool}>
     */
    private function userGroups(KernelBrowser $client, Course $course, CLp $lp, int $sessionId = 0): array
    {
        $client->request('GET', '/resources/lp/'.$lp->getIid().'/advanced-access-data?cid='.$course->getId().($sessionId ? '&sid='.$sessionId : ''));
        $this->assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true)['userGroups'];
    }

    private function linkCount(CLp $lp, Usergroup $class): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM resource_link rl INNER JOIN c_lp lp ON lp.resource_node_id = rl.resource_node_id WHERE lp.iid = ? AND rl.usergroup_id = ? AND rl.deleted_at IS NULL',
            [$lp->getIid(), $class->getId()]
        );
    }
}
