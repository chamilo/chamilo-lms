<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * An automation publishes only what its teacher may publish in the tool itself.
 */
final class CourseAutomationVisibilityApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testARestrictedTestIsNeitherConfiguredNorPublished(): void
    {
        $teacher = $this->createUser('automation_teacher');
        $course = $this->createCourse('Automation');
        $course->setVisibility(Course::REGISTERED)->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $linkIds = [];
        foreach (['First', 'Second'] as $title) {
            $quiz = (new CQuiz())
                ->setTitle($title)
                ->setCreator($this->getUser('admin'))
                ->setParent($course)
                ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_DRAFT)
            ;
            self::getContainer()->get(CQuizRepository::class)->create($quiz);
            $linkIds[] = (int) $quiz->getResourceNode()->getResourceLinks()->first()->getId();
        }
        $token = $this->getUserTokenFromUser($teacher);
        $post = fn (string $path, array $json): array => $this->createClientWithCredentials($token)
            ->request('POST', '/api/course-automation/'.$path.'?cid='.$course->getId(), ['json' => $json + ['eventType' => 'start']])
            ->toArray(false)
        ;

        $post('actions', ['actionType' => 'publish_resources', 'targetIds' => [$linkIds[0]]]);
        $this->assertResponseIsSuccessful();

        self::getContainer()->get(SettingsManager::class)->updateSetting('exercise.limit_exercise_teacher_access', 'true');
        $post('actions', ['actionType' => 'publish_resources', 'targetIds' => [$linkIds[1]]]);
        $this->assertResponseStatusCodeSame(403);

        $result = $post('execute', []);
        $this->assertSame([0, 1], [$result['executed'], $result['failed']]);
        $em = $this->getEntityManager();
        $em->clear();
        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $em->find(ResourceLink::class, $linkIds[0])->getVisibility());

        self::getContainer()->get(SettingsManager::class)->updateSetting('exercise.limit_exercise_teacher_access', 'false');
        $this->assertSame(1, $post('execute', [])['executed']);
        $em = $this->getEntityManager();
        $em->clear();
        $this->assertSame(ResourceLink::VISIBILITY_PUBLISHED, $em->find(ResourceLink::class, $linkIds[0])->getVisibility());
    }
}
