<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Helpers\AiDisclosureHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\ResourceHelper;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Doctrine\ORM\EntityManager;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class UpdateDocumentFileAction extends BaseResourceFileAction
{
    public function __construct(
        private readonly ResourceHelper $trackHelper,
        private readonly AiDisclosureHelper $aiDisclosureHelper,
        private readonly Security $security,
    ) {}

    public function __invoke(
        CDocument $document,
        Request $request,
        CDocumentRepository $repo,
        EntityManager $em,
        CidReqHelper $cidReqHelper,
        CourseHelper $courseHelper,
    ): CDocument {
        $this->handleUpdateRequest(
            $document,
            $repo,
            $request,
            $em,
            function (array $links) use ($cidReqHelper): void {
                $this->assertTeacherOfCurrentContext();
                $this->assertResourceLinksInCurrentContext($links, $cidReqHelper);
            },
            assertMoveAllowed: fn () => $this->assertTeacherOfCurrentContext(),
            assertContentFits: fn (ResourceNode $node, int $newBytes) => $this->assertCourseQuota($courseHelper, $node, $newBytes),
        );
        $this->applyResourceLanguageFromRequest($document, $request, $em);

        $raw = $request->request->get('ai_assisted_raw', null);
        if (null !== $raw) {
            $enabled = $this->normalizeBoolean($raw);

            $docId = (int) ($document->getIid() ?? 0);
            if ($docId > 0) {
                $this->aiDisclosureHelper->markAiAssistedExtraField('document', $docId, $enabled);
            }
        }

        $node = $document->getResourceNode();
        if ($node && !$request->attributes->has('_chamilo_document_html')) {
            $this->trackHelper->createAndSaveResourceEvent($node, 'edition');
        }

        return $document;
    }

    /**
     * The file is overwritten in place, so only its growth counts, in every course that publishes it.
     */
    private function assertCourseQuota(CourseHelper $courseHelper, ResourceNode $node, int $newBytes): void
    {
        $deltaBytes = $newBytes - (int) $node->getFirstResourceFile()?->getSize();
        if ($deltaBytes <= 0) {
            return;
        }

        $courses = [];
        foreach ($node->getResourceLinks() as $link) {
            $course = $link->getCourse();
            if (null !== $course) {
                $courses[(int) $course->getId()] = $course;
            }
        }

        foreach ($courses as $courseId => $course) {
            try {
                $courseHelper->assertCanStoreDocumentBytes($course, $deltaBytes);
            } catch (RuntimeException) {
                throw new BadRequestHttpException(\sprintf('Not enough space in course #%d.', $courseId));
            }
        }
    }

    /**
     * The creator of a node keeps EDIT on it in every course it is shared with, so managing
     * where the document lives in the course of the request needs a teacher of that course.
     */
    private function assertTeacherOfCurrentContext(): void
    {
        if (!$this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')
            && !$this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')
        ) {
            throw new AccessDeniedHttpException('Only a teacher of the current course can change where this document is published.');
        }
    }

    private function normalizeBoolean(mixed $value): bool
    {
        // Accept checkbox-like values: 1/0, true/false, on/off, yes/no
        $v = strtolower(trim((string) $value));
        if ('' === $v) {
            return false;
        }

        return \in_array($v, ['1', 'true', 'yes', 'on'], true);
    }
}
