<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ResourceUploadDirectory;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLp;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * @extends ResourceRepository<CDocument>
 */
final class CDocumentRepository extends ResourceRepository
{
    /**
     * Titles of the learning path system folders, whose content is not exported as plain documents.
     */
    private const LEARNING_PATH_SYSTEM_FOLDERS = ['learning_path', 'Learning paths', 'Learning path'];

    public function __construct(
        ManagerRegistry $registry,
        private readonly TranslatorInterface $translator,
        private readonly UserHelper $userHelper,
    ) {
        parent::__construct($registry, CDocument::class);
    }

    public function getParent(CDocument $document): ?CDocument
    {
        $resourceParent = $document->getResourceNode()->getParent();

        if (null !== $resourceParent) {
            return $this->findOneBy(['resourceNode' => $resourceParent->getId()]);
        }

        return null;
    }

    /**
     * The document itself and, for a folder, everything below it (see ResourceListener::preRemove()).
     *
     * @return array<int, int>
     */
    public function findIidsDeletedWith(int $iid): array
    {
        $iids = [];
        $level = [$iid];
        while ([] !== $level) {
            $iids = [...$iids, ...$level];
            $level = $this->createQueryBuilder('child')
                ->select('child.iid')
                ->innerJoin('child.resourceNode', 'node')
                ->innerJoin(CDocument::class, 'folder', Join::ON, 'folder.resourceNode = node.parent')
                ->where('folder.iid IN (:folders)')
                ->setParameter('folders', $level)
                ->getQuery()
                ->getSingleColumnResult()
            ;
        }

        return $iids;
    }

    public function updateStoredFileContent(CDocument $document, string $content, string $mimeType): bool
    {
        $resourceNode = $document->getResourceNode();
        if (null === $resourceNode || !$resourceNode->hasResourceFile()) {
            return false;
        }

        $resourceFile = $resourceNode->getFirstResourceFile();
        if (!$resourceFile instanceof ResourceFile) {
            return false;
        }

        if ($resourceNode->hasDocumentAlternativeFormats()) {
            throw new BadRequestHttpException('Remove the alternative formats before replacing the original file.');
        }

        $resourceNodeRepository = $this->getResourceNodeRepository();
        $filename = $resourceNodeRepository->getFilename($resourceFile);
        if (!\is_string($filename) || '' === trim($filename)) {
            return false;
        }

        try {
            // Do not re-apply storage visibility while replacing existing content.
            // Some valid files live on filesystems where chmod is not supported.
            $resourceNodeRepository->getFileSystem()->write($filename, $content, ['visibility' => null]);
        } catch (Throwable $exception) {
            throw new RuntimeException('Unable to update the stored document content.', 0, $exception);
        }

        $resourceNode->setContent($content);
        $resourceFile
            ->setSize(\strlen($content))
            ->setMimeType($mimeType)
        ;

        $em = $this->getEntityManager();
        $em->persist($document);
        $em->persist($resourceNode);
        $em->persist($resourceFile);

        return true;
    }

    public function getFolderSize(ResourceNode $resourceNode, Course $course, ?Session $session = null): int
    {
        return $this->getResourceNodeRepository()->getSize($resourceNode, $this->getResourceType(), $course, $session);
    }

    /**
     * @return CDocument[]
     */
    public function findDocumentsByAuthor(int $userId)
    {
        $qb = $this->createQueryBuilder('d');

        return $qb
            ->innerJoin('d.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'l')
            ->where('l.user = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getResult()
        ;
    }

    public function countUserDocuments(User $user, Course $course, ?Session $session = null, ?CGroup $group = null): int
    {
        $qb = $this->getResourcesByCourseCreatedByUser($user, $course, $session, $group);
        $qb->select('count(resource)');
        $this->addFileTypeQueryBuilder('file', $qb);

        return $this->getCount($qb);
    }

    protected function addFileTypeQueryBuilder(string $fileType, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb);

        return $qb
            ->andWhere('resource.filetype = :filetype')
            ->setParameter('filetype', $fileType)
        ;
    }

    /**
     * Register the original SCORM ZIP under:
     *   learning_path / SCORM - {lp_id} - {lp_title} / {lp_title}.zip
     */
    public function registerScormZip(
        Course $course,
        ?Session $session,
        CLp $lp,
        UploadedFile $zip,
        ?CGroup $group = null,
    ): void {
        $em = $this->em();

        // Reuse the legacy-compatible learning_path root.
        $lpTop = $this->ensureLearningPathSystemFolder($course, $session, $group);

        // Subfolder per LP
        $lpFolderTitle = \sprintf('SCORM - %d - %s', $lp->getIid(), $this->safeTitle($lp->getTitle()));
        $lpFolder = $this->ensureFolder(
            $course,
            $lpTop,
            $lpFolderTitle,
            ResourceLink::VISIBILITY_DRAFT,
            $session,
            $group,
        );

        // ZIP file under the LP folder
        $this->createFileInFolder(
            $course,
            $lpFolder,
            $zip,
            \sprintf('SCORM ZIP for LP #%d', $lp->getIid()),
            ResourceLink::VISIBILITY_DRAFT,
            $session,
            $group,
        );

        $em->flush();
    }

    /**
     * Find the draft ZIP document registered for a SCORM Learning Path.
     */
    public function findScormZipDocument(Course $course, CLp $lp): ?CDocument
    {
        $courseRoot = $course->getResourceNode();
        if (!$courseRoot instanceof ResourceNode) {
            return null;
        }

        $parents = [$courseRoot];
        $documentsRoot = $this->getCourseDocumentsRootNode($course);
        if ($documentsRoot instanceof ResourceNode) {
            $parents[(int) $documentsRoot->getId()] = $documentsRoot;
        }

        $learningPathFolderTitles = array_values(array_unique(array_filter([
            'learning_path',
            $this->translator->trans('Learning paths'),
            $this->translator->trans('Learning path'),
            'Learning paths',
            'Learning path',
        ])));

        foreach (array_values($parents) as $parent) {
            foreach ($learningPathFolderTitles as $folderTitle) {
                $learningPathsFolder = $this->findChildNodeByTitle($parent, $folderTitle);
                if ($learningPathsFolder instanceof ResourceNode) {
                    $parents[(int) $learningPathsFolder->getId()] = $learningPathsFolder;
                }
            }
        }

        $prefix = \sprintf('SCORM - %d - ', $lp->getIid());
        $em = $this->em();

        foreach ($parents as $parent) {
            $folderQuery = $em->createQueryBuilder()
                ->select('rn')
                ->from(ResourceNode::class, 'rn')
                ->innerJoin(CDocument::class, 'd', Join::ON, 'd.resourceNode = rn')
                ->where('rn.parent = :parent')
                ->andWhere('rn.title LIKE :prefix')
                ->andWhere('d.filetype = :folderType')
                ->setParameter('parent', (int) $parent->getId())
                ->setParameter('prefix', $prefix.'%')
                ->setParameter('folderType', 'folder')
                ->setMaxResults(1)
            ;

            /** @var ResourceNode|null $folder */
            $folder = $folderQuery->getQuery()->getOneOrNullResult();
            if (!$folder instanceof ResourceNode) {
                continue;
            }

            $documentQuery = $em->createQueryBuilder()
                ->select('d')
                ->from(CDocument::class, 'd')
                ->innerJoin('d.resourceNode', 'rn')
                ->where('rn.parent = :folder')
                ->andWhere('d.filetype = :fileType')
                ->setParameter('folder', (int) $folder->getId())
                ->setParameter('fileType', 'file')
                ->orderBy('d.iid', 'DESC')
                ->setMaxResults(1)
            ;

            /** @var CDocument|null $document */
            $document = $documentQuery->getQuery()->getOneOrNullResult();
            if ($document instanceof CDocument) {
                return $document;
            }
        }

        return null;
    }

    /**
     * Remove the LP subfolder "SCORM - {lp_id} - ..." under the learning path system folder.
     */
    public function purgeScormZip(Course $course, CLp $lp): void
    {
        $em = $this->em();
        $prefix = \sprintf('SCORM - %d - ', $lp->getIid());

        $courseRoot = $course->getResourceNode();
        if ($courseRoot instanceof ResourceNode) {
            $parents = [$courseRoot];
            $documentsRoot = $this->getCourseDocumentsRootNode($course);
            if ($documentsRoot instanceof ResourceNode) {
                $parents[] = $documentsRoot;
            }

            foreach ($parents as $parent) {
                if ($this->tryDeleteFirstFolderByTitlePrefix($parent, $prefix)) {
                    $em->flush();

                    return;
                }

                $lpTop = $this->findChildNodeByTitle($parent, 'learning_path')
                    ?? $this->findChildNodeByTitle($parent, 'Learning paths');
                if ($lpTop instanceof ResourceNode && $this->tryDeleteFirstFolderByTitlePrefix($lpTop, $prefix)) {
                    $em->flush();

                    return;
                }
            }
        }
    }

    /**
     * Try to delete the first child folder whose title starts with $prefix under $parent.
     * Returns true if something was removed.
     */
    private function tryDeleteFirstFolderByTitlePrefix(ResourceNode $parent, string $prefix): bool
    {
        $em = $this->em();
        $qb = $em->createQueryBuilder()
            ->select('rn')
            ->from(ResourceNode::class, 'rn')
            ->where('rn.parent = :parent')
            ->andWhere('rn.title LIKE :prefix')
            ->setParameter('parent', (int) $parent->getId())
            ->setParameter('prefix', $prefix.'%')
            ->setMaxResults(1)
        ;

        /** @var ResourceNode|null $node */
        $node = $qb->getQuery()->getOneOrNullResult();
        if ($node) {
            $em->remove($node);

            return true;
        }

        return false;
    }

    /**
     * Find the course Documents root node.
     *
     * The Documents root is a structural ResourceNode, not a CDocument row.
     * Primary: parent = course.resourceNode
     * Fallback (legacy): parent IS NULL
     */
    public function getCourseDocumentsRootNode(Course $course): ?ResourceNode
    {
        $em = $this->em();
        $rt = $this->getResourceType();
        $courseNode = $course->getResourceNode();

        if ($courseNode) {
            $node = $em->createQuery(
                'SELECT rn
                   FROM Chamilo\CoreBundle\Entity\ResourceNode rn
                   JOIN rn.resourceType rt
                   JOIN rn.resourceLinks rl
              LEFT JOIN Chamilo\CourseBundle\Entity\CDocument rootDocument ON rootDocument.resourceNode = rn
                  WHERE rn.parent = :parent
                    AND rt = :rtype
                    AND rl.course = :course
                    AND rootDocument.iid IS NULL
               ORDER BY rn.id ASC'
            )
                ->setParameters([
                    'parent' => $courseNode,
                    'rtype' => $rt,
                    'course' => $course,
                ])
                ->setMaxResults(1)
                ->getOneOrNullResult()
            ;

            if ($node) {
                return $node;
            }
        }

        // Fallback for historical data (Documents root directly under NULL)
        return $em->createQuery(
            'SELECT rn
               FROM Chamilo\CoreBundle\Entity\ResourceNode rn
               JOIN rn.resourceType rt
               JOIN rn.resourceLinks rl
          LEFT JOIN Chamilo\CourseBundle\Entity\CDocument rootDocument ON rootDocument.resourceNode = rn
              WHERE rn.parent IS NULL
                AND rt = :rtype
                AND rl.course = :course
                AND rootDocument.iid IS NULL
           ORDER BY rn.id ASC'
        )
            ->setParameters(['rtype' => $rt, 'course' => $course])
            ->setMaxResults(1)
            ->getOneOrNullResult()
        ;
    }

    /**
     * Ensure the course "Documents" root node exists.
     * Now parent = course.resourceNode (so the tool lists it under the course).
     */
    public function ensureCourseDocumentsRootNode(Course $course): ResourceNode
    {
        if ($root = $this->getCourseDocumentsRootNode($course)) {
            return $root;
        }

        $em = $this->em();
        $type = $this->getResourceType();

        /** @var User|null $user */
        $user = $this->getEntityManager()->find(User::class, $this->userHelper->getCurrentId());

        $node = new ResourceNode();
        $node->setTitle('Documents');
        $node->setResourceType($type);
        $node->setPublic(false);

        if ($course->getResourceNode()) {
            $node->setParent($course->getResourceNode());
        }

        if ($user) {
            $node->setCreator($user);
        }

        $link = new ResourceLink();
        $link->setCourse($course);
        $link->setVisibility(ResourceLink::VISIBILITY_PUBLISHED);
        $node->addResourceLink($link);

        $em->persist($node);
        $em->flush();

        return $node;
    }

    /**
     * Create (if missing) a folder under $parent using the CDocument API path.
     * The folder is attached under the given $parent (not the course root),
     * and linked to the course (cid) and optionally the session (sid).
     */
    public function ensureFolder(
        Course $course,
        ResourceNode $parent,
        string $folderTitle,
        int $visibility = ResourceLink::VISIBILITY_DRAFT,
        ?Session $session = null,
        ?CGroup $group = null,
    ): ResourceNode {
        try {
            if ($child = $this->findChildNodeByTitle($parent, $folderTitle)) {
                return $child;
            }

            /** @var User|null $user */
            $user = $this->getEntityManager()->find(User::class, $this->userHelper->getCurrentId());
            $doc = new CDocument();
            $doc->setTitle($folderTitle);
            $doc->setFiletype('folder');
            $doc->setParentResourceNode($parent->getId());

            $link = [
                'cid' => $course->getId(),
                'visibility' => $visibility,
            ];
            if ($session && method_exists($session, 'getId')) {
                $link['sid'] = $session->getId();
            }
            if ($group instanceof CGroup) {
                $link['gid'] = $group->getIid();
            }
            $doc->setResourceLinkArray([$link]);

            if ($user) {
                $doc->setCreator($user);
            }

            $em = $this->em();
            $em->persist($doc);
            $em->flush();

            return $doc->getResourceNode();
        } catch (Throwable $e) {
            error_log('[CDocumentRepo.ensureFolder] ERROR '.$e->getMessage());

            throw $e;
        }
    }

    /**
     * Create a file under $parent using the CDocument API path.
     * The file is linked to the course (cid) and optionally the session (sid).
     */
    public function createFileInFolder(
        Course $course,
        ResourceNode $parent,
        UploadedFile $uploaded,
        string $comment,
        int $visibility,
        ?Session $session = null,
        ?CGroup $group = null,
        ?string $filetype = null,
    ): ResourceNode {
        /** @var User|null $user */
        $user = $this->getEntityManager()->find(User::class, $this->userHelper->getCurrentId());

        $title = $uploaded->getClientOriginalName();

        $doc = new CDocument();
        $doc->setTitle($title);
        $doc->setFiletype($filetype ?? 'file');
        $doc->setComment($comment);
        $doc->setParentResourceNode($parent->getId());

        $link = [
            'cid' => $course->getId(),
            'visibility' => $visibility,
        ];
        if ($session && method_exists($session, 'getId')) {
            $link['sid'] = $session->getId();
        }
        if ($group instanceof CGroup) {
            $link['gid'] = $group->getIid();
        }
        $doc->setResourceLinkArray([$link]);

        $doc->setUploadFile($uploaded);

        if ($user) {
            $doc->setCreator($user);
        }

        $em = $this->em();
        $em->persist($doc);
        $em->flush();

        return $doc->getResourceNode();
    }

    public function findChildNodeByTitle(ResourceNode $parent, string $title): ?ResourceNode
    {
        $nodes = $this->em()
            ->getRepository(ResourceNode::class)
            ->findBy([
                'parent' => $parent->getId(),
                'title' => $title,
            ])
        ;

        return $this->firstOutsideRecycleBin($nodes);
    }

    /**
     * @param ResourceNode[] $nodes
     */
    private function firstOutsideRecycleBin(array $nodes): ?ResourceNode
    {
        foreach ($nodes as $node) {
            // Plain SQL: the soft-delete filter would hide the deleted links looked for.
            $links = $this->em()->getConnection()->fetchAssociative(
                'SELECT COUNT(*) AS total, COUNT(deleted_at) AS deleted FROM resource_link WHERE resource_node_id = ? AND c_id IS NOT NULL',
                [(int) $node->getId()],
            );
            if (0 === (int) $links['deleted'] || (int) $links['deleted'] < (int) $links['total']) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Ensure the Learning Path system folder exists without creating a second
     * translated/canonical root when the course already has one.
     */
    public function ensureLearningPathSystemFolder(
        Course $course,
        ?Session $session = null,
        ?CGroup $group = null,
    ): ResourceNode {
        $courseRoot = $course->getResourceNode();
        if (!$courseRoot instanceof ResourceNode) {
            throw new RuntimeException('Course has no ResourceNode root.');
        }

        $existingFolders = $this->findLearningPathSystemFolders($course);
        $existingFolder = $this->selectEstablishedDocumentFolder($existingFolders);
        if ($existingFolder instanceof ResourceNode) {
            return $existingFolder;
        }

        return $this->ensureFolder(
            $course,
            $courseRoot,
            'learning_path',
            ResourceLink::VISIBILITY_DRAFT,
            $session,
            $group,
        );
    }

    /**
     * Ensure the folder dedicated to one Learning Path exists.
     *
     * If previous implementations created equivalent system roots such as
     * "Learning paths" and "learning_path", reuse the LP folder that already
     * contains the established content instead of creating another copy.
     */
    public function ensureLearningPathDocumentFolder(
        Course $course,
        ?Session $session,
        CLp $lp,
        ?CGroup $group = null,
    ): ResourceNode {
        $title = $this->safeTitle(html_entity_decode(strip_tags($lp->getTitle()), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $title = mb_substr($title, 0, 80);
        $folderTitle = '' !== $title ? $title : \sprintf('Learning path %d', (int) $lp->getIid());

        $existingLpFolders = [];
        foreach ($this->findLearningPathSystemFolders($course) as $systemFolder) {
            $lpFolder = $this->findChildDocumentFolderByTitle($systemFolder, $folderTitle);
            if ($lpFolder instanceof ResourceNode) {
                $existingLpFolders[] = $lpFolder;
            }
        }

        $existingLpFolder = $this->selectEstablishedDocumentFolder($existingLpFolders);
        if ($existingLpFolder instanceof ResourceNode) {
            return $existingLpFolder;
        }

        $learningPathsFolder = $this->ensureLearningPathSystemFolder($course, $session, $group);

        return $this->ensureFolder(
            $course,
            $learningPathsFolder,
            $folderTitle,
            ResourceLink::VISIBILITY_DRAFT,
            $session,
            $group,
        );
    }

    /**
     * @return ResourceNode[]
     */
    private function findLearningPathSystemFolders(Course $course): array
    {
        $courseRoot = $course->getResourceNode();
        if (!$courseRoot instanceof ResourceNode) {
            return [];
        }

        $parents = [$courseRoot];
        $documentsRoot = $this->getCourseDocumentsRootNode($course);
        if ($documentsRoot instanceof ResourceNode && $documentsRoot->getId() !== $courseRoot->getId()) {
            $parents[] = $documentsRoot;
        }

        $titles = array_values(array_unique(array_filter([
            'learning_path',
            $this->translator->trans('Learning paths'),
            $this->translator->trans('Learning path'),
            'Learning paths',
            'Learning path',
        ])));

        $folders = [];
        $seen = [];
        foreach ($parents as $parent) {
            foreach ($titles as $title) {
                $folder = $this->findChildDocumentFolderByTitle($parent, $title);
                if (!$folder instanceof ResourceNode) {
                    continue;
                }

                $folderId = (int) $folder->getId();
                if (isset($seen[$folderId])) {
                    continue;
                }

                $seen[$folderId] = true;
                $folders[] = $folder;
            }
        }

        return $folders;
    }

    /**
     * Prefer the folder that already contains the most direct document content.
     * On ties, keep the oldest ResourceNode to avoid switching between duplicate roots.
     *
     * @param ResourceNode[] $folders
     */
    private function selectEstablishedDocumentFolder(array $folders): ?ResourceNode
    {
        if ([] === $folders) {
            return null;
        }

        $rankedFolders = [];
        foreach ($folders as $folder) {
            $rankedFolders[] = [
                'folder' => $folder,
                'children' => $this->countDirectDocumentChildren($folder),
                'id' => (int) $folder->getId(),
            ];
        }

        usort(
            $rankedFolders,
            static fn (array $left, array $right): int => $right['children'] <=> $left['children']
                ?: $left['id'] <=> $right['id']
        );

        return $rankedFolders[0]['folder'];
    }

    private function countDirectDocumentChildren(ResourceNode $parent): int
    {
        return (int) $this->em()
            ->createQueryBuilder()
            ->select('COUNT(d.iid)')
            ->from(CDocument::class, 'd')
            ->innerJoin('d.resourceNode', 'rn')
            ->where('rn.parent = :parent')
            ->setParameter('parent', (int) $parent->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * Recursively list all files (not folders) under a CDocument folder by its iid.
     * Returns items ready for exporters.
     */
    public function listFilesByParentIid(int $parentIid): array
    {
        $em = $this->getEntityManager();

        /** @var CDocument|null $parentDoc */
        $parentDoc = $this->findOneBy(['iid' => $parentIid]);
        if (!$parentDoc instanceof CDocument) {
            return [];
        }

        $parentNode = $parentDoc->getResourceNode();
        if (!$parentNode instanceof ResourceNode) {
            return [];
        }

        $out = [];
        $stack = [$parentNode->getId()];

        $resourceBase = ResourceUploadDirectory::path();

        /** @var ResourceNodeRepository $rnRepo */
        $rnRepo = Container::$container->get(ResourceNodeRepository::class);

        while ($stack) {
            $pid = array_pop($stack);

            $qb = $em->createQueryBuilder()
                ->select('d', 'rn')
                ->from(CDocument::class, 'd')
                ->innerJoin('d.resourceNode', 'rn')
                ->andWhere('rn.parent = :pid')
                ->setParameter('pid', $pid)
            ;

            /** @var CDocument[] $children */
            $children = $qb->getQuery()->getResult();

            foreach ($children as $doc) {
                $filetype = (string) $doc->getFiletype();
                $rn = $doc->getResourceNode();

                if ('folder' === $filetype) {
                    if ($rn) {
                        $stack[] = $rn->getId();
                    }

                    continue;
                }

                if ('file' === $filetype) {
                    $fullPath = (string) $doc->getFullPath(); // e.g. "document/Folder/file.ext"
                    $relPath = preg_replace('#^document/+#', '', $fullPath) ?? $fullPath;

                    $absPath = $this->getAbsolutePathForDocument($doc);
                    $size = (int) $rn?->getFirstResourceFile()?->getSize();
                    if ($size <= 0 && null !== $absPath) {
                        $size = (int) filesize($absPath);
                    }

                    $out[] = [
                        'id' => (int) $doc->getIid(),
                        'path' => $relPath,
                        'size' => (int) $size,
                        'title' => (string) $doc->getTitle(),
                        'abs_path' => $absPath,
                    ];
                }
            }
        }

        return $out;
    }

    public function ensureChatSystemFolder(Course $course, ?Session $session = null): ResourceNode
    {
        return $this->ensureChatSystemFolderUnderCourseRoot($course, $session);
    }

    public function findChildDocumentFolderByTitle(ResourceNode $parent, string $title): ?ResourceNode
    {
        $em = $this->em();
        $docRt = $this->getResourceType();
        $qb = $em->createQueryBuilder()
            ->select('rn')
            ->from(ResourceNode::class, 'rn')
            ->innerJoin(CDocument::class, 'd', Join::ON, 'd.resourceNode = rn')
            ->where('rn.parent = :parent AND rn.title = :title AND rn.resourceType = :rt AND d.filetype = :ft')
            ->setParameter('parent', (int) $parent->getId())
            ->setParameter('title', $title)
            ->setParameter('rt', (int) $docRt->getId())
            ->setParameter('ft', 'folder')
            ->orderBy('rn.id', 'ASC')
        ;

        return $this->firstOutsideRecycleBin($qb->getQuery()->getResult());
    }

    public function ensureChatSystemFolderUnderCourseRoot(Course $course, ?Session $session = null): ResourceNode
    {
        $em = $this->em();

        try {
            $courseRoot = $course->getResourceNode();
            if (!$courseRoot) {
                error_log('[CDocumentRepo.ensureChatSystemFolderUnderCourseRoot] ERROR: Course has no ResourceNode root.');

                throw new RuntimeException('Course has no ResourceNode root.');
            }
            if ($child = $this->findChildDocumentFolderByTitle($courseRoot, 'chat_conversations')) {
                return $child;
            }

            if ($docsRoot = $this->getCourseDocumentsRootNode($course)) {
                if ($legacy = $this->findChildDocumentFolderByTitle($docsRoot, 'chat_conversations')) {
                    $legacy->setParent($courseRoot);
                    $em->persist($legacy);
                    $em->flush();

                    $rnRepo = Container::$container->get(ResourceNodeRepository::class);
                    if (method_exists($rnRepo, 'rebuildPaths')) {
                        $rnRepo->rebuildPaths($courseRoot);
                    }

                    return $legacy;
                }
            }

            return $this->ensureFolder(
                $course,
                $courseRoot,
                'chat_conversations',
                ResourceLink::VISIBILITY_DRAFT,
                $session
            );
        } catch (Throwable $e) {
            error_log('[CDocumentRepo.ensureChatSystemFolderUnderCourseRoot] ERROR '.$e->getMessage());

            throw $e;
        }
    }

    public function findChildDocumentFileByTitle(ResourceNode $parent, string $title): ?ResourceNode
    {
        $em = $this->em();
        $docRt = $this->getResourceType();

        $qb = $em->createQueryBuilder()
            ->select('rn')
            ->from(ResourceNode::class, 'rn')
            ->innerJoin(CDocument::class, 'd', Join::ON, 'd.resourceNode = rn')
            ->where('rn.parent = :parent')
            ->andWhere('rn.title = :title')
            ->andWhere('rn.resourceType = :rt')
            ->andWhere('d.filetype = :ft')
            ->setParameter('parent', (int) $parent->getId())
            ->setParameter('title', $title)
            ->setParameter('rt', (int) $docRt->getId())
            ->setParameter('ft', 'file')
            ->setMaxResults(1)
        ;

        /** @var ResourceNode|null $node */
        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Return absolute filesystem path for a file CDocument if resolvable; null otherwise.
     */
    public function getAbsolutePathForDocument(CDocument $doc): ?string
    {
        $file = $doc->getResourceNode()?->getFirstResourceFile();

        return $file ? Container::getResourceNodeRepository()->getLocalPath($file) : null;
        $rn = $doc->getResourceNode();
        if (!$rn) {
            return null;
        }

        /** @var ResourceNodeRepository $rnRepo */
        $rnRepo = Container::$container->get(ResourceNodeRepository::class);
        $file = $rn->getFirstResourceFile();

        /** @var ResourceFile|null $file */
        if (!$file) {
            return null;
        }

        $storedRel = (string) $rnRepo->getFilename($file);
        if ('' === $storedRel) {
            return null;
        }

        $resourceBase = ResourceUploadDirectory::path();

        $candidate = $resourceBase.$storedRel;

        return is_readable($candidate) ? $candidate : null;
    }

    private function safeTitle(string $name): string
    {
        $name = trim($name);
        $name = str_replace(['/', '\\'], '-', $name);

        return preg_replace('/\s+/', ' ', $name) ?: 'Untitled';
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        return $this->getEntityManager();
    }

    /**
     * Returns the document folders for a given course/session/group context,
     * as [ document_iid => "Full/Path/To/Folder" ].
     *
     * This implementation uses ResourceLink as the main source,
     * assuming ResourceLink has a parent (context-aware hierarchy).
     */
    public function getAllFoldersForContext(
        Course $course,
        ?Session $session = null,
        ?CGroup $group = null,
        bool $canSeeInvisible = false,
        bool $getInvisibleList = false
    ): array {
        $em = $this->getEntityManager();

        $qb = $em->createQueryBuilder()
            ->select('d')
            ->from(CDocument::class, 'd')
            ->innerJoin('d.resourceNode', 'rn')
            ->innerJoin('rn.resourceLinks', 'rl')
            ->where('rl.course = :course')
            ->andWhere('d.filetype = :folderType')
            ->andWhere('rl.deletedAt IS NULL')
            ->setParameter('course', (int) $course->getId())
            ->setParameter('folderType', 'folder')
        ;

        // Session filter
        if (null !== $session) {
            $qb
                ->andWhere('rl.session = :session')
                ->setParameter('session', (int) $session->getId())
            ;
        } else {
            // In C2 many "global course documents" have session = NULL
            $qb->andWhere('rl.session IS NULL');
        }

        // Group filter
        if (null !== $group) {
            $qb
                ->andWhere('rl.group = :group')
                ->setParameter('group', (int) $group->getIid())
            ;
        } else {
            $qb->andWhere('rl.group IS NULL');
        }

        // Visibility
        if (!$canSeeInvisible) {
            if ($getInvisibleList) {
                // Only non-published folders (hidden/pending/etc.)
                $qb
                    ->andWhere('rl.visibility <> :published')
                    ->setParameter('published', ResourceLink::VISIBILITY_PUBLISHED)
                ;
            } else {
                // Only visible folders
                $qb
                    ->andWhere('rl.visibility = :published')
                    ->setParameter('published', ResourceLink::VISIBILITY_PUBLISHED)
                ;
            }
        }
        // If $canSeeInvisible = true, do not filter by visibility (see everything).

        /** @var CDocument[] $documents */
        $documents = $qb->getQuery()->getResult();

        if (empty($documents)) {
            return [];
        }

        // 1) Index by ResourceLink id to be able to rebuild the path using the parent link
        $linksById = [];

        foreach ($documents as $doc) {
            if (!$doc instanceof CDocument) {
                continue;
            }

            $node = $doc->getResourceNode();
            if (!$node instanceof ResourceNode) {
                continue;
            }

            $links = $node->getResourceLinks();
            if (!$links instanceof Collection) {
                continue;
            }

            $matchingLink = null;

            foreach ($links as $candidate) {
                if (!$candidate instanceof ResourceLink) {
                    continue;
                }

                // Deleted links must be ignored
                if (null !== $candidate->getDeletedAt()) {
                    continue;
                }

                // Match same course
                if ($candidate->getCourse()?->getId() !== $course->getId()) {
                    continue;
                }

                // Match same session context
                if (null !== $session) {
                    if ($candidate->getSession()?->getId() !== $session->getId()) {
                        continue;
                    }
                } else {
                    if (null !== $candidate->getSession()) {
                        continue;
                    }
                }

                // Match same group context
                if (null !== $group) {
                    if ($candidate->getGroup()?->getIid() !== $group->getIid()) {
                        continue;
                    }
                } else {
                    if (null !== $candidate->getGroup()) {
                        continue;
                    }
                }

                // Visibility filter (when not allowed to see invisible items)
                if (!$canSeeInvisible) {
                    $visibility = $candidate->getVisibility();

                    if ($getInvisibleList) {
                        // We only want non-published items
                        if (ResourceLink::VISIBILITY_PUBLISHED === $visibility) {
                            continue;
                        }
                    } else {
                        // We only want published items
                        if (ResourceLink::VISIBILITY_PUBLISHED !== $visibility) {
                            continue;
                        }
                    }
                }

                $matchingLink = $candidate;

                break;
            }

            if (!$matchingLink instanceof ResourceLink) {
                // No valid link for this context, skip
                continue;
            }

            $linksById[(int) $matchingLink->getId()] = [
                'doc' => $doc,
                'link' => $matchingLink,
                'node' => $node,
                'parent_id' => $matchingLink->getParent()?->getId(),
                'title' => $node->getTitle(),
            ];
        }

        if (empty($linksById)) {
            return [];
        }

        // 2) Build full folder paths per context (using ResourceLink.parent)
        $pathCache = [];
        $folders = [];

        foreach ($linksById as $id => $data) {
            $path = $this->buildFolderPathForLink($id, $linksById, $pathCache);

            if ('' === $path) {
                continue;
            }

            /** @var CDocument $doc */
            $doc = $data['doc'];

            // Keep the key as CDocument iid (as before)
            $folders[$doc->getIid()] = $path;
        }

        if (empty($folders)) {
            return [];
        }

        // Natural sort so that paths appear in a human-friendly order
        natsort($folders);

        // If the caller explicitly requested the invisible list, the filtering was done above
        return $folders;
    }

    /**
     * Rebuild the "Parent folder/Child folder/..." path for a folder ResourceLink,
     * walking up the parent chain until a link without parent is found.
     *
     * Uses a small cache to avoid recalculating the same paths many times.
     *
     * @param array<int, array<string,mixed>> $linksById
     * @param array<int, string>              $pathCache
     */
    private function buildFolderPathForLink(
        int $id,
        array $linksById,
        array &$pathCache
    ): string {
        if (isset($pathCache[$id])) {
            return $pathCache[$id];
        }

        if (!isset($linksById[$id])) {
            return $pathCache[$id] = '';
        }

        $current = $linksById[$id];
        $segments = [$current['title']];

        $parentId = $current['parent_id'] ?? null;
        $guard = 0;

        while (null !== $parentId && isset($linksById[$parentId]) && $guard < 50) {
            $parent = $linksById[$parentId];
            array_unshift($segments, $parent['title']);
            $parentId = $parent['parent_id'] ?? null;
            $guard++;
        }

        $path = implode('/', $segments);

        return $pathCache[$id] = $path;
    }

    /**
     * Compute document storage usage breakdown for a course.
     *
     * - Counts only the "document" tool (resource_type_group = document resource type id).
     * - Deduplicates by ResourceFile ID to avoid double counting when the same file is linked multiple times.
     * - Classifies each file into the most specific context:
     *   group > session > course
     *
     * @return array{
     *   course: int,
     *   sessions: int,
     *   groups: int,
     *   used: int
     * }
     */
    public function getDocumentUsageBreakdownByCourse(Course $course): array
    {
        $courseId = (int) $course->getId();
        $conn = $this->getEntityManager()->getConnection();
        $sql = <<<'SQL'
        SELECT
            rf.id          AS file_id,
            MAX(rf.size)   AS file_size,
            MAX(COALESCE(rl.session_id, 0)) AS session_id,
            MAX(COALESCE(rl.group_id, 0))   AS group_id
        FROM resource_file rf
        INNER JOIN resource_node rn ON rn.id = rf.resource_node_id
        INNER JOIN c_document d ON d.resource_node_id = rn.id
        INNER JOIN resource_link rl ON rl.resource_node_id = rn.id
        WHERE rl.deleted_at IS NULL
          AND rl.c_id = :courseId
          AND rf.size IS NOT NULL
          AND d.filetype <> 'folder'
        GROUP BY rf.id
        SQL;

        $rows = $conn->fetchAllAssociative($sql, ['courseId' => $courseId]);

        $bytesCourse = 0;
        $bytesSessions = 0;
        $bytesGroups = 0;

        foreach ($rows as $row) {
            $size = (int) ($row['file_size'] ?? 0);
            $sid = (int) ($row['session_id'] ?? 0);
            $gid = (int) ($row['group_id'] ?? 0);

            if ($gid > 0) {
                $bytesGroups += $size;

                continue;
            }

            if ($sid > 0) {
                $bytesSessions += $size;

                continue;
            }

            $bytesCourse += $size;
        }

        $used = $bytesCourse + $bytesSessions + $bytesGroups;

        return [
            'course' => $bytesCourse,
            'sessions' => $bytesSessions,
            'groups' => $bytesGroups,
            'used' => $used,
        ];
    }

    public function getCourseStorageUsedBytes(Course $course): int
    {
        $courseId = (int) $course->getId();
        if ($courseId <= 0) {
            return 0;
        }

        $conn = $this->getEntityManager()->getConnection();
        $sql = <<<'SQL'
        SELECT COALESCE(SUM(t.size), 0) AS used_bytes
        FROM (
            SELECT rf.id AS file_id, MAX(rf.size) AS size
            FROM resource_file rf
            INNER JOIN resource_node rn ON rn.id = rf.resource_node_id
            INNER JOIN resource_link rl ON rl.resource_node_id = rn.id
            WHERE rl.deleted_at IS NULL
              AND rl.c_id = :courseId
              AND rf.size IS NOT NULL
            GROUP BY rf.id
        ) t
        SQL;

        $used = $conn->fetchOne($sql, [
            'courseId' => $courseId,
        ]);

        return (int) ($used ?? 0);
    }

    /**
     * Lists the document FILES of one course context, for the special export: base content of the
     * course ($session null) or content added in one session. Group documents are left out, as are
     * deleted links and learning path system folders. Each entry carries the path relative to the
     * course (folder titles, then the file's original name), never the stored hashed name. "draft" is
     * true when the document is not published in this context (draft or pending link, as
     * ResourceLink::isPublished()); only the link of the context being listed counts, not the one of
     * a parent folder.
     *
     * @return list<array{nodeId: int, path: string, draft: bool}>
     */
    public function findCourseFilesForExport(Course $course, ?Session $session = null): array
    {
        $courseId = (int) $course->getId();
        $courseNodeId = (int) $course->getResourceNode()?->getId();

        $qb = $this->em()->createQueryBuilder()
            ->select('rn.id AS nodeId', 'rn.title AS nodeTitle', 'IDENTITY(rn.parent) AS parentId')
            ->addSelect('rl.visibility AS linkVisibility', 'rf.originalName AS fileName', 'rf.metadata AS fileMetadata', 'IDENTITY(rf.accessUrl) AS fileUrlId')
            ->from(CDocument::class, 'd')
            ->innerJoin('d.resourceNode', 'rn')
            ->innerJoin('rn.resourceFiles', 'rf')
            ->innerJoin('rn.resourceLinks', 'rl')
            ->where('rl.course = :course')
            ->andWhere('d.filetype = :fileType')
            ->andWhere('rl.deletedAt IS NULL')
            ->andWhere('rl.group IS NULL')
            ->setParameter('course', $courseId)
            ->setParameter('fileType', 'file')
            ->orderBy('rn.id', 'ASC')
            ->addOrderBy('rf.id', 'ASC')
        ;

        if ($session instanceof Session) {
            $qb->andWhere('rl.session = :session')->setParameter('session', (int) $session->getId());
        } else {
            $qb->andWhere('rl.session IS NULL');
        }

        // One entry per node: the file without access URL wins over a URL-specific copy, and the
        // alternative formats generated from a document are not documents of their own.
        $files = [];
        $published = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            // Oracle reads the NULL of IDENTITY() as an empty string.
            $row['parentId'] = '' === (string) ($row['parentId'] ?? '') ? null : $row['parentId'];
            $row['fileUrlId'] = '' === (string) ($row['fileUrlId'] ?? '') ? null : $row['fileUrlId'];
            $metadata = $row['fileMetadata'] ?? [];
            if (\is_array($metadata) && isset($metadata['chamilo_document_format']['source_id'])) {
                continue;
            }

            $nodeId = (int) $row['nodeId'];
            $published[$nodeId] = ($published[$nodeId] ?? false)
                || ResourceLink::VISIBILITY_PUBLISHED === (int) $row['linkVisibility'];
            if (isset($files[$nodeId]) && null === $files[$nodeId]['urlId']) {
                continue;
            }
            if (isset($files[$nodeId]) && null !== $row['fileUrlId']) {
                continue;
            }

            $files[$nodeId] = [
                'parentId' => null === $row['parentId'] ? null : (int) $row['parentId'],
                'name' => '' !== (string) $row['fileName'] ? (string) $row['fileName'] : (string) $row['nodeTitle'],
                'urlId' => $row['fileUrlId'],
            ];
        }

        if ([] === $files) {
            return [];
        }

        $folders = $this->loadAncestorFolders(
            array_values(array_filter(array_column($files, 'parentId'))),
            $courseNodeId
        );

        $entries = [];
        foreach ($files as $nodeId => $file) {
            $segments = [];
            $parentId = $file['parentId'];
            $guard = 0;
            while (null !== $parentId && $parentId !== $courseNodeId && isset($folders[$parentId]) && $guard < 50) {
                if (null !== $folders[$parentId]['title']) {
                    array_unshift($segments, $folders[$parentId]['title']);
                }
                $parentId = $folders[$parentId]['parentId'];
                ++$guard;
            }

            if ([] !== $segments && \in_array($segments[0], self::LEARNING_PATH_SYSTEM_FOLDERS, true)) {
                continue;
            }

            $segments[] = $file['name'];
            $entries[] = ['nodeId' => $nodeId, 'path' => implode('/', $segments), 'draft' => !($published[$nodeId] ?? false)];
        }

        return $entries;
    }

    /**
     * Loads, level by level, the ancestors of the given nodes up to the course node.
     * A node that is not a document (the structural "Documents" root) has a null title: it is not
     * part of the path.
     *
     * @param list<int> $nodeIds
     *
     * @return array<int, array{title: ?string, parentId: ?int}>
     */
    private function loadAncestorFolders(array $nodeIds, int $courseNodeId): array
    {
        $folders = [];
        $pending = array_values(array_unique($nodeIds));
        $guard = 0;

        while ([] !== $pending && $guard < 50) {
            $rows = $this->em()->createQueryBuilder()
                ->select('rn.id AS id', 'rn.title AS title', 'IDENTITY(rn.parent) AS parentId', 'ancestorDoc.iid AS documentId')
                ->from(ResourceNode::class, 'rn')
                ->leftJoin(CDocument::class, 'ancestorDoc', Join::ON, 'ancestorDoc.resourceNode = rn')
                ->where('rn.id IN (:ids)')
                ->setParameter('ids', $pending, ArrayParameterType::INTEGER)
                ->getQuery()
                ->getArrayResult()
            ;

            $pending = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $parentId = '' === (string) ($row['parentId'] ?? '') ? null : (int) $row['parentId'];
                $folders[$id] = [
                    'title' => null === $row['documentId'] ? null : (string) $row['title'],
                    'parentId' => $parentId,
                ];
                if (null !== $parentId && $parentId !== $courseNodeId && !isset($folders[$parentId])) {
                    $pending[] = $parentId;
                }
            }
            $pending = array_values(array_unique($pending));
            ++$guard;
        }

        return $folders;
    }
}
