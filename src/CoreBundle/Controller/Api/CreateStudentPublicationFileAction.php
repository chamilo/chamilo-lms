<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Repository\CStudentPublicationRepository;
use DateTime;
use Doctrine\ORM\EntityManager;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class CreateStudentPublicationFileAction extends BaseResourceFileAction
{
    public function __invoke(
        Request $request,
        CStudentPublicationRepository $repo,
        EntityManager $em,
        KernelInterface $kernel,
        TranslatorInterface $translator,
        Security $security,
        CidReqHelper $cidReqHelper,
        SettingsManager $settingsManager
    ): CStudentPublication {
        $cid = (int) $request->query->get('cid', 0);
        if ($cid > 0) {
            $course = $em->getRepository(Course::class)->find($cid);
            if (!$course || !$security->isGranted(CourseVoter::VIEW, $course)) {
                throw new AccessDeniedHttpException('You do not have access to this course.');
            }
        }

        $fileExistsOption = $request->get('fileExistsOption', 'rename');

        // The link context is taken from the request's course, session and group, never from the body.
        $resourceLinkList = $this->buildResourceLinkListFromContext($cidReqHelper, []);

        $studentPublication = new CStudentPublication();

        $result = $this->handleCreateFileRequest(
            $studentPublication,
            $repo,
            $request,
            $em,
            $cidReqHelper,
            $fileExistsOption,
            $translator,
            null,
            null,
            $resourceLinkList,
        );

        $studentPublication->setTitle($result['title']);
        $studentPublication->setFiletype($result['filetype']);
        $studentPublication->setDescription($result['comment'] ?? '');
        $studentPublication->setContainsFile(1);
        $studentPublication->setAccepted(true);
        $studentPublication->setActive(1);
        $studentPublication->setSentDate(new DateTime());

        $authUser = $security->getUser();
        $userId = $this->extractAuthenticatedUserId($authUser);

        if (null === $userId || $userId <= 0) {
            error_log('[Assignments][StudentPublication][upload] Authenticated user is missing or has no ID.');

            throw new RuntimeException('User not authenticated.');
        }

        /** @var User $managedUser */
        $managedUser = $em->getReference(User::class, $userId);
        $studentPublication->setUser($managedUser);

        $parentId = (int) $request->get('parentId');
        if ($parentId > 0) {
            $parentEntity = $repo->find($parentId);
            if ($parentEntity) {
                if (!$this->isVisibleInContext($parentEntity, $repo, $cidReqHelper)) {
                    throw new AccessDeniedHttpException('The assignment is not available in the current course, session or group.');
                }

                $endsOn = $parentEntity->getAssignment()?->getEndsOn();
                if (null !== $endsOn && new DateTime() > $endsOn) {
                    throw new UnprocessableEntityHttpException('The submission deadline has passed.');
                }

                if ('true' === $settingsManager->getSetting('work.allow_only_one_student_publication_per_user')) {
                    $existingCount = (int) $em->createQueryBuilder()
                        ->select('COUNT(sp.iid)')
                        ->from(CStudentPublication::class, 'sp')
                        ->where('sp.publicationParent = :parent')
                        ->andWhere('sp.user = :user')
                        ->setParameter('parent', (int) $parentEntity->getIid())
                        ->setParameter('user', (int) $managedUser->getId())
                        ->getQuery()
                        ->getSingleScalarResult()
                    ;

                    if ($existingCount > 0) {
                        throw new AccessDeniedHttpException('You have already submitted a document for this assignment.');
                    }
                }

                $studentPublication->setPublicationParent($parentEntity);
            }
        }

        return $studentPublication;
    }

    /**
     * The assignment must be one the learner sees in the current course, session and group.
     * A base course assignment counts inside a session only when it has no link of its own there.
     */
    private function isVisibleInContext(
        CStudentPublication $assignment,
        CStudentPublicationRepository $repo,
        CidReqHelper $cidReqHelper,
    ): bool {
        $course = $cidReqHelper->getCourseEntity();
        if (null === $course) {
            return false;
        }

        $session = $cidReqHelper->getSessionEntity();
        $groupId = (int) $cidReqHelper->getGroupEntity()?->getIid();

        $sessions = [$session];
        if (null !== $session) {
            $hasSessionLink = false;
            foreach ($assignment->getResourceNode()->getResourceLinks() as $link) {
                if ($link->getCourse()?->getId() === $course->getId() && $link->getSession()?->getId() === $session->getId()) {
                    $hasSessionLink = true;

                    break;
                }
            }

            if (!$hasSessionLink) {
                $sessions[] = null;
            }
        }

        foreach ($sessions as $candidateSession) {
            foreach ($repo->findVisibleAssignmentsForStudent($course, $candidateSession, $groupId) as $row) {
                $visible = \is_array($row) ? ($row[0] ?? null) : $row;
                if ($visible instanceof CStudentPublication && $visible->getIid() === $assignment->getIid()) {
                    return true;
                }
            }
        }

        return false;
    }

    private function extractAuthenticatedUserId(mixed $authUser): ?int
    {
        if ($authUser instanceof User) {
            return $authUser->getId();
        }

        if ($authUser instanceof UserInterface) {
            if (method_exists($authUser, 'getId')) {
                $id = $authUser->getId();
                if (\is_int($id)) {
                    return $id;
                }
                if (\is_string($id) && ctype_digit($id)) {
                    return (int) $id;
                }
            }
        }

        return null;
    }
}
