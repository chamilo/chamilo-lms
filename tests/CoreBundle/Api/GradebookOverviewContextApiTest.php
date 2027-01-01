<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelItem;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The gradebook overview is how a learner or teacher opens a category. These tests pin which
 * categories may be opened (and which answer a refusal without disclosing anything), the trail shown
 * to get back up, and whether a learner is handed the link to the activity behind a grade.
 */
final class GradebookOverviewContextApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    private const TYPE_EXERCISE = 1;

    /**
     * @return array{course: Course, otherCourse: Course, teacher: User, student: User, otherTeacher: User, client: Client, otherClient: Client, rootId: int, unitId: int, otherUnitId: int, quizId: int}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Ctx '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $otherCourse = $this->createCourse('Gb Ctx Other '.$suffix);
        $otherCourse->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('gb_ctx_teacher_'.$suffix);
        $otherTeacher = $this->createUser('gb_ctx_other_'.$suffix);
        $student = $this->createUser('gb_ctx_student_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $otherCourse->addUserAsTeacher($otherTeacher);
        $courseRepo->update($course);
        $courseRepo->update($otherCourse);

        $client = $this->gbClient($teacher);
        $rootId = $this->gbInitialize($client, $course);
        $unitId = $this->category($client, $course, ['action' => 'create', 'title' => 'Unit']);
        $quiz = $this->createQuiz($course, $teacher);
        $this->gbPost($client, '/api/gradebook/links/action', $course, [
            'action' => 'create',
            'categoryId' => $unitId,
            'type' => self::TYPE_EXERCISE,
            'refId' => $quiz->getIid(),
            'weight' => 50,
            'minScore' => 0,
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $course)['linkCsrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        $otherClient = $this->gbClient($otherTeacher);
        $this->gbInitialize($otherClient, $otherCourse);
        $otherUnitId = $this->category($otherClient, $otherCourse, ['action' => 'create', 'title' => 'Foreign unit']);

        return compact('course', 'otherCourse', 'teacher', 'student', 'otherTeacher', 'client', 'otherClient', 'rootId', 'unitId', 'otherUnitId') + ['quizId' => (int) $quiz->getIid()];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function category(Client $client, Course $course, array $payload): int
    {
        $id = $this->gbPost($client, '/api/gradebook/categories/action', $course, $payload + [
            'weight' => 50,
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $course)['csrfToken'],
        ])['categoryId'];
        $this->assertResponseIsSuccessful();

        return $id;
    }

    private function createQuiz(Course $course, User $creator): CQuiz
    {
        /** @var CQuizRepository $repo */
        $repo = self::getContainer()->get(CQuizRepository::class);
        $course = $this->getCourse($course->getId());
        $quiz = (new CQuiz())
            ->setTitle('Ctx quiz')
            ->setParent($course)
            ->setCreator($this->getUser($creator->getUsername()))
            ->addCourseLink($course)
        ;
        $repo->create($quiz);

        return $quiz;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function open(array $ctx, Client $client, int $categoryId): array
    {
        return $this->gbGet($client, '/api/gradebook/overview', $ctx['course'], ['categoryId' => $categoryId]);
    }

    public function testATeacherOpensASubCategoryAndSeesItsContentAndTrail(): void
    {
        $ctx = $this->bootstrap('open');

        $data = $this->open($ctx, $ctx['client'], $ctx['unitId']);

        $this->assertResponseIsSuccessful();
        $this->assertSame($ctx['unitId'], $data['currentCategory']['id']);
        $this->assertSame(['Ctx quiz'], array_column(array_filter($data['items'], static fn (array $i): bool => 'link' === $i['kind']), 'title'));
        $this->assertNotEmpty($data['categoryTrail'], 'The way back up to the root is shown.');
        $this->assertContains('Unit', array_column($data['categoryOptions'], 'title') ?: array_column($data['categoryOptions'], 'label'), 'The category picker lists the sub-category.');
    }

    public function testATeacherGetsTheActivitiesOfEachSubCategoryWithTheListItIsIn(): void
    {
        $this->gbSetSetting('skill.allow_skill_rel_items', 'true');
        $ctx = $this->bootstrap('children');
        $em = $this->getEntityManager();
        $skill = (new Skill())->setTitle('Reading')->setShortCode('READ')->setDescription('')->setIcon('')->setCriteria('')->setAccessUrlId((int) $this->getAccessUrl()->getId());
        $em->persist($skill);
        $em->persist((new SkillRelItem())
            ->setSkill($skill)
            ->setItemType(1)
            ->setItemId($ctx['quizId'])
            ->setObtainConditions('')
            ->setRequiresValidation(false)
            ->setIsReal(false)
            ->setCourseId((int) $ctx['course']->getId())
            ->setCreatedBy((int) $ctx['teacher']->getId())
            ->setUpdatedBy((int) $ctx['teacher']->getId()));
        $em->flush();

        $unit = $this->open($ctx, $ctx['client'], $ctx['rootId'])['items'][0];

        $this->assertSame('Unit', $unit['title']);
        $this->assertSame(['Ctx quiz'], array_column($unit['children'], 'title'));
        $this->assertSame(['Reading'], $unit['children'][0]['skills']);

        $learnerUnit = $this->open($ctx, $this->gbClient($ctx['student']), $ctx['rootId'])['items'][0];
        $this->assertSame(['Ctx quiz'], array_column($learnerUnit['children'], 'title'));
        $this->assertSame([], $learnerUnit['children'][0]['children'] ?? [], 'Only one level, like the list.');
    }

    public function testAnUnknownCategoryIsNotFound(): void
    {
        $ctx = $this->bootstrap('unknown');

        $this->open($ctx, $ctx['client'], 999999);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testACategoryOfAnotherCourseCannotBeOpenedThroughThisOne(): void
    {
        $ctx = $this->bootstrap('foreign');

        $data = $this->open($ctx, $ctx['client'], $ctx['otherUnitId']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertStringNotContainsString('Foreign unit', json_encode($data));
    }

    public function testAHiddenCategoryIsOnlyOpenForTeachers(): void
    {
        $ctx = $this->bootstrap('hidden');
        $this->gbPost($ctx['client'], '/api/gradebook/categories/action', $ctx['course'], [
            'action' => 'set_visibility',
            'categoryId' => $ctx['unitId'],
            'visible' => false,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->open($ctx, $ctx['client'], $ctx['unitId']);
        $this->assertResponseIsSuccessful();

        $learner = $this->gbClient($ctx['student']);
        $this->open($ctx, $learner, $ctx['unitId']);

        $this->assertResponseStatusCodeSame(403, 'A learner cannot open a category the teacher has hidden.');
    }

    public function testALearnerIsOnlyGivenTheLinkToTheActivityWhenThePlatformAllowsIt(): void
    {
        $ctx = $this->bootstrap('url');
        $learner = $this->gbClient($ctx['student']);
        $linkOf = fn (): array => array_values(array_filter($this->open($ctx, $learner, $ctx['unitId'])['items'], static fn (array $i): bool => 'link' === $i['kind']))[0];
        // A new gradebook starts hidden from learners.
        $this->gbPost($ctx['client'], '/api/gradebook/categories/action', $ctx['course'], [
            'action' => 'set_visibility',
            'categoryId' => $ctx['unitId'],
            'visible' => true,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['csrfToken'],
        ]);

        $this->assertNotEmpty($linkOf()['url'] ?? null, 'By default the learner can follow the link to the test.');
        $this->assertFalse($linkOf()['hasResult'], 'No attempt yet.');

        $this->gbSetSetting('gradebook.gradebook_hide_link_to_item_for_student', 'true');

        $this->assertNull($linkOf()['url'], 'Hidden from learners when the platform says so.');
    }
}
