<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * With gradebook.allow_gradebook_stats the Gradebook reads stored scores: they must follow every change of the results.
 */
final class ExerciseGradebookStatisticsApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const FREE_ANSWER = 5;

    private Course $course;
    private User $learner;
    private User $teacher;
    private CQuiz $quiz;
    private int $questionId;
    private int $linkId;

    public function testTheStoredScoreFollowsTheResultsOfTheTest(): void
    {
        $this->createContext('true');

        $attemptId = $this->finishAttempt();
        $this->assertStored([(int) $this->learner->getId() => 0.0], 'The test was finished, and waits for its correction.');

        $url = '/api/exercise/runtime/'.$this->quiz->getIid();
        $correction = ['questionId' => $this->questionId, 'marks' => 8, 'teacherComment' => '', 'final' => true];
        $this->request($this->teacher, $url.'/attempt/'.$attemptId.'/correction', $correction);
        $this->assertStored([(int) $this->learner->getId() => 8.0], 'Corrected');

        $this->request($this->teacher, $url.'/attempt/'.$attemptId.'/question-score', ['marks' => 6] + $correction);
        $this->assertStored([(int) $this->learner->getId() => 6.0], 'Graded by question');

        $this->request($this->teacher, $url.'/attempt/'.$attemptId.'/delete', []);
        $this->assertStored([], 'Deleted');

        $items = $this->request($this->teacher, $url.'/recycle-bin', [], 'GET')['items'];
        $this->request($this->teacher, $url.'/recycle-bin/'.$items[0]['id'].'/restore', []);
        $this->assertStored([(int) $this->learner->getId() => 6.0], 'Restored');

        $this->request($this->teacher, $url.'/attempts/action', ['action' => 'delete_selected', 'attemptIds' => [$attemptId]]);
        $this->assertStored([], 'Deleted from the report');

        $this->finishAttempt();
        $this->assertStored([(int) $this->learner->getId() => 0.0], 'A new attempt');
        $this->request($this->teacher, '/api/exercise/list/action', ['exerciseId' => $this->quiz->getIid(), 'action' => 'clean_results']);
        $this->assertStored([], 'Cleaned');
    }

    public function testNothingIsStoredWhileThePlatformDoesNotUseIt(): void
    {
        $this->createContext('false');

        $this->finishAttempt();

        $this->assertStored([], 'The setting is off.');
    }

    private function createContext(string $allowStats): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('gradebook.allow_gradebook_stats', $allowStats);
        $settings->updateSetting('exercise.limit_exercise_teacher_access', 'false');
        $settings->updateSetting('exercise.disable_clean_exercise_results_for_teachers', 'false');
        $settings->updateSetting('gradebook.gradebook_locking_enabled', 'false');

        $em = $this->getEntityManager();
        $suffix = bin2hex(random_bytes(4));
        $this->course = $this->createCourse('Stored scores '.$suffix);
        $this->learner = $this->createUser('stored_l_'.$suffix);
        $this->teacher = $this->createUser('stored_t_'.$suffix, '', '', 'ROLE_TEACHER');
        $this->course->addUserAsStudent($this->learner);
        $this->course->addUserAsTeacher($this->teacher);

        $this->quiz = (new CQuiz())
            ->setTitle('Stored scores '.$suffix)
            ->setMaxAttempt(0)
            ->setCreator($this->getAdmin())
            ->setParent($this->course)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($this->quiz);
        $question = (new CQuizQuestion())
            ->setQuestion('Explain')
            ->setType(self::FREE_ANSWER)
            ->setPonderation(10.0)
            ->setPosition(1)
            ->setLevel(1)
            ->setCreator($this->getAdmin())
            ->setParent($this->course)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CQuizQuestionRepository::class)->create($question);
        $em->persist((new CQuizRelQuestion())->setQuiz($this->quiz)->setQuestion($question)->setQuestionOrder(1));

        $category = (new GradebookCategory())
            ->setTitle('Gradebook')
            ->setCourse($this->course)
            ->setWeight(100)
            ->setVisible(true)
            ->setLocked(0)
        ;
        $em->persist($category);
        $link = (new GradebookLink())
            ->setType(1)
            ->setResourceNode($this->quiz->getResourceNode())
            ->setCourse($this->course)
            ->setCategory($category)
            ->setWeight(100)
            ->setVisible(1)
            ->setLocked(0)
            ->setCreatedAt(new DateTime())
        ;
        $em->persist($link);
        $em->flush();
        $this->questionId = (int) $question->getIid();
        $this->linkId = (int) $link->getId();
    }

    private function finishAttempt(): int
    {
        $url = '/api/exercise/runtime/'.$this->quiz->getIid().'/attempt';
        $attemptId = (int) $this->request($this->learner, $url, ['exerciseId' => (int) $this->quiz->getIid()])['attemptId'];
        $this->request($this->learner, $url.'/'.$attemptId.'/answer', [
            'questionId' => $this->questionId,
            'answer' => ['text' => 'Because'],
            'navigationAction' => 'finish',
        ]);
        $this->request($this->learner, $url.'/'.$attemptId.'/finish', ['confirmedSavedAnswers' => true]);

        return $attemptId;
    }

    /**
     * @param array<int, float> $expected
     */
    private function assertStored(array $expected, string $message): void
    {
        $em = $this->getEntityManager();
        $em->clear();
        $this->assertEquals($expected, $em->getRepository(GradebookLink::class)->find($this->linkId)->getUserScoreList(), $message);
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array<string, mixed>
     */
    private function request(User $user, string $path, array $json, string $method = 'POST'): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            $method,
            $path.'?cid='.$this->course->getId().'&sid=0&gid=0',
            'GET' === $method ? [] : ['json' => $json],
        );
        $this->assertResponseIsSuccessful($path);

        return $response->toArray();
    }
}
