<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Document;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who may open a document of the course recycle bin, and who may restore or purge it.
 */
final class DocumentRecycleAccess
{
    public const int UNRESTRICTED = 0;
    public const int DENY = 1;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly StudentViewHelper $studentViewHelper,
        private readonly CidReqHelper $cidReqHelper,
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
     * A deleted document is closed, to its creator too. This never grants anything: platform admins, and a copy
     * still published in another course, keep the normal access rules.
     */
    public function decide(ResourceNode $node, mixed $user): int
    {
        if (!$this->isDocumentNode($node) || ($user instanceof User && $this->security->isGranted('ROLE_ADMIN'))) {
            return self::UNRESTRICTED;
        }

        // Plain SQL: the soft-delete filter would hide the very rows looked for.
        $links = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT c_id, deleted_at FROM resource_link WHERE resource_node_id = ? AND c_id IS NOT NULL',
            [(int) $node->getId()],
        );
        $deletedIn = [];
        $liveIn = [];
        foreach ($links as $link) {
            if (null === $link['deleted_at']) {
                $liveIn[(int) $link['c_id']] = true;
            } else {
                $deletedIn[(int) $link['c_id']] = true;
            }
        }
        if ([] === $deletedIn) {
            return self::UNRESTRICTED;
        }

        $courseId = (int) $this->cidReqHelper->getCourseId();
        if (isset($deletedIn[$courseId]) && !isset($liveIn[$courseId])) {
            return self::DENY;
        }

        return $this->hasLivePublication((int) $node->getId()) ? self::UNRESTRICTED : self::DENY;
    }

    /**
     * A session coach manages what belongs to their session only, never the content of the course itself.
     *
     * @param list<ResourceLink> $deletedLinks every link the restore or the purge would touch
     */
    public function canManage(array $deletedLinks, User $user, Course $course, ?Session $session): bool
    {
        if ($this->studentViewHelper->isActive()) {
            return false;
        }

        if ($this->security->isGranted('ROLE_ADMIN') || $course->hasUserAsTeacher($user)) {
            return true;
        }

        if (!$session instanceof Session
            || (!$session->hasUserAsGeneralCoach($user) && !$session->hasCourseCoachInCourse($user, $course))
        ) {
            return false;
        }

        foreach ($deletedLinks as $link) {
            if ($link->getSession()?->getId() !== $session->getId()) {
                return false;
            }
        }

        return true;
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
     * Whether something else than this course still needs the resource: any publication, or another course,
     * even one that only holds it in its own recycle bin.
     */
    public function isUsedOutside(int $nodeId, int $courseId): bool
    {
        return $this->hasLivePublication($nodeId) || (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM resource_link WHERE resource_node_id = ? AND c_id <> ?',
            [$nodeId, $courseId],
        ) > 0;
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
