<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;

/**
 * Fixtures and requests shared by the tests of the exercise question editor.
 */
trait ExerciseQuestionEditorApiTestTrait
{
    /**
     * @return array{course: Course, teacher: User, learner: User, quiz: CQuiz}
     */
    private function createContext(string $prefix): array
    {
        $course = $this->createCourse('Question editor '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser($prefix.'_learner');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $quiz = (new CQuiz())
            ->setTitle('Editor exercise '.$prefix)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->setMaxAttempt(0)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $this->getEntityManager()->getRepository(CQuiz::class)->create($quiz);

        return ['course' => $course, 'teacher' => $teacher, 'learner' => $learner, 'quiz' => $quiz];
    }

    /**
     * Saves a question of the exercise as its teacher: a new one, or the given one.
     *
     * @param array{course: Course, teacher: User, learner: User, quiz: CQuiz} $f
     * @param array<string, mixed>                                             $payload
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function save(array $f, array $payload, ?int $questionId = null): array
    {
        return $this->post($f['teacher'], $f['course'], '/api/exercise/questions/'.$f['quiz']->getIid().'/editor'.(null !== $questionId ? '/'.$questionId : ''), $payload);
    }

    private function category(Course $course, string $title): CQuizQuestionCategory
    {
        $category = (new CQuizQuestionCategory())->setTitle($title)->setDescription('')->setCreator($this->getAdmin())->setParent($course)->addCourseLink($course);
        $this->getEntityManager()->getRepository(CQuizQuestionCategory::class)->create($category);

        return $category;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function post(User $user, Course $course, string $url, array $payload): array
    {
        return $this->send($user, $course, 'POST', $url, ['json' => $payload]);
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    private function get(User $user, Course $course, string $url): array
    {
        return $this->send($user, $course, 'GET', $url, []);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function send(User $user, Course $course, string $method, string $url, array $options): array
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request($method, $url.(str_contains($url, '?') ? '&' : '?').'cid='.$course->getId().'&sid=0&gid=0', $options);
        $status = $response->getStatusCode();

        return ['status' => $status, 'data' => $response->toArray(false)];
    }

    private function question(int $id): CQuizQuestion
    {
        $em = $this->getEntityManager();
        $em->clear();
        $question = $em->find(CQuizQuestion::class, $id);
        $this->assertNotNull($question);

        return $question;
    }

    /**
     * @return list<CQuizAnswer>
     */
    private function answersOf(CQuizQuestion $question): array
    {
        return $this->getEntityManager()->getRepository(CQuizAnswer::class)->findBy(['question' => $question], ['position' => 'ASC', 'iid' => 'ASC']);
    }

    /**
     * @return list<CQuizRelQuestion>
     */
    private function relations(CQuiz $quiz): array
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(CQuizRelQuestion::class)->findBy(['quiz' => (int) $quiz->getIid()], ['questionOrder' => 'ASC']);
    }

    private function questionCount(CQuiz $quiz): int
    {
        return \count($this->relations($quiz));
    }

    private function relationCount(CQuiz $quiz, CQuizQuestion $question): int
    {
        return \count(array_filter($this->relations($quiz), static fn (CQuizRelQuestion $r): bool => (int) $r->getQuestion()->getIid() === (int) $question->getIid()));
    }

    private function relationCountAny(int $questionId): int
    {
        $em = $this->getEntityManager();
        $em->clear();

        return (int) $em->createQuery('SELECT COUNT(r.iid) FROM '.CQuizRelQuestion::class.' r WHERE IDENTITY(r.question) = :q')->setParameter('q', $questionId)->getSingleScalarResult();
    }
}
