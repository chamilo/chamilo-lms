<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The exercise settings form is the only way a teacher creates or reconfigures a test: what it stores decides how every
 * learner is examined, so out-of-range values must be normalised instead of stored, and learners must never reach it.
 */
final class ExerciseConfigurationApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCreateFormIsServedToTheTeacherWithItsDefaults(): void
    {
        [$course, $teacher] = $this->createContext('cfg_get');

        $data = $this->request($teacher, 'GET', '/api/exercise/configuration?cid='.$course->getId().'&sid=0')->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertSame('create', $data['mode']);
        $this->assertTrue($data['canCreate']);
        $this->assertFalse($data['canEdit']);
        $this->assertSame(1, $data['questionSelectionType']);
        $this->assertSame('', $data['title']);
        $this->assertArrayHasKey('settings', $data);
        $this->assertArrayHasKey('options', $data);
    }

    public function testLearnerCanNeitherReadNorWriteTheConfiguration(): void
    {
        [$course, , $learner] = $this->createContext('cfg_stu');
        $quiz = $this->newQuiz($course, 'Learner target');
        $query = '?cid='.$course->getId().'&sid=0';

        $this->request($learner, 'GET', '/api/exercise/configuration'.$query);
        $this->assertResponseStatusCodeSame(403);

        $this->request($learner, 'POST', '/api/exercise/configuration'.$query, ['title' => 'Sneaky']);
        $this->assertResponseStatusCodeSame(403);

        $this->request($learner, 'PATCH', '/api/exercise/configuration/'.$quiz->getIid().$query, ['title' => 'Sneaky']);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame('Learner target', $this->reload((int) $quiz->getIid())->getTitle());
    }

    public function testCreatePersistsTheExerciseInTheCourse(): void
    {
        [$course, $teacher] = $this->createContext('cfg_new');

        $data = $this->request($teacher, 'POST', '/api/exercise/configuration?cid='.$course->getId().'&sid=0', [
            'title' => '  Final test  ',
            'description' => 'Read the questions',
            'type' => CQuiz::ALL_ON_ONE_PAGE,
            'maxAttempt' => 3,
            'passPercentage' => 60,
            'language' => '',
        ])->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertSame('edit', $data['mode']);
        $this->assertGreaterThan(0, $data['exerciseId']);
        $quiz = $this->reload((int) $data['exerciseId']);
        $this->assertSame('Final test', $quiz->getTitle());
        $this->assertSame(CQuiz::ALL_ON_ONE_PAGE, $quiz->getType());
        $this->assertSame(3, $quiz->getMaxAttempt());
        $this->assertSame(60, $quiz->getPassPercentage());
        $this->assertNotNull(self::getContainer()->get(CQuizRepository::class)->findInCourseContext((int) $quiz->getIid(), $course, null));
    }

    public function testAnExerciseWithoutAVisibleTitleIsRefused(): void
    {
        [$course, $teacher] = $this->createContext('cfg_blank');
        $before = $this->countQuizzes($course);

        foreach (['', '   ', '<p> </p>'] as $title) {
            $this->request($teacher, 'POST', '/api/exercise/configuration?cid='.$course->getId().'&sid=0', ['title' => $title]);
            $this->assertResponseStatusCodeSame(400, 'Title "'.$title.'" must be refused.');
        }

        $this->assertSame($before, $this->countQuizzes($course));
    }

    public function testOutOfRangeValuesAreNormalisedBeforeBeingStored(): void
    {
        [$course, $teacher] = $this->createContext('cfg_norm');
        $quiz = $this->newQuiz($course, 'Normalised');

        $this->request($teacher, 'PATCH', '/api/exercise/configuration/'.$quiz->getIid().'?cid='.$course->getId().'&sid=0', [
            'title' => 'Normalised',
            'type' => 99,
            'passPercentage' => 250,
            'maxAttempt' => -4,
            'feedbackType' => 77,
            'resultsDisabled' => 55,
            'questionSelectionType' => 42,
            'language' => '',
        ]);

        $this->assertResponseIsSuccessful();
        $stored = $this->reload((int) $quiz->getIid());
        $this->assertSame(CQuiz::ONE_PER_PAGE, $stored->getType(), 'An unknown page layout falls back to one question per page.');
        $this->assertSame(100, $stored->getPassPercentage());
        $this->assertSame(0, $stored->getMaxAttempt());
        $this->assertSame(0, $stored->getFeedbackType());
        $this->assertSame(0, $stored->getResultsDisabled());
        $this->assertSame(1, $stored->getQuestionSelectionType());
    }

    public function testRandomQuestionCountOnlyAppliesToRandomSelection(): void
    {
        [$course, $teacher] = $this->createContext('cfg_rand');
        $quiz = $this->newQuiz($course, 'Random');
        $url = '/api/exercise/configuration/'.$quiz->getIid().'?cid='.$course->getId().'&sid=0';

        $this->request($teacher, 'PATCH', $url, ['title' => 'Random', 'questionSelectionType' => 2, 'random' => 5, 'randomByCategory' => 1, 'language' => '']);
        $this->assertResponseIsSuccessful();
        $this->assertSame(5, (int) $this->reload((int) $quiz->getIid())->getRandom());

        $this->request($teacher, 'PATCH', $url, ['title' => 'Random', 'questionSelectionType' => 1, 'random' => 5, 'randomByCategory' => 1, 'language' => '']);
        $this->assertResponseIsSuccessful();
        $stored = $this->reload((int) $quiz->getIid());
        $this->assertSame(0, (int) $stored->getRandom(), 'A fixed selection must drop a leftover random count.');
        $this->assertSame(0, $stored->getRandomByCategory());
    }

    public function testStartAfterEndIsRefusedAndNothingIsChanged(): void
    {
        [$course, $teacher] = $this->createContext('cfg_dates');
        $quiz = $this->newQuiz($course, 'Dated');
        $url = '/api/exercise/configuration/'.$quiz->getIid().'?cid='.$course->getId().'&sid=0';

        $this->request($teacher, 'PATCH', $url, ['title' => 'Changed', 'startTime' => '2030-02-01T10:00:00', 'endTime' => '2030-01-01T10:00:00', 'language' => '']);
        $this->assertResponseStatusCodeSame(400);

        $this->request($teacher, 'PATCH', $url, ['title' => 'Changed', 'startTime' => 'not a date', 'language' => '']);
        $this->assertResponseStatusCodeSame(400);

        $stored = $this->reload((int) $quiz->getIid());
        $this->assertSame('Dated', $stored->getTitle());
        $this->assertNull($stored->getStartTime());
    }

    public function testValidDatesAreStoredAndServedBackOnTheEditForm(): void
    {
        [$course, $teacher] = $this->createContext('cfg_dok');
        $quiz = $this->newQuiz($course, 'Window');
        $query = '?cid='.$course->getId().'&sid=0';

        $this->request($teacher, 'PATCH', '/api/exercise/configuration/'.$quiz->getIid().$query, [
            'title' => 'Window',
            'startTime' => '2030-01-01T10:00:00+00:00',
            'endTime' => '2030-01-02T10:00:00+00:00',
            'notifications' => [1, 3, 3, 9],
            'language' => '',
        ]);
        $this->assertResponseIsSuccessful();

        $stored = $this->reload((int) $quiz->getIid());
        $this->assertSame('2030-01-01', $stored->getStartTime()?->format('Y-m-d'));
        $this->assertSame('1,3', $stored->getNotifications(), 'Unknown notification codes and duplicates are dropped.');

        $form = $this->request($teacher, 'GET', '/api/exercise/configuration/'.$quiz->getIid().$query)->toArray();
        $this->assertSame('edit', $form['mode']);
        $this->assertTrue($form['canEdit']);
        $this->assertSame('Window', $form['title']);
        $this->assertNotEmpty($form['startTime']);
    }

    public function testAnExerciseOfAnotherCourseCannotBeReadOrEdited(): void
    {
        [$course, $teacher] = $this->createContext('cfg_own');
        [$otherCourse] = $this->createContext('cfg_oth');
        $foreign = $this->newQuiz($otherCourse, 'Foreign');
        $query = '?cid='.$course->getId().'&sid=0';

        $this->request($teacher, 'GET', '/api/exercise/configuration/'.$foreign->getIid().$query);
        $this->assertResponseStatusCodeSame(404);

        $this->request($teacher, 'PATCH', '/api/exercise/configuration/'.$foreign->getIid().$query, ['title' => 'Hijacked', 'language' => '']);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame('Foreign', $this->reload((int) $foreign->getIid())->getTitle());
    }

    public function testAnUnknownCategoryIsRefused(): void
    {
        [$course, $teacher] = $this->createContext('cfg_cat');

        $this->request($teacher, 'POST', '/api/exercise/configuration?cid='.$course->getId().'&sid=0', ['title' => 'Categorised', 'categoryId' => 999999, 'language' => '']);

        $this->assertResponseStatusCodeSame(400);
    }

    /**
     * @return array{0: Course, 1: User, 2: User}
     */
    private function createContext(string $prefix): array
    {
        $course = $this->createCourse('Exercise cfg '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser($prefix.'_learner');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return [$course, $teacher, $learner];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function request(User $user, string $method, string $url, array $payload = []): ResponseInterface
    {
        $options = [] === $payload ? [] : ['json' => $payload];
        if ('PATCH' === $method) {
            $options['headers'] = ['Content-Type' => 'application/merge-patch+json'];
        }

        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request($method, $url, $options);
    }

    private function newQuiz(Course $course, string $title): CQuiz
    {
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return $quiz;
    }

    private function reload(int $quizId): CQuiz
    {
        $em = $this->getEntityManager();
        $em->clear();
        $quiz = $em->find(CQuiz::class, $quizId);
        $this->assertNotNull($quiz);

        return $quiz;
    }

    private function countQuizzes(Course $course): int
    {
        $em = $this->getEntityManager();
        $em->clear();

        return (int) $em->createQuery('SELECT COUNT(q.iid) FROM '.CQuiz::class.' q JOIN q.resourceNode n JOIN n.resourceLinks l WHERE l.course = :c')
            ->setParameter('c', (int) $course->getId())
            ->getSingleScalarResult()
        ;
    }
}
