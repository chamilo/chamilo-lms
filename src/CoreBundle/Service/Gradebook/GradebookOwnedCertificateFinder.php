<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Finds a certificate on which only its owner decides, such as whether it is published.
 */
final readonly class GradebookOwnedCertificateFinder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserHelper $userHelper,
        private Security $security,
        private AccessUrlHelper $accessUrlHelper,
    ) {}

    public function find(int $certificateId): GradebookCertificate
    {
        // Consent must come from the certificate owner, not from an impersonating manager.
        if ($this->security->isGranted('IS_IMPERSONATOR')) {
            throw new AccessDeniedHttpException('Publication approval requires the certificate owner to sign in.');
        }

        $user = $this->userHelper->getCurrent();
        if (!$user instanceof User) {
            // Do not reveal whether the supplied certificate exists.
            throw new NotFoundHttpException('Certificate not found.');
        }

        $certificate = $this->entityManager->getRepository(GradebookCertificate::class)->find($certificateId);
        if (!$certificate instanceof GradebookCertificate || (int) $certificate->getUser()->getId() !== (int) $user->getId()) {
            throw new NotFoundHttpException('Certificate not found.');
        }

        // Mirror the visibility rules of GradebookMyCertificatesProvider. Possession of
        // an arbitrary certificate ID does not confer access across institutional URLs.
        $category = $certificate->getCategory();
        if (!$category instanceof GradebookCategory || null !== $category->getParent() || !$category->getGenerateCertificates()) {
            throw new NotFoundHttpException('Certificate not found.');
        }

        $course = $category->getCourse();
        $accessUrlId = (int) ($this->accessUrlHelper->getCurrent()?->getId() ?? 0);
        $onCurrentPortal = false;
        foreach ($course->getUrls() as $relation) {
            if ((int) $relation->getUrl()->getId() === $accessUrlId) {
                $onCurrentPortal = true;

                break;
            }
        }

        if ($accessUrlId <= 0 || !$onCurrentPortal) {
            throw new NotFoundHttpException('Certificate not found.');
        }

        $session = $category->getSession();
        if (null === $session) {
            $membership = $this->entityManager->getRepository(CourseRelUser::class)->findOneBy([
                'course' => $course,
                'user' => $user,
            ]);
        } else {
            $membership = $this->entityManager->getRepository(SessionRelCourseRelUser::class)->findOneBy([
                'course' => $course,
                'session' => $session,
                'user' => $user,
            ]);
        }

        if (null === $membership) {
            throw new NotFoundHttpException('Certificate not found.');
        }

        return $certificate;
    }
}
