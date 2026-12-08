<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\GradebookCalculationMode;
use Chamilo\CoreBundle\Event\LearningPathEndedEvent;
use Chamilo\CoreBundle\EventSubscriber\LearningPathCertificateSubscriber;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Gradebook\GradebookRootCategoryFactory;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CoreBundle\State\LearningPath\LearningPathRuntimeProgressManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class LearningPathCertificateCompletionTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    #[DataProvider('completionCases')]
    public function testCertificateFollowsPersistedCompletionAndGradebookRequirements(string $mode, bool $expected): void
    {
        $suffix = bin2hex(random_bytes(4));
        $container = self::getContainer();
        $em = $this->getEntityManager();
        $course = $this->createCourse('SCORM certificate '.$suffix);
        $teacher = $this->createUser('cert_teacher_'.$suffix);
        $learner = $this->createUser('cert_learner_'.$suffix);
        $learner->setActive(User::ACTIVE);
        $course->addUserAsTeacher($teacher);
        if ('teacher' === $mode) {
            $course->addUserAsTeacher($learner);
        } else {
            $course->addUserAsStudent($learner);
        }
        $container->get(CourseRepository::class)->update($course);

        $session = null;
        if (\in_array($mode, ['session', 'foreign_session'], true)) {
            $session = (new Session())
                ->setTitle('SCORM certificate '.$suffix)
                ->addAccessUrl($this->getAccessUrl())
                ->addGeneralCoach($this->getAdmin())
                ->addCourse($course)
            ;
            $session->addUserInCourse(Session::STUDENT, $learner, $course);
            $container->get(SessionRepository::class)->update($session);
        }

        $lp = (new CLp())
            ->setTitle('SCORM certificate')
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::SCORM_TYPE)
            ->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $container->get(CLpRepository::class)->createLp($lp);
        $itemRepo = $container->get(CLpItemRepository::class);
        $root = $itemRepo->getRootItem((int) $lp->getIid());
        $item = (new CLpItem())
            ->setLp($lp)
            ->setRoot($root)
            ->setParent($root)
            ->setTitle('SCO')
            ->setItemType('sco')
            ->setPath('index.html')
            ->setRef('')
            ->setDisplayOrder(1)
            ->setPrerequisite('')
        ;
        $itemRepo->create($item);

        $categorySession = 'foreign_session' === $mode ? null : $session;
        $category = $em->getRepository(GradebookCategory::class)->findOneBy([
            'course' => $course,
            'session' => $categorySession,
            'parent' => null,
        ], ['id' => 'ASC']);
        if (!$category instanceof GradebookCategory) {
            $category = $container->get(GradebookRootCategoryFactory::class)->create($course, $categorySession, $teacher);
        }
        $category->setGenerateCertificates('disabled' !== $mode)
            ->setVisible(false)
            ->setCertifMinScore(75)
            ->setCalculationMode('threshold' === $mode ? GradebookCalculationMode::POINTS_SUM : GradebookCalculationMode::WEIGHTED_AVERAGE)
        ;
        $document = (new CDocument())
            ->setTitle('qa-certificate.html')
            ->setFiletype('certificate')
            ->setParent($course)
            ->setCreator($teacher)
            ->setUploadFile(CreateUploadedFileHelper::fromString('qa-certificate.html', 'text/html', '<html><body>QA ((user_firstname)) ((gradebook_grade))</body></html>'))
            ->addCourseLink($course, $categorySession, null, ResourceLink::VISIBILITY_PENDING)
        ;
        $container->get(CDocumentRepository::class)->create($document);
        $category->setDocument($document);
        $em->persist($category);
        $link = (new GradebookLink())
            ->setCourse($course)
            ->setCategory($category)
            ->setResourceNode($lp->getResourceNode())
            ->setType(GradebookLinkResourceResolver::LINK_LEARNING_PATH)
            ->setWeight('threshold' === $mode ? 50.0 : 100.0)
            ->setVisible(1)
        ;
        $em->persist($link);
        if ('multiple' === $mode) {
            $second = (new GradebookLink())
                ->setCourse($course)
                ->setCategory($category)
                ->setResourceNode($lp->getResourceNode())
                ->setType(GradebookLinkResourceResolver::LINK_LEARNING_PATH)
                ->setWeight(100.0)
            ;
            $em->persist($second);
        }
        $view = (new CLpView())
            ->setLp($lp)
            ->setCourse($course)
            ->setSession($session)
            ->setUser($learner)
            ->setViewCount(1)
            ->setLastItem((int) $item->getIid())
            ->setProgress(0)
        ;
        $em->persist($view);
        $itemView = (new CLpItemView())
            ->setItem($item)
            ->setView($view)
            ->setViewCount(1)
            ->setStartTime(time())
            ->setTotalTime(0)
            ->setScore(0.0)
            ->setStatus('incomplete')
            ->setProgress(0.99)
        ;
        $em->persist($itemView);
        $em->flush();
        $categoryId = (int) $category->getId();
        $userId = (int) $learner->getId();
        $lpId = (int) $lp->getIid();
        $viewId = (int) $view->getIid();
        $itemViewId = (int) $itemView->getIid();
        $em->clear();

        $lp = $em->find(CLp::class, $lpId);
        $view = $em->find(CLpView::class, $viewId);
        $itemView = $em->find(CLpItemView::class, $itemViewId);
        $manager = $container->get(LearningPathRuntimeProgressManager::class);
        $subscriber = $container->get(LearningPathCertificateSubscriber::class);
        $certificates = $container->get(GradebookCertificateRepository::class);
        // Mirror the authenticated SCORM request so ResourceListener can resolve the creator.
        $tokenStorage = $container->get(TokenStorageInterface::class);
        $previousToken = $tokenStorage->getToken();
        $learner = $view->getUser();
        $tokenStorage->setToken(new UsernamePasswordToken($learner, 'main', $learner->getRoles()));

        try {
            self::assertSame(99, $manager->synchronize($lp, $view));
            // Even a repeated or premature internal event must not issue at 99%.
            $subscriber->onLearningPathEnded(new LearningPathEndedEvent(['lp_view_id' => $viewId]));
            self::assertNull($certificates->getCertificateByUserId($categoryId, $userId));

            $itemView->setStatus('completed')->setProgress(1.0)->setScore(100.0);
            $em->flush();
            self::assertSame(100, $manager->synchronize($lp, $view));
            // synchronize() dispatches the real event; a certificate must already exist here.
            $certificate = $certificates->getCertificateByUserId($categoryId, $userId);
            if (!$expected) {
                self::assertNull($certificate);

                return;
            }
            self::assertInstanceOf(GradebookCertificate::class, $certificate);
            self::assertSame(100.0, $certificate->getScoreCertificate());
            self::assertNotEmpty($certificate->getPathCertificate());
            self::assertNotNull($certificate->getResourceNode());
            $id = $certificate->getId();
            $path = $certificate->getPathCertificate();
            self::assertSame(100, $manager->synchronize($lp, $view));
            $subscriber->onLearningPathEnded(new LearningPathEndedEvent(['lp_view_id' => $viewId]));
            self::assertSame(1, $certificates->count(['category' => $categoryId, 'user' => $userId]));
            $existing = $certificates->getCertificateByUserId($categoryId, $userId);
            self::assertSame($id, $existing->getId());
            self::assertSame($path, $existing->getPathCertificate());
        } finally {
            $tokenStorage->setToken($previousToken);
        }
    }

    public static function completionCases(): iterable
    {
        yield 'base course' => ['course', true];

        yield 'session course' => ['session', true];

        yield 'disabled generation' => ['disabled', false];

        yield 'insufficient points' => ['threshold', false];

        yield 'multiple activities' => ['multiple', false];

        yield 'other session context' => ['foreign_session', false];

        yield 'teacher preview' => ['teacher', false];
    }
}
