<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AttemptFeedback;
use Chamilo\CoreBundle\Entity\AttemptFile;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceType;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The files of an exercise attempt (the learner's answer files and the teacher's recorded comments) have no
 * resource link, so their readers come from the attempt itself: its learner and the teachers of its course.
 * The URL they are requested through must not matter, since the node is found by its UUID alone.
 */
final class ResourceNodeVoterExerciseAttemptFileTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testTheLearnerReadsTheTeacherCommentOnTheirAttempt(): void
    {
        $ctx = $this->bootstrapScenario();

        $this->assertTrue($this->canView($ctx['learner'], $ctx['feedbackNode']));
    }

    public function testTheCourseTeacherReadsTheLearnerAnswerFile(): void
    {
        $ctx = $this->bootstrapScenario();

        $this->assertTrue($this->canView($ctx['teacher'], $ctx['answerNode']));
    }

    public function testAUserOutsideTheCourseReadsNeitherFile(): void
    {
        $ctx = $this->bootstrapScenario();
        $outsider = $this->createUser('attempt_file_outsider');

        $this->assertFalse($this->canView($outsider, $ctx['feedbackNode'], 'attempt_feedback'));
        $this->assertFalse($this->canView($outsider, $ctx['answerNode'], 'attempt_file'));
    }

    /**
     * Teaching a course gives no access to the attempts of another course.
     */
    public function testATeacherOfAnotherCourseReadsNeitherFile(): void
    {
        $ctx = $this->bootstrapScenario();
        $otherTeacher = $this->createUser('attempt_file_other_teacher');
        $otherCourse = $this->createCourse('Another course');
        $otherCourse->addUserAsTeacher($otherTeacher);
        $this->getEntityManager()->flush();

        $this->assertFalse($this->canView($otherTeacher, $ctx['feedbackNode'], 'attempt_feedback'));
        $this->assertFalse($this->canView($otherTeacher, $ctx['answerNode'], 'attempt_file'));
    }

    /**
     * Any other resource requested through the exercise attempt URLs keeps its own rules.
     */
    public function testTheAttemptUrlsDoNotOpenOtherResources(): void
    {
        $outsider = $this->createUser('attempt_url_outsider');
        $document = $this->createNode('files', $this->getAdmin());

        $this->assertFalse($this->canView($outsider, $document, 'attempt_feedback'));
        $this->assertFalse($this->canView($outsider, $document, 'attempt_file'));
    }

    /**
     * An answer file is evidence of the attempt: its learner reads it, but only the exercise tool changes or
     * removes it. Otherwise the learner could change an answer that is already submitted or corrected.
     */
    public function testTheLearnerNeitherChangesNorRemovesTheirAnswerFile(): void
    {
        $ctx = $this->bootstrapScenario();

        $this->assertTrue($this->canView($ctx['learner'], $ctx['answerNode'], 'attempt_file'));
        $this->assertFalse($this->isAllowed('EDIT', $ctx['learner'], $ctx['answerNode'], 'attempt_file'));
        $this->assertFalse($this->isAllowed('DELETE', $ctx['learner'], $ctx['answerNode'], 'attempt_file'));
    }

    private function canView(User $user, ResourceNode $node, string $urlType = 'attempt_feedback'): bool
    {
        return $this->isAllowed('VIEW', $user, $node, $urlType);
    }

    private function isAllowed(string $attribute, User $user, ResourceNode $node, string $urlType): bool
    {
        // The voter falls back to the legacy session, which reads the static container.
        Container::setContainer(self::getContainer());
        $requestStack = self::getContainer()->get(RequestStack::class);
        $request = Request::create('/r/quiz/'.$urlType.'/'.$node->getUuid().'/view');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($request);

        // TrackEExerciseVoter reads the current user from the token storage, as in a real request.
        $tokenStorage = self::getContainer()->get('security.token_storage');
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        $tokenStorage->setToken($token);

        try {
            return self::getContainer()->get('security.access.decision_manager')->decide($token, [$attribute], $node);
        } finally {
            $tokenStorage->setToken(null);
            $requestStack->pop();
        }
    }

    private function createNode(string $type, User $creator): ResourceNode
    {
        $em = $this->getEntityManager();
        $node = (new ResourceNode())
            ->setTitle('attempt-file-'.$type)
            ->setResourceType($em->getRepository(ResourceType::class)->findOneBy(['title' => $type]))
            ->setCreator($creator)
        ;
        $em->persist($node);
        $em->flush();

        return $node;
    }

    /**
     * @return array{learner: User, teacher: User, feedbackNode: ResourceNode, answerNode: ResourceNode}
     */
    private function bootstrapScenario(): array
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('Exercise attempt files');
        $course->setVisibility(Course::REGISTERED);
        $learner = $this->createUser('attempt_file_learner');
        $teacher = $this->createUser('attempt_file_teacher');
        $course->addUserAsStudent($learner);
        $course->addUserAsTeacher($teacher);
        $em->flush();

        $quiz = (new CQuiz())
            ->setTitle('Exercise attempt files')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        $attempt = (new TrackEExercise())
            ->setUser($learner)
            ->setCourse($course)
            ->setQuiz($quiz)
            ->setStatus('')
            ->setScore(0)
            ->setMaxScore(10)
            ->setDataTracking('')
            ->setUserIp('127.0.0.1')
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
        ;
        $em->persist($attempt);

        $row = (new TrackEAttempt())
            ->setTrackEExercise($attempt)
            ->setUser($learner)
            ->setQuestionId(1)
            ->setAnswer('')
            ->setPosition(0)
            ->setMarks(0)
            ->setTeacherComment('')
            ->setTms(new DateTime())
            ->setSecondsSpent(0)
        ;
        $em->persist($row);

        $answerNode = $this->createNode('attempt_file', $learner);
        $answerFile = (new AttemptFile())->setResourceNode($answerNode);
        $row->addAttemptFile($answerFile);
        $em->persist($answerFile);

        $feedbackNode = $this->createNode('attempt_feedback', $teacher);
        $feedback = (new AttemptFeedback())->setResourceNode($feedbackNode)->setUser($teacher);
        $row->addAttemptFeedback($feedback);
        $em->persist($feedback);
        $em->flush();

        return ['learner' => $learner, 'teacher' => $teacher, 'feedbackNode' => $feedbackNode, 'answerNode' => $answerNode];
    }
}
