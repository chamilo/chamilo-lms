<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\State\Exercise;

use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Component\HttpFoundation\Response;

final class ExerciseResultAiDisclosureApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testSavedAiCorrectionIsDisclosedToTheLearner(): void
    {
        $setting = 'ai_helpers.disclose_ai_assistance';
        $settings = self::getContainer()->get(SettingsManager::class);
        $originalValue = $settings->getSetting($setting, true);
        $settings->updateSetting($setting, 'true');

        try {
            $em = $this->getEntityManager();
            $course = $this->createCourse('AI correction disclosure QA');
            $learner = $this->createUser('ai_disclosure_learner');
            $teacher = $this->createUser('ai_disclosure_teacher', '', '', 'ROLE_TEACHER');
            $course->addUserAsStudent($learner);
            $course->addUserAsTeacher($teacher);
            $em->flush();

            $quiz = (new CQuiz())
                ->setTitle('AI correction disclosure QA')
                ->setResultsDisabled(0)
                ->setFeedbackType(1)
                ->setCreator($this->getAdmin())
                ->setParent($course)
                ->addCourseLink($course)
            ;
            self::getContainer()->get(CQuizRepository::class)->create($quiz);

            $question = (new CQuizQuestion())
                ->setQuestion('Explain how a database works.')
                ->setType(5)
                ->setLevel(1)
                ->setPosition(1)
                ->setExtra('')
                ->setPonderation(10.0)
                ->setCreator($this->getAdmin())
                ->setParent($course)
                ->addCourseLink($course)
            ;
            self::getContainer()->get(CQuizQuestionRepository::class)->create($question);
            $em->persist(
                (new CQuizRelQuestion())
                    ->setQuiz($quiz)
                    ->setQuestion($question)
                    ->setQuestionOrder(1)
            );
            $attempt = (new TrackEExercise())
                ->setUser($learner)
                ->setCourse($course)
                ->setQuiz($quiz)
                ->setStatus('completed')
                ->setScore(0.0)
                ->setMaxScore(10.0)
                ->setDataTracking((string) $question->getIid())
                ->setQuestionsToCheck((string) $question->getIid())
                ->setUserIp('127.0.0.1')
                ->setOrigLpId(0)
                ->setOrigLpItemId(0)
                ->setOrigLpItemViewId(0)
            ;
            $em->persist($attempt);
            $em->persist(
                (new TrackEAttempt())
                    ->setTrackEExercise($attempt)
                    ->setUser($learner)
                    ->setQuestionId((int) $question->getIid())
                    ->setAnswer('A database stores structured data.')
                    ->setPosition(0)
                    ->setMarks(0.0)
                    ->setTeacherComment('')
                    ->setTms(new DateTime())
                    ->setSecondsSpent(0)
            );
            $em->flush();

            $base = '/api/exercise/runtime/'.$quiz->getIid().'/attempt/'.$attempt->getExeId();
            $query = '?cid='.$course->getId().'&sid=0';
            $questionId = (int) $question->getIid();
            $teacherToken = $this->getUserTokenFromUser($teacher);
            $learnerToken = $this->getUserTokenFromUser($learner);

            $manual = [
                'questionId' => $questionId,
                'marks' => 8.0,
                'teacherComment' => 'Manual feedback',
                'final' => true,
            ];
            $this->saveCorrection($teacherToken, $base.'/correction'.$query, $manual);
            $this->assertFalse($this->readAttempt($learnerToken, $base.'/result'.$query)['aiAssisted']);

            $assisted = $manual;
            $assisted['teacherComment'] = 'Reviewed AI feedback';
            $assisted['aiAssisted'] = true;
            $this->saveCorrection($teacherToken, $base.'/correction'.$query, $assisted);
            $this->assertTrue($this->readAttempt($learnerToken, $base.'/result'.$query)['aiAssisted']);

            // A later manual correction must not clear the attempt-level history.
            $this->saveCorrection($teacherToken, $base.'/correction'.$query, $manual);
            $this->assertTrue($this->readAttempt($learnerToken, $base.'/result'.$query)['aiAssisted']);

            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, 'false');
            $this->assertFalse($this->readAttempt($learnerToken, $base.'/result'.$query)['aiAssisted']);
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, $originalValue);
        }
    }

    private function saveCorrection(string $token, string $url, array $payload): void
    {
        $response = $this->createClientWithCredentials($token)->request('POST', $url, ['json' => $payload]);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertTrue($response->toArray()['success']);
    }

    private function readAttempt(string $token, string $url): array
    {
        $response = $this->createClientWithCredentials($token)->request('GET', $url);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        return $response->toArray()['attempt'];
    }
}
