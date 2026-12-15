<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\DocumentRecycleBinEntry;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\DocumentRecycleBinEntryRepository;
use Chamilo\CoreBundle\Service\Document\DocumentRecycleAccess;
use Chamilo\CoreBundle\Service\Document\DocumentRecycleBin;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_CURRENT_COURSE_TEACHER") or is_granted("ROLE_CURRENT_COURSE_SESSION_TEACHER")'))]
final class DocumentRecycleBinController extends AbstractController
{
    public function __construct(
        private readonly CidReqHelper $cidReqHelper,
        private readonly IsAllowedToEditHelper $editor,
        private readonly UserHelper $userHelper,
        private readonly DocumentRecycleBin $recycleBin,
        private readonly DocumentRecycleBinEntryRepository $entries,
        private readonly DocumentRecycleAccess $access,
    ) {}

    #[Route('/api/documents/recycle-bin', name: 'document_recycle_bin_list', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        $this->assertCanManageCourse();

        return $this->json([
            'items' => $this->recycleBin->listForCourse((int) $this->cidReqHelper->requireDoctrineCourseEntity()->getId()),
        ]);
    }

    #[Route('/api/documents/recycle-bin/{id}/restore', name: 'document_recycle_bin_restore', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function restore(int $id): JsonResponse
    {
        $actor = $this->assertCanManageCourse();
        $entry = $this->entryForCurrentCourse($id);
        $this->recycleBin->restore($entry, $actor);

        return $this->json(['message' => 'Document restored']);
    }

    #[Route('/api/documents/recycle-bin/{id}/purge', name: 'document_recycle_bin_purge', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function purge(int $id): JsonResponse
    {
        $this->assertCanManageCourse();
        $entry = $this->entryForCurrentCourse($id);
        $this->recycleBin->purge($entry);

        return $this->json(['message' => 'Document permanently removed']);
    }

    private function assertCanManageCourse(): User
    {
        $user = $this->userHelper->getCurrent();
        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        if (!$user instanceof User || !$this->editor->check(coach: true, sessionCoach: true, course: $course, session: $session)) {
            throw new AccessDeniedHttpException('You are not allowed to manage the document recycle bin.');
        }

        return $user;
    }

    private function entryForCurrentCourse(int $id): DocumentRecycleBinEntry
    {
        $user = $this->userHelper->getCurrent();
        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $entry = $this->entries->find($id);
        if (!$user instanceof User || null === $entry || !$this->access->canManage($entry, $user, $course, $session)) {
            throw new NotFoundHttpException('Recycle archive not found.');
        }

        return $entry;
    }
}
