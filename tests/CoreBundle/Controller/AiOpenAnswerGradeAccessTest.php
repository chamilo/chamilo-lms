<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Grading an open answer with AI sends the learner's answer to an external provider and records
 * an audit entry, so the attempt must belong to the course whose edit right authorized the call.
 * Editing one course must not open the attempts of another course.
 *
 * No AI provider is configured in the test platform, so a request that passes every check ends
 * with "provider not configured" right before the provider call: that is how these tests tell
 * an authorized request from a rejected one without contacting any provider.
 */
final class AiOpenAnswerGradeAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const URI = '/ai/open_answer_grade';
    private const PROVIDER_NOT_CONFIGURED = 'AI provider is not supported or not configured.';

    public function setUp(): void
    {
        parent::setUp();

        $settingsManager = self::getContainer()->get(SettingsManager::class);
        $settingsManager->updateSetting('ai_helpers.enable_ai_helpers', 'true');
        $settingsManager->updateSetting('ai_helpers.open_answers_grader', 'true');
    }

    public function testTeacherOfAnotherCourseCannotGradeTheAttempt(): void
    {
        $victimCourse = $this->createCourse('AI grade victim course');
        [$exeId, $questionId] = $this->createOpenAnswerAttempt($victimCourse, 'ai_grade_victim_learner');

        $attackerCourse = $this->createCourse('AI grade attacker course');
        $attacker = $this->createTeacherOf($attackerCourse, 'ai_grade_attacker');

        $response = $this->grade($attacker, $exeId, $questionId, $attackerCourse);

        $this->assertResponseStatusCodeSame(404);
        $this->assertStringNotContainsString(self::PROVIDER_NOT_CONFIGURED, $response->getContent(false));
    }

    public function testTeacherOfTheAttemptCourseReachesTheProvider(): void
    {
        $course = $this->createCourse('AI grade own course');
        [$exeId, $questionId] = $this->createOpenAnswerAttempt($course, 'ai_grade_own_learner');
        $teacher = $this->createTeacherOf($course, 'ai_grade_own_teacher');

        $response = $this->grade($teacher, $exeId, $questionId, $course);

        $this->assertResponseStatusCodeSame(500);
        $this->assertStringContainsString(self::PROVIDER_NOT_CONFIGURED, $response->getContent(false));
    }

    private function grade(User $user, int $exeId, int $questionId, Course $course): ResponseInterface
    {
        // On 2.0 only the /api firewall reads a bearer token, so this route needs a session.
        $client = self::createClient();
        $client->getKernelBrowser()->loginUser($user);

        return $client->request(
            'POST',
            self::URI,
            [
                'headers' => ['Accept' => 'application/json', 'Sec-Fetch-Site' => 'same-origin'],
                'extra' => [
                    'parameters' => [
                        'exeId' => $exeId,
                        'questionId' => $questionId,
                        'courseId' => $course->getId(),
                    ],
                ],
            ]
        );
    }

    private function createTeacherOf(Course $course, string $username): User
    {
        $teacher = $this->createUser($username, '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $em = $this->getEntityManager();
        $em->persist(
            (new CCourseSetting())
                ->setCId((int) $course->getId())
                ->setVariable('open_answers_grader')
                ->setValue('true')
                ->setTitle('open_answers_grader')
                ->setCategory('ai_helpers')
        );
        $em->flush();

        return $teacher;
    }

    /**
     * @return array{int, int}
     */
    private function createOpenAnswerAttempt(Course $course, string $learnerName): array
    {
        $learner = $this->createUser($learnerName);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $quiz = (new CQuiz())
            ->setTitle('AI grade quiz')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        $question = (new CQuizQuestion())
            ->setQuestion('AI grade open question')
            ->setType(FREE_ANSWER)
            ->setLevel(1)
            ->setPosition(1)
            ->setExtra('')
            ->setPonderation(10.0)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizQuestionRepository::class)->create($question);

        $exercise = (new TrackEExercise())
            ->setQuiz($quiz)
            ->setCourse($course)
            ->setUser($learner)
            ->setUserIp('203.0.113.7')
            ->setScore(0.0)
            ->setMaxScore(10.0)
            ->setStatus('')
            ->setDataTracking((string) $question->getIid())
            ->setStartDate(new DateTime('-1 hour'))
            ->setExeDate(new DateTime())
            ->setExeDuration(3600)
            ->setStepsCounter(1)
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
            ->setQuestionsToCheck('')
        ;

        $em = $this->getEntityManager();
        $em->persist($exercise);
        $em->persist(
            (new TrackEAttempt())
                ->setTrackEExercise($exercise)
                ->setUser($learner)
                ->setQuestionId((int) $question->getIid())
                ->setAnswer('Private learner answer')
                ->setPosition(0)
                ->setMarks(0)
                ->setTeacherComment('')
                ->setTms(new DateTime())
                ->setSecondsSpent(0)
        );
        $em->flush();

        return [(int) $exercise->getExeId(), (int) $question->getIid()];
    }
}
