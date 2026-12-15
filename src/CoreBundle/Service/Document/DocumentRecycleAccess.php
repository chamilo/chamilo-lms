<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Document;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\DocumentRecycleBinEntry;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\DocumentRecycleBinEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who may open a document that is waiting in the course recycle bin.
 */
final class DocumentRecycleAccess
{
    public const int UNRESTRICTED = 0;
    public const int DENY = 1;
    public const int ALLOW = 2;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DocumentRecycleBinEntryRepository $entries,
        private readonly Security $security,
        private readonly StudentViewHelper $studentViewHelper,
        private readonly CidReqHelper $cidReqHelper,
        private readonly IsAllowedToEditHelper $editor,
    ) {}

    public function isDocumentNode(ResourceNode $node): bool
    {
        $type = $node->getResourceType();
        $tool = $type?->getTool();

        return null !== $type
            && null !== $tool
            && 'files' === $type->getTitle()
            && 'document' === $tool->getTitle();
    }

    /**
     * A deleted document stays closed to learners, guests and anonymous users.
     * Teachers of its course, session coaches of that course, and platform admins may open it.
     * A copy that is still published through another live link keeps the normal access rules,
     * except inside the course context that deleted it.
     */
    public function decide(ResourceNode $node, mixed $user): int
    {
        if (!$this->isDocumentNode($node)) {
            return self::UNRESTRICTED;
        }

        $entries = $this->coveringEntries($node);
        if ([] === $entries) {
            return self::UNRESTRICTED;
        }

        $account = $user instanceof User ? $user : null;
        if (!$this->studentViewHelper->isActive() && $this->manages($entries, $account) && $this->mayEditCoveredCourse($entries)) {
            return self::ALLOW;
        }

        if ($this->requestIsInsideBin($entries)) {
            return self::DENY;
        }

        if ($this->hasLivePublication((int) $node->getId())) {
            return self::UNRESTRICTED;
        }

        return self::DENY;
    }

    public function canManage(DocumentRecycleBinEntry $entry, User $user, Course $course, ?Session $session): bool
    {
        if ($this->studentViewHelper->isActive() || $entry->getCourseId() !== (int) $course->getId()) {
            return false;
        }

        if ($this->security->isGranted('ROLE_ADMIN') || $course->hasUserAsTeacher($user)) {
            return true;
        }

        if (!$session instanceof Session) {
            return false;
        }

        return $session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course);
    }

    /**
     * Put the document back under its folder when that folder is still available.
     * Otherwise the course documents root is the visible place left for it.
     */
    public static function chooseRestoreParentId(
        ?int $originalParentId,
        bool $parentExists,
        bool $parentInBin,
        bool $parentHasLiveLink,
        int $courseRootId,
    ): int {
        if (null === $originalParentId || $originalParentId <= 0 || !$parentExists || $parentInBin || !$parentHasLiveLink) {
            return $courseRootId;
        }

        return $originalParentId;
    }

    /**
     * Storage bytes are removed only when no other resource file still points at them.
     */
    public static function shouldDeleteStoredFile(int $otherReferences): bool
    {
        return $otherReferences <= 0;
    }

    public static function isSafeRelativeStoragePath(string $path): bool
    {
        $path = str_replace('\\', '/', $path);
        if ('' === $path || str_contains($path, "\0") || str_starts_with($path, '/')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ('' === $segment || '.' === $segment || '..' === $segment) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<DocumentRecycleBinEntry>
     */
    private function coveringEntries(ResourceNode $node): array
    {
        $ids = [];
        $guard = 0;
        $current = $node;
        while ($current instanceof ResourceNode && $guard < 64) {
            if (!$this->isDocumentNode($current)) {
                break;
            }
            $id = (int) $current->getId();
            if ($id <= 0 || isset($ids[$id])) {
                break;
            }
            $ids[$id] = $id;
            $current = $current->getParent();
            ++$guard;
        }

        return $this->entries->findCovering(array_values($ids));
    }

    /**
     * @param list<DocumentRecycleBinEntry> $entries
     */
    private function manages(array $entries, ?User $user): bool
    {
        if (!$user instanceof User) {
            return false;
        }

        if ($this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        foreach ($entries as $entry) {
            $course = $this->entityManager->find(Course::class, $entry->getCourseId());
            if (!$course instanceof Course) {
                continue;
            }
            if ($course->hasUserAsTeacher($user)) {
                return true;
            }
            $sessionId = $entry->isCourseWide() ? (int) $this->cidReqHelper->getSessionId() : (int) $entry->getSessionId();
            if ($sessionId <= 0) {
                continue;
            }
            $session = $this->entityManager->find(Session::class, $sessionId);
            if ($session instanceof Session
                && ($session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A session coach can open a deleted document only while that coach is allowed to edit the course.
     *
     * @param list<DocumentRecycleBinEntry> $entries
     */
    private function mayEditCoveredCourse(array $entries): bool
    {
        if (!$this->requestIsInsideBin($entries)) {
            return true;
        }

        return $this->editor->check(coach: true, sessionCoach: true);
    }

    /**
     * @param list<DocumentRecycleBinEntry> $entries
     */
    private function requestIsInsideBin(array $entries): bool
    {
        $courseId = (int) $this->cidReqHelper->getCourseId();
        if ($courseId <= 0) {
            return false;
        }

        $sessionId = (int) $this->cidReqHelper->getSessionId();
        $sessionId = $sessionId > 0 ? $sessionId : null;
        $groupId = (int) $this->cidReqHelper->getGroupId();
        $groupId = $groupId > 0 ? $groupId : null;

        foreach ($entries as $entry) {
            if ($entry->getCourseId() !== $courseId) {
                continue;
            }
            if ($entry->isCourseWide()) {
                return true;
            }
            if ($entry->getSessionId() === $sessionId && $entry->getGroupId() === $groupId) {
                return true;
            }
        }

        return false;
    }

    public function hasLivePublication(int $nodeId): bool
    {
        if ($nodeId <= 0) {
            return false;
        }

        $count = (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(link.id)')
            ->from(ResourceLink::class, 'link')
            ->andWhere('link.resourceNode = :node')
            ->andWhere('link.deletedAt IS NULL')
            ->setParameter('node', $nodeId)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return $count > 0;
    }
}
