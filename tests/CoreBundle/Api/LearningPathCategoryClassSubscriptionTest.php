<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLpCategory;
use Chamilo\CourseBundle\Repository\CLpCategoryRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The classes subscribed to a learning path category are links of its resource node to the usergroup: saved,
 * read back and removed through the subscriptions endpoint by the teachers of the course only.
 */
class LearningPathCategoryClassSubscriptionTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheTeacherSubscribesAndUnsubscribesAClass(): void
    {
        [$course, $category, $class] = $this->scenario();
        $teacherToken = $this->getUserTokenFromUser($this->getUser('lpcs_teacher'));

        $this->patch($teacherToken, $course, $category, [(int) $class->getId()]);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(1, $this->linkCount($category, $class));
        $this->assertSame([$class->getId()], $this->selected($teacherToken, $course, $category));

        // Saving the same selection again must not duplicate the link.
        $this->patch($teacherToken, $course, $category, [(int) $class->getId()]);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(1, $this->linkCount($category, $class));

        $this->patch($teacherToken, $course, $category, []);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(0, $this->linkCount($category, $class));
        $this->assertSame([], $this->selected($teacherToken, $course, $category));
    }

    public function testAStudentCannotSubscribeAClassAndAForeignClassIsRefused(): void
    {
        [$course, $category, $class] = $this->scenario();
        $foreign = (new Usergroup())->setTitle('lpcs_foreign')->setDescription('d')->setCreator($this->getUser('lpcs_teacher'))->addAccessUrl($this->getAccessUrl());
        $this->getEntityManager()->persist($foreign);
        $this->getEntityManager()->flush();

        $this->patch($this->getUserTokenFromUser($this->getUser('lpcs_student')), $course, $category, [(int) $class->getId()]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->linkCount($category, $class));

        $this->patch($this->getUserTokenFromUser($this->getUser('lpcs_teacher')), $course, $category, [(int) $foreign->getId()]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->linkCount($category, $foreign));
    }

    /**
     * @return array{0: Course, 1: CLpCategory, 2: Usergroup}
     */
    private function scenario(): array
    {
        $_SERVER['REMOTE_ADDR'] = 'localhost';
        self::getContainer()->get(SettingsManager::class)->updateSetting('lp.allow_lp_subscription_to_usergroups', 'true');

        $teacher = $this->createUser('lpcs_teacher');
        $student = $this->createUser('lpcs_student');
        $course = $this->createCourse('lpcs course');
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $category = (new CLpCategory())->setTitle('lpcs category')->setParent($course)->setCreator($teacher)->addCourseLink($course);
        self::getContainer()->get(CLpCategoryRepository::class)->create($category);

        $class = $this->createUserGroup('lpcs_class');
        $this->getEntityManager()->getConnection()->insert('usergroup_rel_course', [
            'usergroup_id' => $class->getId(),
            'course_id' => $course->getId(),
        ]);

        return [$course, $category, $class];
    }

    /**
     * @param list<int> $ids
     */
    private function patch(string $token, Course $course, CLpCategory $category, array $ids): void
    {
        $this->createClientWithCredentials($token)->request(
            'PATCH',
            '/api/learning_path_categories/'.$category->getIid().'/subscriptions?cid='.$course->getId(),
            [
                'headers' => ['Content-Type' => 'application/merge-patch+json', 'Sec-Fetch-Site' => 'same-origin'],
                'json' => ['section' => 'usergroups', 'selectedIds' => $ids],
            ]
        );
    }

    /**
     * @return list<int>
     */
    private function selected(string $token, Course $course, CLpCategory $category): array
    {
        $response = $this->createClientWithCredentials($token)->request(
            'GET',
            '/api/learning_path_categories/'.$category->getIid().'/subscriptions?cid='.$course->getId()
        );
        $this->assertResponseIsSuccessful();

        return array_map('intval', json_decode($response->getContent(), true)['selectedUserGroupIds'] ?? []);
    }

    private function linkCount(CLpCategory $category, Usergroup $class): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM resource_link rl INNER JOIN c_lp_category c ON c.resource_node_id = rl.resource_node_id WHERE c.iid = ? AND rl.usergroup_id = ? AND rl.deleted_at IS NULL',
            [$category->getIid(), $class->getId()]
        );
    }
}
