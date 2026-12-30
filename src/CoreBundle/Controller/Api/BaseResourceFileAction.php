<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Mcp\Dto\ResourceFileInput;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\ResourceLinkRepository;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CoreBundle\Security\Upload\AntivirusGuard;
use Chamilo\CoreBundle\Security\Upload\UploadFilenamePolicy;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use DateTime;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use DOMDocument;
use DOMElement;
use Exception;
use InvalidArgumentException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use ZipArchive;

use const LIBXML_NOERROR;
use const LIBXML_NONET;
use const LIBXML_NOWARNING;
use const PATHINFO_EXTENSION;

class BaseResourceFileAction
{
    public static function setLinks(AbstractResource $resource, EntityManagerInterface $em): void
    {
        $resourceNode = $resource->getResourceNode();
        if (null === $resourceNode) {
            // Nothing to do if there is no resource node.
            return;
        }

        /** @var ResourceNode|null $parentNode */
        $parentNode = $resourceNode->getParent();

        /** @var ResourceLinkRepository $resourceLinkRepo */
        $resourceLinkRepo = $em->getRepository(ResourceLink::class);

        $links = $resource->getResourceLinkArray();
        if ($links) {
            $groupRepo = $em->getRepository(CGroup::class);
            $courseRepo = $em->getRepository(Course::class);
            $sessionRepo = $em->getRepository(Session::class);
            $userRepo = $em->getRepository(User::class);

            foreach ($links as $link) {
                $resourceLink = new ResourceLink();
                $linkSet = false;

                $course = null;
                $session = null;
                $group = null;
                $user = null;

                if (isset($link['cid']) && !empty($link['cid'])) {
                    $course = $courseRepo->find((int) $link['cid']);
                    if (null !== $course) {
                        $linkSet = true;
                        $resourceLink->setCourse($course);
                    } else {
                        throw new InvalidArgumentException(\sprintf('Course #%s does not exist', $link['cid']));
                    }
                }

                if (isset($link['sid']) && !empty($link['sid'])) {
                    $session = $sessionRepo->find((int) $link['sid']);
                    if (null !== $session) {
                        $linkSet = true;
                        $resourceLink->setSession($session);
                    } else {
                        throw new InvalidArgumentException(\sprintf('Session #%s does not exist', $link['sid']));
                    }
                }

                if (isset($link['gid']) && !empty($link['gid'])) {
                    $group = $groupRepo->find((int) $link['gid']);
                    if (null !== $group) {
                        $linkSet = true;
                        $resourceLink->setGroup($group);
                    } else {
                        throw new InvalidArgumentException(\sprintf('Group #%s does not exist', $link['gid']));
                    }
                }

                if (isset($link['uid']) && !empty($link['uid'])) {
                    $user = $userRepo->find((int) $link['uid']);
                    if (null !== $user) {
                        $linkSet = true;
                        $resourceLink->setUser($user);
                    } else {
                        throw new InvalidArgumentException(\sprintf('User #%s does not exist', $link['uid']));
                    }
                }

                if (isset($link['visibility'])) {
                    $resourceLink->setVisibility((int) $link['visibility']);
                } else {
                    throw new InvalidArgumentException('Link needs a visibility key');
                }

                if ($linkSet) {
                    // Attach the node to the link.
                    $resourceLink->setResourceNode($resourceNode);

                    // If the resource has a parent node, try to resolve the parent link
                    // in the same context so we can maintain a context-aware hierarchy.
                    if ($parentNode instanceof ResourceNode) {
                        $parentLink = $resourceLinkRepo->findParentLinkForContext(
                            $parentNode,
                            $course,
                            $session,
                            $group,
                            null,
                            $user
                        );

                        if (null !== $parentLink) {
                            $resourceLink->setParent($parentLink);
                        }
                    }

                    $em->persist($resourceLink);
                    $resourceNode->addResourceLink($resourceLink);
                }
            }
        }

        // Use by Chamilo not api platform.
        $links = $resource->getResourceLinkEntityList();
        if ($links) {
            foreach ($links as $link) {
                $resource->getResourceNode()->addResourceLink($link);
                $em->persist($link);
            }
        }
    }

    /**
     * Builds the canonical resource link list from the request course context.
     *
     * The course/session/group that gate the operation's `security:` expression
     * are resolved by CidReqListener and stored in the session (the contextual
     * ROLE_CURRENT_COURSE_* roles are computed from there). That session context
     * is therefore the single source of truth for the link binding, so we ignore
     * any cid/sid/gid sent in the request body and only keep the caller-provided
     * visibility. This closes the IDOR where the body could target a foreign
     * course regardless of the gated context.
     *
     * $course is for in-process callers only — the MCP tools and the AI media
     * storage service, which build a synthetic Request and never pass through
     * CidReqListener, so there is no session context to read. They already hold
     * the course as a first-class argument and their own authorization gates it.
     * A real HTTP request must never reach this parameter: leave it null and the
     * session stays the single source of truth. Session and group are not part of
     * the override, since those callers only ever create base-course content.
     *
     * @param array<int, mixed> $bodyResourceLinkList resource link entries parsed from the request body
     *
     * @return array<int, array<string, int>> a single link bound to the current course context
     */
    protected function buildResourceLinkListFromContext(
        CidReqHelper $cidReqHelper,
        array $bodyResourceLinkList,
        int $defaultVisibility = ResourceLink::VISIBILITY_PUBLISHED,
        ?Course $course = null
    ): array {
        $cid = (int) ($course ?? $cidReqHelper->getCourseEntity())?->getId();
        $sid = null === $course ? (int) $cidReqHelper->getSessionEntity()?->getId() : 0;
        $gid = null === $course ? (int) $cidReqHelper->getGroupEntity()?->getIid() : 0;

        // Visibility is the only field still honored from the body.
        $visibility = $defaultVisibility;
        $first = $bodyResourceLinkList[0] ?? null;
        if (\is_array($first) && isset($first['visibility'])) {
            $visibility = (int) $first['visibility'];
        }

        $link = ['visibility' => $visibility];
        if ($cid > 0) {
            $link['cid'] = $cid;
        }
        if ($sid > 0) {
            $link['sid'] = $sid;
        }
        if ($gid > 0) {
            $link['gid'] = $gid;
        }

        return [$link];
    }

    /**
     * The body picks where inside the current course the new node lands; it must never point
     * the parent at another course's tree. buildResourceLinkListFromContext() already forces
     * the link binding, so without this a teacher could nest a node under a foreign course
     * while its link stayed in their own — the node ends up in someone else's path, quota and
     * subtree. Callers without a course context (personal files, ...) are left untouched.
     *
     * $course carries the same in-process-only meaning as in
     * buildResourceLinkListFromContext(): it lets a caller with no session context
     * still get the parent checked instead of skipping the guard.
     */
    protected function assertParentNodeIsInCurrentCourse(
        CidReqHelper $cidReqHelper,
        int $parentResourceNodeId,
        EntityManagerInterface $em,
        ?Course $course = null
    ): void {
        $courseNode = ($course ?? $cidReqHelper->getCourseEntity())?->getResourceNode();
        if (null === $courseNode) {
            return;
        }

        $parentNode = $em->getRepository(ResourceNode::class)->find($parentResourceNodeId);
        if (null === $parentNode) {
            throw new AccessDeniedHttpException('The parent resource node does not exist.');
        }

        if ((int) $parentNode->getId() === (int) $courseNode->getId()) {
            return;
        }

        // Materialized paths end each segment with "-<id>/", so the prefix cannot match a
        // different course by accident.
        if (!str_starts_with((string) $parentNode->getPath(), (string) $courseNode->getPath())) {
            throw new AccessDeniedHttpException('The parent resource node does not belong to the current course.');
        }
    }

    /**
     * The parent for a new node: the body's one, checked against the current course, or else the
     * course node. Always giving one keeps ResourceListener from falling back to an unchecked
     * parentResourceNodeId from the query. Null only without a course context.
     */
    protected function resolveParentNodeInCurrentCourse(
        CidReqHelper $cidReqHelper,
        mixed $parentResourceNodeId,
        EntityManagerInterface $em
    ): ?int {
        if (!empty($parentResourceNodeId)) {
            $this->assertParentNodeIsInCurrentCourse($cidReqHelper, (int) $parentResourceNodeId, $em);

            return (int) $parentResourceNodeId;
        }

        return $cidReqHelper->getCourseEntity()?->getResourceNode()?->getId();
    }

    /**
     * A resource referenced by id from the body (e.g. a link category) must already live in
     * the current course, otherwise a teacher could attach their content to another course's.
     */
    protected function assertResourceBelongsToCurrentCourse(AbstractResource $resource, CidReqHelper $cidReqHelper): void
    {
        $courseId = (int) $cidReqHelper->getCourseEntity()?->getId();

        foreach ($resource->getResourceNode()?->getResourceLinks() ?? [] as $resourceLink) {
            if ($courseId > 0 && $courseId === (int) $resourceLink->getCourse()?->getId()) {
                return;
            }
        }

        throw new AccessDeniedHttpException('The resource does not belong to the current course.');
    }

    /**
     * Resource links from the body may only bind the resource to the course, session and group
     * that gated the request.
     *
     * @param array<int, mixed> $links
     */
    protected function assertResourceLinksInCurrentContext(array $links, CidReqHelper $cidReqHelper): void
    {
        $courseId = (int) $cidReqHelper->getCourseEntity()?->getId();
        $sessionId = (int) $cidReqHelper->getSessionEntity()?->getId();
        $groupId = (int) $cidReqHelper->getGroupEntity()?->getIid();

        foreach ($links as $link) {
            if (!\is_array($link)
                || 0 === $courseId
                || $courseId !== (int) ($link['cid'] ?? 0)
                || $sessionId !== (int) ($link['sid'] ?? 0)
                || $groupId !== (int) ($link['gid'] ?? 0)
                || !empty($link['uid'])
                || !empty($link['ugid'])
            ) {
                throw new AccessDeniedHttpException('The resource link is outside the current course context.');
            }
        }
    }

    /**
     * A personal file is only ever shared with other users, never published into a course.
     *
     * @param array<int, mixed> $links
     */
    protected function assertResourceLinksAreUserShares(array $links): void
    {
        foreach ($links as $link) {
            if (!\is_array($link)
                || empty($link['uid'])
                || !empty($link['cid'])
                || !empty($link['sid'])
                || !empty($link['gid'])
                || !empty($link['ugid'])
            ) {
                throw new AccessDeniedHttpException('A personal file can only be shared with users.');
            }
        }
    }

    /**
     * A move keeps the node inside the course or user tree it already belongs to.
     */
    protected function assertParentNodeIsInSameTree(ResourceNode $resourceNode, ResourceNode $newParent): void
    {
        $root = $resourceNode->getParent();
        while (null !== $root && !\in_array($root->getResourceType()->getTitle(), ['courses', 'users'], true)) {
            $root = $root->getParent();
        }

        // Materialized paths end each segment with "-<id>/", so the prefix cannot match another tree.
        if (null === $root || !str_starts_with((string) $newParent->getPath(), (string) $root->getPath())) {
            throw new AccessDeniedHttpException('The parent resource node is outside the resource tree.');
        }
    }

    /**
     * @todo use this function inside handleCreateFileRequest
     */
    protected function handleCreateRequest(
        AbstractResource $resource,
        ResourceRepository $resourceRepository,
        Request $request,
        CidReqHelper $cidReqHelper,
        EntityManagerInterface $em
    ): array {
        $contentData = $request->getContent();

        if (!empty($contentData)) {
            $contentData = json_decode($contentData, true);
            $title = $contentData['title'] ?? '';
            $rawParent = $contentData['parentResourceNodeId'] ?? 0;
            $parentResourceNodeId = (int) ($this->normalizeNodeId($rawParent) ?? 0);
            $resourceLinkList = $contentData['resourceLinkList'] ?? [];
            if (empty($resourceLinkList)) {
                $resourceLinkList = $contentData['resourceLinkListFromEntity'] ?? [];
            }
        } else {
            $contentData = $request->request->all();
            $title = $request->request->get('title');
            $rawParent = $request->request->get('parentResourceNodeId');
            $parentResourceNodeId = (int) ($this->normalizeNodeId($rawParent) ?? 0);
            $resourceLinkList = ($request->request->get('resourceLinkList') ?? []);
            if (!empty($resourceLinkList)) {
                $resourceLinkList = !str_contains($resourceLinkList, '[') ? json_decode('['.$resourceLinkList.']', true) : json_decode($resourceLinkList, true);
                if (empty($resourceLinkList)) {
                    $message = 'resourceLinkList is not a valid json. Use for example: [{"cid":1, "visibility":1}]';

                    throw new InvalidArgumentException($message);
                }
            }
        }

        if (0 === $parentResourceNodeId) {
            throw new Exception('Parameter parentResourceNodeId int value is needed');
        }

        $this->assertParentNodeIsInCurrentCourse($cidReqHelper, $parentResourceNodeId, $em);

        $resource->setParentResourceNode($parentResourceNodeId);

        if (empty($title)) {
            throw new InvalidArgumentException('title is required');
        }

        $resource->setResourceName($title);

        // Set resource link list if exists.
        if (!empty($resourceLinkList)) {
            $resource->setResourceLinkArray($resourceLinkList);
        }

        return $contentData;
    }

    /**
     * @template T of object
     *
     * @param ResourceRepository<T> $resourceRepository
     */
    public function handleCreateCommentRequest(
        AbstractResource $resource,
        ResourceRepository $resourceRepository,
        Request $request,
        EntityManager $em,
        CidReqHelper $cidReqHelper,
        string $fileExistsOption = '',
        ?TranslatorInterface $translator = null
    ): array {
        $title = $request->request->get('comment', '');
        $rawParent = $request->request->get('parentResourceNodeId');
        $parentResourceNodeId = (int) ($this->normalizeNodeId($rawParent) ?? 0);
        $fileType = $request->request->get('filetype');
        $uploadedFile = null;

        if (empty($fileType)) {
            throw new Exception('filetype needed: folder or file');
        }

        if (0 === $parentResourceNodeId) {
            throw new Exception('parentResourceNodeId int value needed');
        }

        $this->assertParentNodeIsInCurrentCourse($cidReqHelper, $parentResourceNodeId, $em);

        $resource->setParentResourceNode($parentResourceNodeId);

        if ($request->files->count() > 0 && $request->files->has('uploadFile')) {
            /** @var UploadedFile $uploadedFile */
            $uploadedFile = $request->files->get('uploadFile');
            $resource->setUploadFile($uploadedFile);
        }

        return [
            'title' => $title,
            'filename' => $uploadedFile?->getClientOriginalName(),
            'filetype' => $fileType,
        ];
    }

    /**
     * @template TResource of object
     *
     * @param ResourceRepository<TResource> $resourceRepository
     *
     * @return array<string, mixed>
     */
    /**
     * The request-shaped face of handleCreateFile(), for the API actions.
     *
     * @template TResource of object
     *
     * @param ResourceRepository<TResource> $resourceRepository
     * @param ?array<int, mixed>            $resourceLinkListOverride the link bindings the controller forces from the gated context
     *
     * @return array<string, mixed>
     */
    public function handleCreateFileRequest(
        AbstractResource $resource,
        ResourceRepository $resourceRepository,
        Request $request,
        EntityManager $em,
        CidReqHelper $cidReqHelper,
        string $fileExistsOption = '',
        ?TranslatorInterface $translator = null,
        ?CourseRepository $courseRepository = null,
        ?CourseHelper $courseHelper = null,
        ?array $resourceLinkListOverride = null,
        ?Course $course = null
    ): array {
        return $this->handleCreateFile(
            $resource,
            $resourceRepository,
            $this->resourceFileInputFromRequest($request, $resourceLinkListOverride),
            $em,
            $cidReqHelper,
            $fileExistsOption,
            $translator,
            $courseRepository,
            $courseHelper,
            $course
        );
    }

    /**
     * Reads a create-file request into the typed input handleCreateFile() takes.
     *
     * @param ?array<int, mixed> $resourceLinkListOverride
     */
    protected function resourceFileInputFromRequest(
        Request $request,
        ?array $resourceLinkListOverride = null
    ): ResourceFileInput {
        $contentData = $request->getContent();

        if (!empty($contentData)) {
            $contentData = json_decode($contentData, true);
            $title = $contentData['title'] ?? '';
            $comment = $contentData['comment'] ?? '';
            $rawParent = $contentData['parentResourceNodeId'] ?? 0;
            $parentResourceNodeId = (int) ($this->normalizeNodeId($rawParent) ?? 0);
            $fileType = $contentData['filetype'] ?? '';
            $resourceLinkList = $contentData['resourceLinkList'] ?? [];
            $language = \array_key_exists('language', (array) $contentData)
                ? (string) $contentData['language']
                : null;
        } else {
            $title = $request->request->get('title');
            $comment = $request->request->get('comment');
            $rawParent = $request->request->get('parentResourceNodeId');
            $parentResourceNodeId = (int) ($this->normalizeNodeId($rawParent) ?? 0);
            $fileType = $request->request->get('filetype');
            $resourceLinkList = ($request->request->get('resourceLinkList') ?? []);
            if (!empty($resourceLinkList)) {
                $resourceLinkList = !str_contains($resourceLinkList, '[')
                    ? json_decode('['.$resourceLinkList.']', true)
                    : json_decode($resourceLinkList, true);

                if (empty($resourceLinkList)) {
                    $message = 'resourceLinkList is not a valid json. Use for example: [{"cid":1, "visibility":1}]';

                    throw new InvalidArgumentException($message);
                }
            }
            $language = $request->request->has('language')
                ? (string) $request->request->get('language')
                : null;
        }

        // The controller may force the link context (cid/sid/gid) from the
        // session-resolved course, ignoring whatever the body sent.
        if (null !== $resourceLinkListOverride) {
            $resourceLinkList = $resourceLinkListOverride;
        }

        $uploadFile = null;
        if ($request->files->count() > 0) {
            if (!$request->files->has('uploadFile')) {
                throw new BadRequestHttpException('"uploadFile" is required');
            }

            $uploadFile = $request->files->get('uploadFile');
        }

        return new ResourceFileInput(
            filetype: (string) $fileType,
            parentResourceNodeId: $parentResourceNodeId,
            title: null === $title ? null : (string) $title,
            comment: (string) $comment,
            resourceLinkList: \is_array($resourceLinkList) ? $resourceLinkList : [],
            uploadFile: $uploadFile instanceof UploadedFile ? $uploadFile : null,
            contentFile: $request->request->has('contentFile')
                ? (string) $request->request->get('contentFile')
                : null,
            contentFileExtension: strtolower(trim((string) $request->request->get('contentFileExtension', 'html'))),
            contentFileMimeType: strtolower(trim((string) $request->request->get('contentFileMimeType', 'text/html'))),
            language: $language,
        );
    }

    /**
     * @template TResource of object
     *
     * @param ResourceRepository<TResource> $resourceRepository
     *
     * @return array<string, mixed>
     */
    public function handleCreateFile(
        AbstractResource $resource,
        ResourceRepository $resourceRepository,
        ResourceFileInput $input,
        EntityManager $em,
        CidReqHelper $cidReqHelper,
        string $fileExistsOption = '',
        ?TranslatorInterface $translator = null,
        ?CourseRepository $courseRepository = null,
        ?CourseHelper $courseHelper = null,
        ?Course $course = null
    ): array {
        $title = $input->title;
        $comment = $input->comment;
        $parentResourceNodeId = $input->parentResourceNodeId;
        $fileType = $input->filetype;
        $resourceLinkList = $input->resourceLinkList;

        if (empty($fileType)) {
            throw new Exception('filetype needed: folder or file');
        }

        if (0 === $parentResourceNodeId) {
            throw new Exception('parentResourceNodeId int value needed');
        }

        // A personal file never lives in a course tree, even when it is uploaded from a course page.
        // Its callers check the parent with StorageQuotaService::assertPersonalParent() instead.
        if (!$resource instanceof PersonalFile) {
            $this->assertParentNodeIsInCurrentCourse($cidReqHelper, $parentResourceNodeId, $em, $course);
        }

        $resource->setParentResourceNode($parentResourceNodeId);

        $uploadedFile = null;

        switch ($fileType) {
            case 'certificate':
            case 'file':
                $content = (string) $input->contentFile;

                $fileParsed = false;

                if ($input->uploadFile instanceof UploadedFile) {
                    $uploadedFile = $input->uploadFile;

                    $title = (string) $uploadedFile->getClientOriginalName();
                    if (empty($title)) {
                        throw new InvalidArgumentException('title is required');
                    }

                    // Handle overwrite/rename/nothing when same title already exists under parent
                    if (!empty($fileExistsOption)) {
                        $existingDocument = $resourceRepository->findByTitleAndParentResourceNode($title, $parentResourceNodeId);
                        if ($existingDocument instanceof CDocument) {
                            if ('overwrite' === $fileExistsOption) {
                                // Quota check with delta: new - old
                                $oldBytes = 0;
                                $existingNode = $existingDocument->getResourceNode();
                                if ($existingNode?->hasDocumentAlternativeFormats()) {
                                    throw new BadRequestHttpException('Remove the alternative formats before replacing the original file.');
                                }
                                $existingFile = $existingNode?->getFirstResourceFile();
                                if ($existingFile instanceof ResourceFile) {
                                    $oldBytes = (int) ($existingFile->getSize() ?? 0);
                                }

                                $newBytes = (int) ($uploadedFile->getSize() ?? 0);
                                $this->assertQuotaForRequest($courseHelper, $em, $parentResourceNodeId, $resourceLinkList, $newBytes, $oldBytes);
                                $existingDocument->setTitle($title);
                                $existingDocument->setComment($comment);
                                $existingDocument->setFiletype($fileType);

                                $resourceNode = $existingDocument->getResourceNode();
                                $resourceFile = $resourceNode->getFirstResourceFile();
                                if ($resourceFile instanceof ResourceFile) {
                                    $resourceFile->setFile($uploadedFile);
                                    $em->persist($resourceFile);
                                } else {
                                    $existingDocument->setUploadFile($uploadedFile);
                                }

                                $resourceNode->setUpdatedAt(new DateTime());
                                $existingDocument->setResourceNode($resourceNode);
                                $this->applyResourceLanguageFromInput($existingDocument, $input, $em, $course);

                                $em->persist($existingDocument);
                                $em->flush();

                                return [
                                    'title' => $title,
                                    'filetype' => $fileType,
                                    'comment' => $comment,
                                ];
                            }

                            if ('rename' === $fileExistsOption) {
                                $newBytes = (int) ($uploadedFile->getSize() ?? 0);
                                $this->assertQuotaForRequest($courseHelper, $em, $parentResourceNodeId, $resourceLinkList, $newBytes, 0);

                                $newTitle = $this->generateUniqueTitle($title);
                                $resource->setResourceName($newTitle);
                                $resource->setUploadFile($uploadedFile);
                                if (!empty($resourceLinkList)) {
                                    $resource->setResourceLinkArray($resourceLinkList);
                                }
                                $em->persist($resource);
                                $em->flush();

                                return [
                                    'title' => $newTitle,
                                    'filetype' => $fileType,
                                    'comment' => $comment,
                                ];
                            }

                            if ('nothing' === $fileExistsOption) {
                                $resource->setResourceName($title);
                                $message = $translator
                                    ? $translator->trans('The operation is impossible, a file with this name already exists.')
                                    : 'The operation is impossible, a file with this name already exists.';

                                throw new BadRequestHttpException($message);
                            }

                            throw new InvalidArgumentException('Invalid fileExistsOption');
                        }

                        // No existing doc with same name -> create new
                        $newBytes = (int) ($uploadedFile->getSize() ?? 0);
                        $this->assertQuotaForRequest($courseHelper, $em, $parentResourceNodeId, $resourceLinkList, $newBytes, 0);
                        $resource->setResourceName($title);
                        $resource->setUploadFile($uploadedFile);
                        $fileParsed = true;
                    } else {
                        // No fileExistsOption specified -> still apply quota check for new creation
                        $newBytes = (int) ($uploadedFile->getSize() ?? 0);
                        $this->assertQuotaForRequest($courseHelper, $em, $parentResourceNodeId, $resourceLinkList, $newBytes, 0);

                        $resource->setResourceName($title);
                        $resource->setUploadFile($uploadedFile);
                        $fileParsed = true;
                    }
                }

                // HTML/SVG contentFile => create an UploadedFile from content.
                // An HTML editor save always sends contentFile (possibly empty);
                // treat that as a real create rather than requiring a binary upload.
                if (!$fileParsed && null !== $input->contentFile) {
                    $contentFileInfo = $this->getContentFileUploadInfo($input, (string) $title);
                    $content = $this->sanitizeContentFile((string) $content, $contentFileInfo['extension']);

                    $newBytes = (int) \strlen((string) $content);
                    $this->assertQuotaForRequest($courseHelper, $em, $parentResourceNodeId, $resourceLinkList, $newBytes, 0);

                    $uploadedFile = CreateUploadedFileHelper::fromString(
                        $contentFileInfo['fileName'],
                        $contentFileInfo['mimeType'],
                        $content
                    );
                    $resource->setUploadFile($uploadedFile);
                    $fileParsed = true;
                }

                if (!$fileParsed) {
                    throw new InvalidArgumentException('filetype was set to "file" but no upload file found');
                }

                break;

            case 'folder':
                // No quota check for folders
                break;
        }

        if (!empty($resourceLinkList)) {
            $resource->setResourceLinkArray($resourceLinkList);
        }

        $filetypeResult = $fileType;

        // Auto-detect video for better UI/filters
        if ($uploadedFile instanceof UploadedFile) {
            $mimeType = (string) $uploadedFile->getMimeType();
            if (str_starts_with($mimeType, 'video/')) {
                $filetypeResult = 'video';
                $comment = trim((string) $comment.' [video]');
            }
        }

        return [
            'title' => (string) $title,
            'filetype' => (string) $filetypeResult,
            'comment' => (string) $comment,
        ];
    }

    protected function handleCreateFileRequestUncompress(
        AbstractResource $resource,
        Request $request,
        EntityManager $em,
        KernelInterface $kernel,
        CidReqHelper $cidReqHelper,
        ?CourseRepository $courseRepository = null,
        ?CDocumentRepository $documentRepository = null,
        ?CourseHelper $courseHelper = null,
        ?array $resourceLinkListOverride = null,
        ?Course $course = null
    ): array {
        $rawParent = $request->request->get('parentResourceNodeId');
        $parentResourceNodeId = (int) ($this->normalizeNodeId($rawParent) ?? 0);

        $fileType = $request->request->get('filetype');
        $resourceLinkList = ($request->request->get('resourceLinkList') ?? []);
        if (!empty($resourceLinkList)) {
            if (\is_string($resourceLinkList)) {
                $resourceLinkList = !str_contains($resourceLinkList, '[')
                    ? json_decode('['.$resourceLinkList.']', true)
                    : json_decode($resourceLinkList, true);
            }

            if (empty($resourceLinkList) || !\is_array($resourceLinkList)) {
                $message = 'resourceLinkList is not a valid json. Use for example: [{"cid":1, "visibility":1}]';

                throw new InvalidArgumentException($message);
            }
        }

        // The controller may force the link context (cid/sid/gid) from the
        // session-resolved course, ignoring whatever the body sent.
        if (null !== $resourceLinkListOverride) {
            $resourceLinkList = $resourceLinkListOverride;
        }

        if (empty($fileType)) {
            throw new Exception('filetype needed: folder or file');
        }

        if (0 === $parentResourceNodeId) {
            throw new Exception('parentResourceNodeId int value needed');
        }

        // Before extracting: saveZipContentsAsDocuments() writes every entry under this parent,
        // so an unchecked id would seed a whole tree into a foreign course.
        $this->assertParentNodeIsInCurrentCourse($cidReqHelper, $parentResourceNodeId, $em, $course);

        if ('file' === $fileType && $request->files->count() > 0) {
            if (!$request->files->has('uploadFile')) {
                throw new BadRequestHttpException('"uploadFile" is required');
            }

            /** @var UploadedFile $uploadedFile */
            $uploadedFile = $request->files->get('uploadFile');
            $resourceTitle = (string) $uploadedFile->getClientOriginalName();
            $resource->setResourceName($resourceTitle);
            $resource->setUploadFile($uploadedFile);

            if ('zip' === strtolower((string) $uploadedFile->getClientOriginalExtension())) {
                $zipBytes = $this->getZipTotalUncompressedSize($uploadedFile);
                $this->assertQuotaForRequest($courseHelper, $em, $parentResourceNodeId, $resourceLinkList, $zipBytes, 0);
                $extractedData = $this->extractZipFile($uploadedFile, $kernel);
                $folderStructure = $extractedData['folderStructure'];
                $extractPath = $extractedData['extractPath'];

                $processedItems = [];
                $this->saveZipContentsAsDocuments(
                    $folderStructure,
                    $em,
                    $resourceLinkList,
                    $parentResourceNodeId,
                    '',
                    $extractPath,
                    $processedItems
                );
            }
        }

        $resource->setParentResourceNode($parentResourceNodeId);

        return [
            'title' => (string) $resource->getResourceName(),
            'filetype' => (string) $fileType,
            'comment' => 'Uncompressed',
        ];
    }

    /**
     * @template TResource of object
     *
     * @param ResourceRepository<TResource>                    $repo
     * @param callable(array<int, array<string, mixed>>): void $assertLinksAllowed throws when the caller may not add or change these links
     * @param (callable(): void)|null                          $assertMoveAllowed  throws when the caller may not move the resource
     */
    protected function handleUpdateRequest(
        AbstractResource $resource,
        ResourceRepository $repo,
        Request $request,
        EntityManager $em,
        callable $assertLinksAllowed,
        bool $keepParentInTree = true,
        ?callable $assertMoveAllowed = null,
        ?callable $assertContentFits = null,
    ): AbstractResource {
        $contentData = $request->getContent();
        $resourceLinkList = [];
        $parentResourceNodeId = 0;
        $title = null;
        $content = null;
        $comment = null;
        $hasComment = false;

        if (!empty($contentData)) {
            $contentData = json_decode($contentData, true);

            if (\is_array($contentData)) {
                if (isset($contentData['parentResourceNodeId'])) {
                    $parentResourceNodeId = (int) ($this->normalizeNodeId($contentData['parentResourceNodeId']) ?? 0);
                }

                $title = $contentData['title'] ?? null;
                $content = $contentData['contentFile'] ?? null;
                $resourceLinkList = $contentData['resourceLinkListFromEntity'] ?? [];

                if (\array_key_exists('comment', $contentData)) {
                    $comment = $contentData['comment'];
                    $hasComment = true;
                }
            }
        } else {
            $title = $request->request->get('title');
            $content = $request->request->get('contentFile');

            if ($request->request->has('comment')) {
                $comment = $request->request->get('comment');
                $hasComment = true;
            }

            // Keep compatibility with form requests
            if ($request->query->has('parentResourceNodeId') || $request->request->has('parentResourceNodeId')) {
                $rawParent = $request->request->get('parentResourceNodeId');
                $parentResourceNodeId = (int) ($this->normalizeNodeId($rawParent) ?? 0);
            }
        }

        // Only update the name when a title is explicitly provided.
        if (null !== $title) {
            $repo->setResourceName($resource, $title);
        }

        if ($hasComment && $resource instanceof CDocument) {
            $resource->setComment(null === $comment ? null : (string) $comment);
        }

        $resourceNode = $resource->getResourceNode();
        if (null === $resourceNode) {
            return $resource;
        }

        $hasFile = $resourceNode->hasResourceFile();

        if ($hasFile && null !== $content) {
            $content = $this->sanitizeContentFileForUpdate((string) $content, $request, $resourceNode);

            if (null !== $assertContentFits) {
                $assertContentFits($resourceNode, \strlen($content));
            }

            if ($resource instanceof CDocument && $repo instanceof CDocumentRepository) {
                $mime = $this->resolveUpdatedContentMimeType($request, $resourceNode, $content);
                $file = $resourceNode->getFirstResourceFile();
                if ('text/html' === $mime && $file instanceof ResourceFile) {
                    if ($resourceNode->hasDocumentAlternativeFormats()) {
                        throw new BadRequestHttpException('Remove the alternative formats before replacing the original file.');
                    }
                    // The PUT processor writes sanitized HTML only after link, move and validation checks.
                    $request->attributes->set('_chamilo_document_html', [$resource->getIid(), $file->getId(), $content]);
                } else {
                    $repo->updateStoredFileContent($resource, $content, $mime);
                }
            } else {
                $repo->updateResourceFileContent($resource, $content);
            }

            $resource->setResourceNode($resourceNode);
        }

        $link = null;
        if (!empty($resourceLinkList)) {
            foreach ($resourceLinkList as $key => &$linkArray) {
                $linkId = $linkArray['id'] ?? 0;
                if (!empty($linkId)) {
                    $candidate = $resourceNode->getResourceLinks()->filter(
                        static fn ($l) => $l instanceof ResourceLink && $l->getId() === $linkId
                    )->first();

                    if ($candidate instanceof ResourceLink) {
                        $visibility = (int) ($linkArray['visibility'] ?? $candidate->getVisibility());

                        // The form sends back every link it loaded, so only a real change needs to be authorized.
                        if ($visibility !== $candidate->getVisibility()) {
                            $assertLinksAllowed([$this->describeResourceLink($candidate)]);

                            $link = $candidate;
                            $link->setVisibility($visibility);

                            $em->persist($link);
                        }
                    }

                    // An id that is not one of this node's links never becomes a new link.
                    unset($resourceLinkList[$key]);
                }
            }
            unset($linkArray);

            $resourceLinkList = array_values($resourceLinkList);
            if (!empty($resourceLinkList)) {
                $assertLinksAllowed($resourceLinkList);
            }

            $resource->setResourceLinkArray($resourceLinkList);
            self::setLinks($resource, $em);
        }

        $isRecursive = !$hasFile;
        if ($isRecursive && $link instanceof ResourceLink) {
            $repo->copyVisibilityToChildren($resource->getResourceNode(), $link);
        }

        if ($parentResourceNodeId > 0) {
            if (null !== $assertMoveAllowed) {
                $assertMoveAllowed();
            }

            $parentResourceNode = $em->getRepository(ResourceNode::class)->find($parentResourceNodeId);

            if ($parentResourceNode instanceof ResourceNode) {
                if ($keepParentInTree) {
                    $this->assertParentNodeIsInSameTree($resourceNode, $parentResourceNode);
                }
                $resourceNode->setParent($parentResourceNode);
            }

            if ($resource instanceof CDocument) {
                /** @var ResourceLinkRepository $linkRepo */
                $linkRepo = $em->getRepository(ResourceLink::class);

                $course = null;
                $session = null;
                $group = null;
                $usergroup = null;
                $user = null;

                $courseId = $request->query->getInt('cid', 0);
                $sessionId = $request->query->getInt('sid', 0);
                $groupId = $request->query->getInt('gid', 0);
                $userId = $request->query->getInt('uid', 0);
                $usergroupId = $request->query->getInt('ugid', 0);

                if ($courseId > 0) {
                    $course = $em->getRepository(Course::class)->find($courseId);
                }

                if ($sessionId > 0) {
                    $session = $em->getRepository(Session::class)->find($sessionId);
                }

                if ($groupId > 0) {
                    $group = $em->getRepository(CGroup::class)->find($groupId);
                }

                if ($userId > 0) {
                    $user = $em->getRepository(User::class)->find($userId);
                }

                if ($usergroupId > 0) {
                    $usergroup = $em->getRepository(Usergroup::class)->find($usergroupId);
                }

                $parentLink = null;
                if ($parentResourceNode instanceof ResourceNode) {
                    $parentLink = $linkRepo->findParentLinkForContext(
                        $parentResourceNode,
                        $course,
                        $session,
                        $group,
                        $usergroup,
                        $user
                    );
                }

                $currentLink = $linkRepo->findLinkForResourceInContext(
                    $resource,
                    $course,
                    $session,
                    $group,
                    $usergroup,
                    $user
                );

                if (null !== $currentLink) {
                    $currentLink->setParent($parentLink);
                    $em->persist($currentLink);
                }
            }
        }

        $resourceNode->setUpdatedAt(new DateTime());

        return $resource;
    }

    private function resolveUpdatedContentMimeType(Request $request, ResourceNode $resourceNode, string $content): string
    {
        $requestedMimeType = strtolower(trim((string) $request->request->get('contentFileMimeType', '')));
        if ('' !== $requestedMimeType) {
            return $requestedMimeType;
        }

        $resourceFile = $resourceNode->getFirstResourceFile();
        $currentMimeType = $resourceFile instanceof ResourceFile
            ? strtolower(trim((string) $resourceFile->getMimeType()))
            : '';

        if ('image/svg+xml' === $currentMimeType) {
            return $currentMimeType;
        }

        if (1 === preg_match('/<(?:!doctype\s+html|html|head|body|main|section|article|div|p|h[1-6]|table|ul|ol|style)\b/i', $content)) {
            return 'text/html';
        }

        return '' !== $currentMimeType ? $currentMimeType : 'text/plain';
    }

    /**
     * @return array{extension: string, mimeType: string, fileName: string}
     */
    private function getContentFileUploadInfo(ResourceFileInput $input, string $title): array
    {
        $extension = $input->contentFileExtension;
        $mimeType = $input->contentFileMimeType;

        $allowed = [
            'html' => 'text/html',
            'htm' => 'text/html',
            'svg' => 'image/svg+xml',
        ];

        if (!isset($allowed[$extension])) {
            $extension = 'html';
        }

        if ($mimeType !== $allowed[$extension]) {
            $mimeType = $allowed[$extension];
        }

        $baseName = trim($title);
        if ('' === $baseName) {
            $baseName = 'document.'.$extension;
        }

        $baseName = preg_replace('/\.(html?|svg)$/i', '', $baseName);
        if (!\is_string($baseName) || '' === trim($baseName)) {
            $baseName = 'document';
        }

        return [
            'extension' => $extension,
            'mimeType' => $mimeType,
            'fileName' => $baseName.'.'.$extension,
        ];
    }

    private function sanitizeContentFileForUpdate(string $content, Request $request, ResourceNode $resourceNode): string
    {
        $extension = strtolower(trim((string) $request->request->get('contentFileExtension', '')));

        if ('' === $extension) {
            $firstFile = $resourceNode->getFirstResourceFile();
            if ($firstFile instanceof ResourceFile) {
                $extension = $this->guessExtensionFromResourceFile($firstFile);
            }
        }

        return $this->sanitizeContentFile($content, $extension);
    }

    private function guessExtensionFromResourceFile(ResourceFile $resourceFile): string
    {
        $mimeType = strtolower(trim((string) $resourceFile->getMimeType()));
        if ('image/svg+xml' === $mimeType) {
            return 'svg';
        }

        $fileName = strtolower(trim((string) ($resourceFile->getOriginalName() ?: $resourceFile->getTitle())));
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);

        return strtolower((string) $extension);
    }

    private function sanitizeContentFile(string $content, string $extension): string
    {
        if ('svg' !== strtolower(trim($extension))) {
            return $content;
        }

        return $this->sanitizeSvgContent($content);
    }

    private function sanitizeSvgContent(string $svg): string
    {
        $svg = trim($svg);
        if ('' === $svg) {
            throw new BadRequestHttpException('SVG content is empty.');
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument();

        try {
            $loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (!$loaded || !$document->documentElement || 'svg' !== strtolower($document->documentElement->localName)) {
            throw new BadRequestHttpException('Invalid SVG content.');
        }

        $dangerousTags = [
            'script',
            'foreignObject',
            'iframe',
            'object',
            'embed',
            'audio',
            'video',
        ];

        foreach ($dangerousTags as $tagName) {
            $nodes = [];
            foreach ($document->getElementsByTagName($tagName) as $node) {
                $nodes[] = $node;
            }

            foreach ($nodes as $node) {
                if ($node->parentNode) {
                    $node->parentNode->removeChild($node);
                }
            }
        }

        foreach ($document->getElementsByTagName('*') as $node) {
            if (!$node instanceof DOMElement || !$node->hasAttributes()) {
                continue;
            }

            $attributesToRemove = [];
            foreach ($node->attributes as $attribute) {
                $name = strtolower($attribute->name);
                $value = strtolower(trim($attribute->value));

                if (str_starts_with($name, 'on')) {
                    $attributesToRemove[] = $attribute->name;

                    continue;
                }

                if (\in_array($name, ['href', 'xlink:href', 'src'], true) && str_starts_with($value, 'javascript:')) {
                    $attributesToRemove[] = $attribute->name;
                }
            }

            foreach ($attributesToRemove as $attributeName) {
                $node->removeAttribute($attributeName);
            }
        }

        $cleanSvg = $document->saveXML($document->documentElement);
        if (!\is_string($cleanSvg) || '' === trim($cleanSvg)) {
            throw new BadRequestHttpException('Invalid SVG content.');
        }

        return $cleanSvg;
    }

    protected function applyResourceLanguageFromRequest(AbstractResource $resource, Request $request, EntityManagerInterface $em): void
    {
        if (!$this->hasResourceLanguageInRequest($request)) {
            return;
        }

        $language = $this->findResourceLanguageFromRequest($request, $em);
        $this->applyResourceLanguage($resource, $language, $em);
    }

    /**
     * The typed sibling of applyResourceLanguageFromRequest().
     *
     * A null $input->language means the caller said nothing, so the resource keeps
     * what it has. An empty one means "the course's": that course is $course when
     * an in-process caller supplied it, and otherwise the one the link list is
     * already bound to -- which is the authorized course, not a raw query
     * parameter.
     */
    protected function applyResourceLanguageFromInput(
        AbstractResource $resource,
        ResourceFileInput $input,
        EntityManagerInterface $em,
        ?Course $course = null
    ): void {
        $this->applyResourceLanguageCode(
            $resource,
            $input->language,
            $em,
            $course ?? $em->getRepository(Course::class)->find($input->courseIdFromLinks())
        );
    }

    /**
     * Same contract on a bare language code, for a caller that holds the course
     * and the code but has no ResourceFileInput to hand.
     */
    protected function applyResourceLanguageCode(
        AbstractResource $resource,
        ?string $languageCode,
        EntityManagerInterface $em,
        ?Course $course = null
    ): void {
        if (null === $languageCode) {
            return;
        }

        $this->applyResourceLanguage(
            $resource,
            $this->resolveResourceLanguage($languageCode, $em, $course),
            $em
        );
    }

    private function resolveResourceLanguage(
        string $languageCode,
        EntityManagerInterface $em,
        ?Course $course
    ): ?Language {
        $languageCode = trim($languageCode);

        if ('' === $languageCode) {
            return $this->findDefaultCourseLanguage($course, $em);
        }

        if (preg_match('#/api/languages/(\d+)#', $languageCode, $matches)) {
            $language = $em->getRepository(Language::class)->find((int) $matches[1]);

            if ($language instanceof Language) {
                return $language;
            }

            throw new BadRequestHttpException('Invalid resource language.');
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{1,8}$/', $languageCode)) {
            throw new BadRequestHttpException('Invalid resource language.');
        }

        $language = $em->getRepository(Language::class)->findOneBy([
            'isocode' => $languageCode,
            'available' => true,
        ]);

        if ($language instanceof Language) {
            return $language;
        }

        throw new BadRequestHttpException('Invalid resource language.');
    }

    private function findDefaultCourseLanguage(?Course $course, EntityManagerInterface $em): ?Language
    {
        if (!$course instanceof Course) {
            return null;
        }

        $courseLanguage = trim((string) $course->getCourseLanguage());
        if ('' === $courseLanguage) {
            return null;
        }

        $language = $em->getRepository(Language::class)->findOneBy([
            'isocode' => $courseLanguage,
            'available' => true,
        ]);

        return $language instanceof Language ? $language : null;
    }

    protected function applyResourceLanguage(AbstractResource $resource, ?Language $language, EntityManagerInterface $em): void
    {
        $resourceNode = $resource->getResourceNode();
        if (null === $resourceNode) {
            return;
        }

        $resourceNode->setLanguage($language);
        $em->persist($resourceNode);

        foreach ($resourceNode->getResourceFiles() as $resourceFile) {
            if ($resourceFile instanceof ResourceFile) {
                $resourceFile->setLanguage($language);
                $em->persist($resourceFile);
            }
        }
    }

    private function hasResourceLanguageInRequest(Request $request): bool
    {
        if ($request->request->has('language')) {
            return true;
        }

        $content = $request->getContent();
        if ('' === trim($content)) {
            return false;
        }

        $data = json_decode($content, true);

        return \is_array($data) && \array_key_exists('language', $data);
    }

    private function findResourceLanguageFromRequest(Request $request, EntityManagerInterface $em): ?Language
    {
        $rawLanguage = null;

        if ($request->request->has('language')) {
            $rawLanguage = $request->request->get('language');
        } else {
            $content = $request->getContent();
            if ('' !== trim($content)) {
                $data = json_decode($content, true);
                if (\is_array($data) && \array_key_exists('language', $data)) {
                    $rawLanguage = $data['language'];
                }
            }
        }

        $languageCode = trim((string) $rawLanguage);
        if ('' === $languageCode) {
            return $this->findDefaultCourseLanguageFromRequest($request, $em);
        }

        if (preg_match('#/api/languages/(\d+)#', $languageCode, $matches)) {
            $language = $em->getRepository(Language::class)->find((int) $matches[1]);

            if ($language instanceof Language) {
                return $language;
            }

            throw new BadRequestHttpException('Invalid resource language.');
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{1,8}$/', $languageCode)) {
            throw new BadRequestHttpException('Invalid resource language.');
        }

        $language = $em->getRepository(Language::class)->findOneBy([
            'isocode' => $languageCode,
            'available' => true,
        ]);

        if ($language instanceof Language) {
            return $language;
        }

        throw new BadRequestHttpException('Invalid resource language.');
    }

    private function findDefaultCourseLanguageFromRequest(Request $request, EntityManagerInterface $em): ?Language
    {
        $courseId = $this->resolveCourseIdFromRequest($request);
        if ($courseId <= 0) {
            return null;
        }

        return $this->findDefaultCourseLanguage(
            $em->getRepository(Course::class)->find($courseId),
            $em
        );
    }

    private function resolveCourseIdFromRequest(Request $request): int
    {
        $courseId = $request->query->getInt('cid', 0);
        if ($courseId > 0) {
            return $courseId;
        }

        $courseId = $request->request->getInt('cid', 0);
        if ($courseId > 0) {
            return $courseId;
        }

        $resourceLinkList = $this->extractResourceLinkListFromRequest($request);
        foreach ($resourceLinkList as $link) {
            if (!\is_array($link)) {
                continue;
            }

            $cid = (int) ($link['cid'] ?? 0);
            if ($cid > 0) {
                return $cid;
            }
        }

        return 0;
    }

    protected function extractResourceLinkListFromRequest(Request $request): array
    {
        $raw = $request->request->get('resourceLinkList', null);

        if (null === $raw) {
            $content = $request->getContent();
            if ('' !== trim($content)) {
                $data = json_decode($content, true);
                if (\is_array($data)) {
                    $raw = $data['resourceLinkList'] ?? [];
                }
            }
        }

        if (\is_array($raw)) {
            return $raw;
        }

        if (!\is_string($raw) || '' === trim($raw)) {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (\is_array($decoded)) {
            return $decoded;
        }

        $decoded = json_decode('['.$raw.']', true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function normalizeNodeId(mixed $value): ?int
    {
        if (\is_int($value)) {
            return $value;
        }

        if (\is_string($value)) {
            $value = trim($value);

            if ('' === $value) {
                return null;
            }

            if (ctype_digit($value)) {
                return (int) $value;
            }

            if (preg_match('#/api/resource_nodes/(\d+)#', $value, $m)) {
                return (int) $m[1];
            }
        }

        if (null === $value) {
            return null;
        }

        // Last resort: if it is numeric-like
        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    private function saveZipContentsAsDocuments(array $folderStructure, EntityManager $em, $resourceLinkList = [], $parentResourceId = null, $currentPath = '', $extractPath = '', &$processedItems = []): array
    {
        $documents = [];

        foreach ($folderStructure as $key => $item) {
            if (\is_array($item)) {
                $folderName = $key;
                $subFolderStructure = $item;

                $document = new CDocument();
                $document->setTitle($folderName);
                $document->setFiletype('folder');

                if (null !== $parentResourceId) {
                    $document->setParentResourceNode($parentResourceId);
                }

                if (!empty($resourceLinkList)) {
                    $document->setResourceLinkArray($resourceLinkList);
                }

                $em->persist($document);
                $em->flush();

                $documentId = $document->getResourceNode()->getId();
                $documents[$documentId] = [
                    'name' => $document->getTitle(),
                    'files' => [],
                ];

                $subDocuments = $this->saveZipContentsAsDocuments($subFolderStructure, $em, $resourceLinkList, $documentId, $currentPath.$folderName.'/', $extractPath, $processedItems);
                $documents[$documentId]['files'] = $subDocuments;
            } else {
                $fileName = $item;

                $document = new CDocument();
                $document->setTitle($fileName);
                $document->setFiletype('file');

                if (null !== $parentResourceId) {
                    $document->setParentResourceNode($parentResourceId);
                }

                if (!empty($resourceLinkList)) {
                    $document->setResourceLinkArray($resourceLinkList);
                }

                $filePath = $extractPath.'/'.$currentPath.$fileName;

                if (file_exists($filePath)) {
                    $mime = @mime_content_type($filePath) ?: null;

                    $uploadedFile = new UploadedFile(
                        $filePath,
                        $fileName,
                        $mime,
                        null,
                        true
                    );

                    $mimeType = $uploadedFile->getMimeType();
                    if (str_starts_with($mimeType, 'video/')) {
                        $document->setFiletype('video');
                        $document->setComment('[video]');
                    } else {
                        $document->setFiletype('file');
                    }

                    $document->setUploadFile($uploadedFile);
                    $em->persist($document);
                    $em->flush();

                    $documentId = $document->getResourceNode()->getId();
                    $documents[$documentId] = [
                        'name' => $document->getTitle(),
                        'files' => [],
                    ];
                } else {
                    error_log('File does not exist: '.$filePath);

                    continue;
                }
            }
        }

        return $documents;
    }

    private function extractZipFile(UploadedFile $file, KernelInterface $kernel): array
    {
        $zipFilePath = $file->getRealPath();
        if (!$zipFilePath) {
            throw new BadRequestHttpException('ZIP file path is invalid.');
        }

        $zip = new ZipArchive();
        if (true !== $zip->open($zipFilePath)) {
            throw new BadRequestHttpException('Could not open ZIP file.');
        }

        $cacheDirectory = $kernel->getCacheDir();
        $extractPath = $cacheDirectory.'/'.uniqid('extracted_', true);

        if (!@mkdir($extractPath, 0770, true) && !is_dir($extractPath)) {
            $zip->close();

            throw new BadRequestHttpException('Could not create ZIP extraction directory.');
        }

        $policy = $this->getUploadFilenamePolicy();

        $extractedPaths = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ('' === $name) {
                continue;
            }

            if ($this->shouldSkipZipEntry($name)) {
                continue;
            }

            $stat = $zip->statIndex($i);
            if (\is_array($stat) && $this->isZipSymlink($stat)) {
                // Skip symlinks to avoid writing outside extraction dir indirectly.
                continue;
            }

            $isDir = str_ends_with($name, '/');

            $safeRelative = $this->sanitizeZipRelativePath($name, $policy, $isDir);
            if (null === $safeRelative) {
                // Skip unsafe/blocked entries without failing the whole import.
                continue;
            }

            $targetPath = $extractPath.'/'.$safeRelative;

            if ($isDir) {
                if (!@mkdir($targetPath, 0770, true) && !is_dir($targetPath)) {
                    continue;
                }
                $extractedPaths[] = $targetPath;

                continue;
            }

            $targetDir = \dirname($targetPath);
            if (!@mkdir($targetDir, 0770, true) && !is_dir($targetDir)) {
                continue;
            }

            if (!$this->writeZipEntryToPath($zip, $name, $targetPath)) {
                continue;
            }

            $extractedPaths[] = $targetPath;
        }

        $zip->close();

        try {
            $guard = Container::$container->get(AntivirusGuard::class);
            if ($guard->isEnabled()) {
                foreach ($extractedPaths as $extractedPath) {
                    if (is_file($extractedPath)) {
                        $guard->assertPath($extractedPath, basename($extractedPath), 'document-zip');
                    }
                }
            }
        } catch (Throwable $exception) {
            (new Filesystem())->remove($extractPath);

            throw $exception;
        }

        $folderStructure = $this->buildFolderStructure($extractedPaths, $extractPath);

        return [
            'folderStructure' => $folderStructure,
            'extractPath' => $extractPath,
        ];
    }

    private function buildFolderStructure(array $paths, string $extractPath): array
    {
        $folderStructure = [];

        foreach ($paths as $path) {
            $relativePath = str_replace($extractPath.'/', '', $path);
            $parts = explode('/', $relativePath);

            $currentLevel = &$folderStructure;

            foreach ($parts as $part) {
                if (!isset($currentLevel[$part])) {
                    $currentLevel[$part] = [];
                }

                $currentLevel = &$currentLevel[$part];
            }
        }

        return $this->formatFolderStructure($folderStructure);
    }

    private function formatFolderStructure(array $folderStructure): array
    {
        $result = [];

        foreach ($folderStructure as $folder => $contents) {
            $formattedContents = $this->formatFolderStructure($contents);

            if (!empty($formattedContents)) {
                $result[$folder] = $formattedContents;
            } elseif (!empty($folder)) {
                $result[] = $folder;
            }
        }

        return $result;
    }

    /**
     * Generates a unique filename by appending a random suffix.
     */
    private function generateUniqueTitle(string $title): string
    {
        $info = pathinfo($title);
        $filename = $info['filename'];
        $extension = isset($info['extension']) ? '.'.$info['extension'] : '';

        return $filename.'_'.uniqid().$extension;
    }

    private function getZipTotalUncompressedSize(UploadedFile $zipFile): int
    {
        $path = $zipFile->getRealPath();
        if (!$path) {
            return 0;
        }

        $zip = new ZipArchive();
        if (true !== $zip->open($path)) {
            return 0;
        }

        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!\is_array($stat)) {
                continue;
            }

            $name = (string) ($stat['name'] ?? '');
            // Skip directories
            if ('' !== $name && str_ends_with($name, '/')) {
                continue;
            }

            $size = (int) ($stat['size'] ?? 0);
            if ($size > 0) {
                $total += $size;
            }
        }

        $zip->close();

        return $total;
    }

    private function assertQuotaForRequest(
        ?CourseHelper $courseHelper,
        EntityManagerInterface $em,
        int $parentResourceNodeId,
        array $resourceLinkList,
        int $bytesToAdd,
        int $bytesToSubtract = 0
    ): void {
        if (!$courseHelper instanceof CourseHelper) {
            return;
        }

        if ($bytesToAdd <= 0) {
            return;
        }

        $deltaBytes = $bytesToAdd - max(0, $bytesToSubtract);
        if ($deltaBytes <= 0) {
            return;
        }

        $courses = $this->resolveCoursesForQuotaCheck($em, $parentResourceNodeId, $resourceLinkList);
        if (empty($courses)) {
            return;
        }

        foreach ($courses as $course) {
            try {
                $courseHelper->assertCanStoreDocumentBytes($course, $deltaBytes);
            } catch (Throwable $e) {
                throw new BadRequestHttpException(\sprintf('Not enough space in course #%d.', (int) $course->getId()));
            }
        }
    }

    private function resolveCoursesForQuotaCheck(
        EntityManagerInterface $em,
        int $parentResourceNodeId,
        array $resourceLinkList
    ): array {
        $courses = [];
        $courseRepo = $em->getRepository(Course::class);

        foreach ($resourceLinkList as $link) {
            $cid = (int) ($link['cid'] ?? 0);
            if ($cid > 0) {
                $course = $courseRepo->find($cid);
                if ($course instanceof Course) {
                    $courses[(int) $course->getId()] = $course;
                }
            }
        }

        if (empty($courses) && $parentResourceNodeId > 0) {
            $parentNode = $em->getRepository(ResourceNode::class)->find($parentResourceNodeId);
            if ($parentNode instanceof ResourceNode) {
                foreach ($parentNode->getResourceLinks() as $rl) {
                    if ($rl instanceof ResourceLink && null !== $rl->getCourse()) {
                        $course = $rl->getCourse();
                        $courses[(int) $course->getId()] = $course;
                    }
                }
            }
        }

        return array_values($courses);
    }

    private function getUploadFilenamePolicy(): ?UploadFilenamePolicy
    {
        try {
            $svc = Container::$container->get(UploadFilenamePolicy::class);

            return $svc instanceof UploadFilenamePolicy ? $svc : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function shouldSkipZipEntry(string $name): bool
    {
        $base = basename(str_replace('\\', '/', $name));

        if ('' === $base) {
            return false;
        }

        $skip = [
            '__MACOSX',
            '.DS_Store',
            'Thumbs.db',
            '.Thumbs.db',
        ];

        return \in_array($base, $skip, true);
    }

    private function isZipSymlink(array $stat): bool
    {
        // external_attributes contains unix permissions in upper 16 bits for many zips
        $attrs = (int) ($stat['external_attributes'] ?? 0);
        $mode = ($attrs >> 16) & 0xFFFF;

        // 0xA000 is symlink in unix mode bits
        return 0xA000 === ($mode & 0xF000);
    }

    private function sanitizeZipRelativePath(string $zipName, ?UploadFilenamePolicy $policy, bool $isDir): ?string
    {
        $name = str_replace('\\', '/', $zipName);
        $name = ltrim($name, '/');

        // Block null bytes and Windows drive paths
        if (str_contains($name, "\0") || preg_match('/^[a-zA-Z]:\//', $name)) {
            return null;
        }

        // Block path traversal
        if (preg_match('#(^|/)\.\.(/|$)#', $name)) {
            return null;
        }

        $parts = array_values(array_filter(explode('/', $name), static fn ($p) => '' !== $p && '.' !== $p));
        if (empty($parts)) {
            return null;
        }

        $sanitizedParts = [];

        foreach ($parts as $idx => $part) {
            if ('..' === $part || '.' === trim($part) || '..' === trim($part)) {
                return null;
            }

            $isLast = ($idx === \count($parts) - 1);
            $part = $this->sanitizeZipSegment($part);
            if ('..' === $part || '.' === $part) {
                return null;
            }
            $part = $this->disableDangerousZipName($part);

            // Apply extension allow/deny only to files (last segment when not dir)
            if ($isLast && !$isDir && $policy instanceof UploadFilenamePolicy) {
                $decision = $policy->filter($part);

                if (!($decision['allowed'] ?? false)) {
                    return null; // skip file
                }

                $part = (string) ($decision['filename'] ?? $part);
            }

            $sanitizedParts[] = $part;
        }

        $safe = implode('/', $sanitizedParts);

        // Avoid empty results or post-sanitization traversal segments
        if ('' === $safe || preg_match('#(^|/)\.\.(/|$)#', $safe)) {
            return null;
        }

        return $safe;
    }

    private function sanitizeZipSegment(string $segment): string
    {
        $segment = trim($segment);
        $segment = preg_replace('/[\x00-\x1F\x7F]/u', '', $segment) ?? $segment;
        $segment = str_replace(['\\', '/', "\0"], '-', $segment);

        if ('' === $segment) {
            return 'item';
        }

        return $segment;
    }

    private function disableDangerousZipName(string $name): string
    {
        $name = (string) preg_replace('/\.(phar.?|php.?|phtml.?)(\.){0,1}.*$/i', '.phps', $name);

        return str_ireplace('.htaccess', 'htaccess.txt', $name);
    }

    private function writeZipEntryToPath(ZipArchive $zip, string $zipName, string $targetPath): bool
    {
        $stream = $zip->getStream($zipName);
        if (false === $stream) {
            return false;
        }

        $out = @fopen($targetPath, 'wb');
        if (false === $out) {
            @fclose($stream);

            return false;
        }

        stream_copy_to_stream($stream, $out);

        @fclose($out);
        @fclose($stream);

        return is_file($targetPath);
    }

    /**
     * Describes an existing link with the keys of a link sent in a request body, so the same
     * checks decide whether the caller may change it.
     *
     * @return array<string, int|null>
     */
    private function describeResourceLink(ResourceLink $link): array
    {
        return [
            'cid' => $link->getCourse()?->getId(),
            'sid' => $link->getSession()?->getId(),
            'gid' => $link->getGroup()?->getIid(),
            'uid' => $link->getUser()?->getId(),
            'ugid' => $link->getUserGroup()?->getId(),
        ];
    }
}
