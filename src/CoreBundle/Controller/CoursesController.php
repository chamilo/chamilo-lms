<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Gedmo\Sluggable\Util\Urlizer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[Route('/courses')]
class CoursesController extends AbstractController
{
    /**
     * Redirects legacy /courses/ABC/index.php to /courses/1/ (where 1 is the course id) see CourseHomeController.
     */
    #[Route('/{code}/index.php', name: 'chamilo_core_course_home_redirect')]
    public function homeRedirect(Course $course): Response
    {
        return $this->redirectToRoute('chamilo_core_course_home', [
            'cid' => $course->getId(),
        ]);
    }

    /**
     * Redirects legacy /courses/ABC/document/images/file.jpg to the /r/document/file/123/view URL.
     */
    #[Route('/{code}/document/{path}', name: 'chamilo_core_course_document_redirect', requirements: ['path' => '.*'])]
    public function documentRedirect(Course $course, string $path, CDocumentRepository $documentRepository): Response
    {
        // Require course access before resolving any slug: otherwise the 302-vs-403
        // outcome difference is an existence oracle for (hidden) documents of any course.
        $this->denyAccessUnlessGranted(CourseVoter::VIEW, $course);

        $pathList = explode('/', $path);

        /** @var CDocument|null $document */
        $document = null;
        $parent = $course;
        foreach ($pathList as $pathPart) {
            $pathPart = Urlizer::urlize($pathPart);
            $document = $documentRepository->findCourseResourceBySlugIgnoreVisibility($pathPart, $parent->getResourceNode(), $course);
            if (null !== $document) {
                $parent = $document;
            }
        }

        // A document the visitor may not view answers like a missing one: the redirect would
        // otherwise confirm that a hidden file exists and hand out its UUID. The voter alone is
        // not enough: this route has no cid, so it does not know the course teachers, who
        // may see their own drafts.
        $node = $document?->getResourceNode();
        $user = $this->getUser();
        if (null !== $node
            && $node->hasResourceFile()
            && ($this->isGranted(ResourceNodeVoter::VIEW, $node)
                || ($user instanceof User && $this->teachesResourceCourse($node, $user)))
        ) {
            return $this->redirectToRoute('chamilo_core_resource_view', [
                'tool' => 'document',
                'type' => 'file',
                'id' => $node->getUuid(),
            ]);
        }

        throw new AccessDeniedException('File not found');
    }

    /**
     * Whether the user teaches (or coaches) the course the resource belongs to, not the one of the request.
     */
    private function teachesResourceCourse(ResourceNode $resourceNode, User $user): bool
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
            $linkCourse = $link->getCourse();
            if (!$linkCourse instanceof Course || $linkCourse->isHidden()) {
                continue;
            }

            $linkSession = $link->getSession();
            if ($linkSession instanceof Session) {
                if ($linkSession->hasUserAsGeneralCoach($user)
                    || $linkSession->hasCourseCoachInCourse($user, $linkCourse)
                ) {
                    return true;
                }

                continue;
            }

            if ($linkCourse->hasUserAsTeacher($user)) {
                return true;
            }
        }

        return false;
    }
}
