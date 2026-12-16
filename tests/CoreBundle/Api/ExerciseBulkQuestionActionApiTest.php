<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

final class ExerciseBulkQuestionActionApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testBulkDeletePreservesSharedQuestionsAndRenumbersSurvivors(): void
    {
        $course = $this->createCourse('GH2972 shared');
        $quiz = $this->newQuiz($course, 'GH2972 current');
        $other = $this->newQuiz($course, 'GH2972 other');
        $shared = $this->newQuestion($course, $quiz, 1);
        $exclusive = $this->newQuestion($course, $quiz, 2);
        $remaining = $this->newQuestion($course, $quiz, 3);
        $remainingShared = $this->newQuestion($course, $quiz, 4);
        $em = $this->getEntityManager();
        $em->persist((new CQuizRelQuestion())->setQuiz($other)->setQuestion($shared)->setQuestionOrder(1));
        $em->persist((new CQuizRelQuestion())->setQuiz($other)->setQuestion($remainingShared)->setQuestionOrder(2));
        $em->flush();

        $quizId = (int) $quiz->getIid();
        $otherId = (int) $other->getIid();
        $sharedId = (int) $shared->getIid();
        $exclusiveId = (int) $exclusive->getIid();
        $remainingId = (int) $remaining->getIid();
        $remainingSharedId = (int) $remainingShared->getIid();
        $this->bulkDelete((int) $course->getId(), $quizId, [$sharedId, $exclusiveId, $sharedId]);
        self::assertResponseIsSuccessful();
        self::assertSame([$remainingId => 1, $remainingSharedId => 2], $this->questionOrder($quizId));
        self::assertSame([$sharedId => 1, $remainingSharedId => 2], $this->questionOrder($otherId));
        $em = $this->getEntityManager();
        self::assertNotNull($em->find(CQuizQuestion::class, $sharedId));
        self::assertNull($em->find(CQuizQuestion::class, $exclusiveId));
        self::assertSame(2, $em->getRepository(CQuizAnswer::class)->count(['question' => $sharedId]));
        self::assertSame(0, $em->getRepository(CQuizAnswer::class)->count(['question' => $exclusiveId]));
        self::assertSame(4, $em->find(CQuizQuestion::class, $remainingSharedId)->getPosition());
    }

    public function testForeignQuestionRejectsWholeSelectionBeforeDeletingAnything(): void
    {
        $course = $this->createCourse('GH2972 valid');
        $otherCourse = $this->createCourse('GH2972 foreign');
        $quiz = $this->newQuiz($course, 'GH2972 valid');
        $foreignQuiz = $this->newQuiz($otherCourse, 'GH2972 foreign');
        $local = $this->newQuestion($course, $quiz, 1);
        $foreign = $this->newQuestion($otherCourse, $foreignQuiz, 1);
        $cid = (int) $course->getId();
        $quizId = (int) $quiz->getIid();
        $localId = (int) $local->getIid();
        $this->bulkDelete($cid, $quizId, [$localId, (int) $foreign->getIid()]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([$localId => 1], $this->questionOrder($quizId));
        self::assertSame([(int) $foreign->getIid() => 1], $this->questionOrder((int) $foreignQuiz->getIid()));
        self::assertSame(2, $this->getEntityManager()->getRepository(CQuizAnswer::class)->count(['question' => $localId]));
    }

    public function testEmptySelectionAndStudentCannotDeleteQuestions(): void
    {
        $course = $this->createCourse('GH2972 denied');
        $student = $this->createUser('gh2972_student');
        $course->addUserAsStudent($student);
        $this->getEntityManager()->flush();
        $quiz = $this->newQuiz($course, 'GH2972 denied');
        $question = $this->newQuestion($course, $quiz, 1);
        $cid = (int) $course->getId();
        $quizId = (int) $quiz->getIid();
        $questionId = (int) $question->getIid();
        $this->bulkDelete($cid, $quizId, []);
        self::assertResponseStatusCodeSame(400);
        $this->bulkDelete($cid, $quizId, [0, $questionId]);
        self::assertResponseStatusCodeSame(400);
        $this->bulkDelete($cid, $quizId, [$questionId], $this->getUserTokenFromUser($student));
        self::assertResponseStatusCodeSame(403);
        self::assertSame([$questionId => 1], $this->questionOrder($quizId));
    }

    public function testExistingBuilderEndpointAppendsExercisesToOneSectionInRequestOrder(): void
    {
        $course = $this->createCourse('GH2972 learning path');
        $first = $this->newQuiz($course, 'GH2972 first');
        $second = $this->newQuiz($course, 'GH2972 second');
        $this->newQuestion($course, $first, 1);
        $this->newQuestion($course, $second, 1);
        $lp = (new CLp())
            ->setTitle('GH2972 learning path')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $itemRepo = self::getContainer()->get(CLpItemRepository::class);
        $root = $itemRepo->getRootItem((int) $lp->getIid());
        $section = (new CLpItem())
            ->setLp($lp)
            ->setRoot($root)
            ->setParent($root)
            ->setItemType('dir')
            ->setTitle('GH2972 section')
            ->setPath('0')
            ->setRef('')
            ->setDisplayOrder(1)
            ->setPrerequisite('')
        ;
        $itemRepo->create($section);
        $sectionId = (int) $section->getIid();
        $lpId = (int) $lp->getIid();
        $ids = [(int) $first->getIid(), (int) $second->getIid()];
        $client = $this->createClientWithCredentials();
        foreach ($ids as $id) {
            $client->request('POST', '/api/learning_paths/'.$lpId.'/builder/resources?cid='.$course->getId().'&sid=0&gid=0', [
                'json' => ['resourceType' => 'quiz', 'resourceId' => $id, 'parentId' => $sectionId],
            ]);
            self::assertResponseIsSuccessful();
        }
        $em = $this->getEntityManager();
        $em->clear();
        $items = $em->getRepository(CLpItem::class)->findBy(['lp' => $lpId, 'itemType' => 'quiz'], ['displayOrder' => 'ASC']);
        self::assertSame($ids, array_map(static fn (CLpItem $item): int => (int) $item->getPath(), $items));
        foreach ($items as $item) {
            self::assertSame($sectionId, $item->getParent()->getIid());
        }
    }

    private function newQuiz(Course $course, string $title): CQuiz
    {
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return $quiz;
    }

    private function newQuestion(Course $course, CQuiz $quiz, int $order): CQuizQuestion
    {
        $question = (new CQuizQuestion())
            ->setQuestion('GH2972 question '.$order)
            ->setType(1)
            ->setLevel(1)
            ->setPosition($order)
            ->setExtra('')
            ->setPonderation(1.0)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizQuestionRepository::class)->create($question);
        $em = $this->getEntityManager();
        $em->persist((new CQuizRelQuestion())->setQuiz($quiz)->setQuestion($question)->setQuestionOrder($order));
        foreach ([1, 0] as $index => $correct) {
            $em->persist((new CQuizAnswer())->setQuestion($question)->setAnswer('Option '.$index)
                ->setCorrect($correct)->setComment('')->setPonderation((float) $correct)->setPosition($index + 1));
        }
        $em->flush();

        return $question;
    }

    /**
     * @param list<int> $ids
     */
    private function bulkDelete(int $courseId, int $quizId, array $ids, ?string $token = null): void
    {
        $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/exercise/questions/'.$quizId.'/action?cid='.$courseId.'&sid=0',
            ['json' => ['action' => 'bulk_delete', 'questionIds' => $ids]],
        );
    }

    /**
     * @return array<int, int>
     */
    private function questionOrder(int $quizId): array
    {
        $em = $this->getEntityManager();
        $em->clear();
        $result = [];
        foreach ($em->getRepository(CQuizRelQuestion::class)->findBy(['quiz' => $quizId], ['questionOrder' => 'ASC']) as $relation) {
            $result[(int) $relation->getQuestion()->getIid()] = (int) $relation->getQuestionOrder();
        }

        return $result;
    }
}
