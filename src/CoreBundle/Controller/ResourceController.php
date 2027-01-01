<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseToolAccessTracker;
use Chamilo\CoreBundle\Helpers\DownloadFilenameHelper;
use Chamilo\CoreBundle\Helpers\ResourceFileHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ResourceFileRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Repository\ResourceWithLinkInterface;
use Chamilo\CoreBundle\Repository\TrackEDownloadsRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceFileVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Security\ResourceAccessResolver;
use Chamilo\CoreBundle\Service\Html\TranslateHtmlLanguageService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\Tool\ToolChain;
use Chamilo\CoreBundle\Traits\ControllerTrait;
use Chamilo\CoreBundle\Traits\CourseControllerTrait;
use Chamilo\CoreBundle\Traits\GradebookControllerTrait;
use Chamilo\CoreBundle\Traits\ResourceControllerTrait;
use Chamilo\CourseBundle\Controller\CourseControllerInterface;
use Chamilo\CourseBundle\Entity\CTool;
use Chamilo\CourseBundle\Repository\CLinkRepository;
use Chamilo\CourseBundle\Repository\CToolRepository;
use Chamilo\LtiBundle\Entity\ExternalTool;
use Closure;
use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\EntityManagerInterface;
use enshrined\svgSanitize\Sanitizer as SvgSanitizer;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;
use ZipStream\Option\Archive;
use ZipStream\ZipStream;

use const DATE_ATOM;
use const ENT_HTML5;
use const ENT_QUOTES;
use const JSON_HEX_AMP;
use const JSON_HEX_APOS;
use const JSON_HEX_QUOT;
use const JSON_HEX_TAG;
use const PATHINFO_EXTENSION;
use const PHP_EOL;
use const PHP_QUERY_RFC3986;
use const PHP_URL_QUERY;

/**
 * @author Julio Montoya <gugli100@gmail.com>.
 */
#[Route('/r')]
class ResourceController extends AbstractResourceController implements CourseControllerInterface
{
    use ControllerTrait;
    use CourseControllerTrait;
    use GradebookControllerTrait;
    use ResourceControllerTrait;

    /**
     * How long the browser keeps a viewed image without asking again. Short, because a file can be
     * replaced in place (variants, alternative formats): after it, the browser revalidates with the
     * ETag and gets a 304 as long as the file did not change.
     */
    private const int IMAGE_BROWSER_CACHE_SECONDS = 300;

    /**
     * Markup that no course editor wrote runs no script, no form and no plugin. It keeps the origin of the
     * platform so that the browser sends the session cookie with its images and style sheets: a bare
     * "sandbox" gives it an opaque origin, and its pictures in the course were refused (401).
     */
    private const string UNTRUSTED_MARKUP_CSP = 'sandbox allow-same-origin';

    public function __construct(
        private readonly UserHelper $userHelper,
        private readonly ResourceNodeRepository $resourceNodeRepository,
        private readonly ResourceFileRepository $resourceFileRepository,
        private readonly CourseToolAccessTracker $courseToolAccessTracker,
        private readonly TranslateHtmlLanguageService $translateHtmlLanguageService,
        private readonly ResourceAccessResolver $resourceAccessResolver,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    #[Route(path: '/{tool}/{type}/{id}/disk_space', methods: ['GET', 'POST'], name: 'chamilo_core_resource_disk_space')]
    public function diskSpace(Request $request): Response
    {
        $nodeId = $request->attributes->get('id');
        $repository = $this->getRepositoryFromRequest($request);

        /** @var ResourceNode $resourceNode */
        $resourceNode = $repository->getResourceNodeRepository()->find($nodeId);

        $this->denyAccessUnlessGranted(
            ResourceNodeVoter::VIEW,
            $resourceNode,
            $this->trans('Unauthorised access to resource')
        );

        $course = $this->getCourse();
        $totalSize = 0;
        if (null !== $course) {
            $totalSize = $course->getDiskQuota();
        }

        $size = $repository->getResourceNodeRepository()->getSize(
            $resourceNode,
            $repository->getResourceType(),
            $course
        );

        $labels[] = $course->getTitle();
        $data[] = $size;
        $sessions = $course->getSessions();

        foreach ($sessions as $sessionRelCourse) {
            $session = $sessionRelCourse->getSession();

            $labels[] = $course->getTitle().' - '.$session->getTitle();
            $size = $repository->getResourceNodeRepository()->getSize(
                $resourceNode,
                $repository->getResourceType(),
                $course,
                $session
            );
            $data[] = $size;
        }

        /*$groups = $course->getGroups();
        foreach ($groups as $group) {
            $labels[] = $course->getTitle().' - '.$group->getTitle();
            $size = $repository->getResourceNodeRepository()->getSize(
                $resourceNode,
                $repository->getResourceType(),
                $course,
                null,
                $group
            );
            $data[] = $size;
        }*/

        $used = array_sum($data);
        $labels[] = $this->trans('Free space on disk');
        $data[] = $totalSize - $used;

        return $this->render(
            '@ChamiloCore/Resource/disk_space.html.twig',
            [
                'resourceNode' => $resourceNode,
                'labels' => $labels,
                'data' => $data,
            ]
        );
    }

    /**
     * View file of a resource node.
     */
    #[Route('/{tool}/{type}/{id}/view', name: 'chamilo_core_resource_view', methods: ['GET'])]
    public function view(
        Request $request,
        TrackEDownloadsRepository $trackEDownloadsRepository,
        ResourceFileHelper $resourceFileHelper,
    ): Response {
        $id = $request->attributes->get('id');
        $resourceFileId = $request->query->get('resourceFileId');
        $filter = (string) $request->query->get('filter');
        $resourceNode = $this->getResourceNodeRepository()->findOneBy(['uuid' => $id]);

        if (null === $resourceNode) {
            throw new FileNotFoundException($this->trans('Resource not found'));
        }

        $this->denyAccessUnlessGranted(
            ResourceNodeVoter::VIEW,
            $resourceNode,
            $this->trans('Unauthorised access to resource')
        );

        $resourceFile = null;
        if ($request->query->has('documentFormatId')) {
            $resourceFile = $this->resourceFileRepository->find($request->query->getInt('documentFormatId'));
            if (!$resourceFile instanceof ResourceFile || !$resourceFileHelper->isDocumentFormatAvailable($resourceNode, $resourceFile)) {
                throw new NotFoundHttpException('Alternative format not available.');
            }
        } elseif ($resourceFileId) {
            $resourceFile = $this->resourceFileRepository->find($resourceFileId);

            // The selected file must belong to the resource node in the path; otherwise the
            // resourceFileId parameter is an IDOR oracle for arbitrary resource files.
            if ($resourceFile instanceof ResourceFile
                && $resourceFile->getResourceNode()?->getId() !== $resourceNode->getId()
            ) {
                throw new FileNotFoundException($this->trans('Resource file not found for the given resource node'));
            }
        }

        if ($resourceFile instanceof ResourceFile && $resourceFile->isDocumentAlternativeFormat()
            && !$resourceFileHelper->isDocumentFormatAvailable($resourceNode, $resourceFile)
        ) {
            throw new NotFoundHttpException('Alternative format not available.');
        }

        $resourceFile ??= $resourceFileHelper->resolveResourceFileByAccessUrl($resourceNode);

        if (!$resourceFile) {
            throw new FileNotFoundException($this->trans('Resource file not found for the given resource node'));
        }

        // An image the browser already has is answered here, after the access check and before the
        // tracking and the processing, which an unchanged file does not need.
        $isImage = $this->isImageForBrowserCache($resourceFile);
        if ($isImage) {
            // Nothing writes the session while an image is served, and a page shows several images at
            // once (the custom icons of the course tools, the pictures of a document): holding the
            // session lock made the browser wait for each of them in turn. The session stays readable.
            if (\function_exists('session_write_close')) {
                session_write_close();
            }

            $notModified = new Response();
            $this->applyImageBrowserCache($request, $resourceFile, $notModified);
            if ($notModified->isNotModified($request)) {
                return $notModified;
            }
        }

        $user = $this->userHelper->getCurrent();
        $firstResourceLink = $resourceNode->getResourceLinks()->first();
        if ($firstResourceLink && $user) {
            $url = $resourceFile->getOriginalName();
            $trackEDownloadsRepository->saveDownload($user, $firstResourceLink, $url);
        }

        $this->courseToolAccessTracker->trackFromResourceRequest($request);

        $cid = (int) $request->query->get('cid');
        $sid = (int) $request->query->get('sid');
        // The certificate tags are only replaced in an HTML file. Computing them reads the gradebook, the
        // user's extra fields and the course teachers, so it is left to processFile(), which only calls it
        // for such a file: an image (a custom tool icon, a picture in a document) does not pay for it.
        $allUserInfo = null;
        if ($cid && $user) {
            $allUserInfo = fn (): array => $this->getAllInfoToCertificate(
                $user->getId(),
                $cid,
                $sid,
                false
            );
        }

        $response = $this->processFile($request, $resourceNode, $resourceFile, 'show', $filter, $allUserInfo);
        if ($isImage && $response instanceof Response && $response->isSuccessful()) {
            $this->applyImageBrowserCache($request, $resourceFile, $response);
        }

        return $response;
    }

    /**
     * Redirect resource to link.
     *
     * @return RedirectResponse|void
     */
    #[Route('/{tool}/{type}/{id}/link', name: 'chamilo_core_resource_link', methods: ['GET'])]
    #[IsGranted(ResourceNodeVoter::VIEW, subject: 'resourceNode', message: 'Unauthorised access to resource')]
    public function link(
        Request $request,
        #[MapEntity(id: 'id')]
        ResourceNode $resourceNode,
        RouterInterface $router,
        CLinkRepository $cLinkRepository,
        EntityManagerInterface $entityManager
    ): RedirectResponse {
        $tool = (string) $request->attributes->get('tool');
        $type = (string) $request->attributes->get('type');

        $this->courseToolAccessTracker->trackFromResourceRequest($request);

        if ('course_tool' === $tool && 'links' === $type) {
            $cLink = $cLinkRepository->findOneBy(['resourceNode' => $resourceNode]);

            if ($cLink) {
                return $this->redirect($cLink->getUrl());
            }

            throw new FileNotFoundException('CLink not found for the given resource node');
        }

        if ('external_tools' === $type) {
            /** @var ExternalTool|null $externalTool */
            $externalTool = $entityManager
                ->getRepository(ExternalTool::class)
                ->findOneBy(['resourceNode' => $resourceNode])
            ;

            if ($externalTool) {
                $query = array_filter(
                    array_merge(
                        ['id' => $externalTool->getId()],
                        $this->getCourseUrlQueryToArray()
                    ),
                    static fn ($value): bool => null !== $value && '' !== $value
                );

                $url = $this->accessUrlHelper->getRequestBaseUrl().'plugin/ImsLti/start.php?'.http_build_query($query);

                return $this->redirect($url);
            }

            $this->abort('No redirect');
        }

        $repo = $this->getRepositoryFromRequest($request);

        if ($repo instanceof ResourceWithLinkInterface) {
            $resource = $repo->getResourceFromResourceNode($resourceNode->getId());
            $url = $repo->getLink($resource, $router, $this->getCourseUrlQueryToArray());

            return $this->redirect($url);
        }

        $this->abort('No redirect');
    }

    /**
     * Download file of a resource node.
     */
    #[Route('/{tool}/{type}/{id}/download', name: 'chamilo_core_resource_download', methods: ['GET'])]
    public function download(
        Request $request,
        TrackEDownloadsRepository $trackEDownloadsRepository,
        ResourceFileHelper $resourceFileHelper,
        ResourceNodeRepository $resourceNodeRepository,
    ): Response {
        $id = $request->attributes->get('id');
        $resourceNode = $this->getResourceNodeRepository()->findOneBy(['uuid' => $id]);

        if (null === $resourceNode) {
            throw new FileNotFoundException($this->trans('Resource not found'));
        }

        $repo = $this->getRepositoryFromRequest($request);

        $this->denyAccessUnlessGranted(
            ResourceNodeVoter::VIEW,
            $resourceNode,
            $this->trans('Unauthorised access to resource')
        );

        $this->courseToolAccessTracker->trackFromResourceRequest($request);

        $resourceFile = $resourceFileHelper->resolveResourceFileByAccessUrl($resourceNode);
        if ($request->query->has('documentFormatId')) {
            $format = $this->resourceFileRepository->find($request->query->getInt('documentFormatId'));
            if (!$format instanceof ResourceFile || !$resourceFileHelper->isDocumentFormatAvailable($resourceNode, $format)) {
                throw new NotFoundHttpException('Alternative format not available.');
            }
            $resourceFile = $format;
        }

        // If resource node has a file just download it. Don't download the children.
        if ($resourceFile) {
            $user = $this->userHelper->getCurrent();
            $firstResourceLink = $resourceNode->getResourceLinks()->first();

            if ($firstResourceLink && $user) {
                $url = $resourceFile->getOriginalName();
                $trackEDownloadsRepository->saveDownload($user, $firstResourceLink, $url);
            }

            // Redirect to download single file.
            return $this->processFile($request, $resourceNode, $resourceFile, 'download', '', null);
        }

        // Keep the folder's real name; makeDisposition() refuses / and \ in it.
        $zipTitle = trim(str_replace(['/', '\\'], '-', $resourceNode->getTitle()));
        $zipName = ('' !== trim($zipTitle, ' .-') ? $zipTitle : $resourceNode->getSlug()).'.zip';
        $resourceNodeRepo = $repo->getResourceNodeRepository();
        $type = $repo->getResourceType();

        $criteria = Criteria::create()
            ->where(Criteria::expr()->neq('resourceFiles', null)) // must have a file
            ->andWhere(Criteria::expr()->eq('resourceType', $type)) // only download same type
        ;

        $qb = $resourceNodeRepo->getChildrenQueryBuilder($resourceNode);
        $qbAlias = $qb->getRootAliases()[0];

        $qb
            ->leftJoin(\sprintf('%s.resourceFiles', $qbAlias), 'resourceFiles') // must have a file
            ->addCriteria($criteria)
        ;

        /** @var ResourceNode[] $children */
        $children = $qb->getQuery()->getResult();

        // Access to the requested folder does not extend to its descendants: each file is checked on its own,
        // and so is every folder between them, as hiding a folder leaves the visibility of its files unchanged.
        $files = [];
        $viewableFolders = [$resourceNode->getId() => true];
        foreach ($children as $node) {
            if (!$this->canViewFoldersAbove($node, $viewableFolders)) {
                continue;
            }

            $resourceFile = $resourceFileHelper->resolveResourceFileByAccessUrl($node);

            if ($resourceFile && $this->isGranted(ResourceFileVoter::DOWNLOAD, $resourceFile)) {
                $files[] = [$node, $resourceFile];
            }
        }

        if ([] === $files) {
            throw $this->createNotFoundException($this->trans('No files'));
        }

        $response = new StreamedResponse(
            function () use ($zipName, $files, $resourceNodeRepository): void {
                // Define suitable options for ZipStream Archive.
                $options = new Archive();
                $options->setContentType('application/octet-stream');
                // initialise zipstream with output zip filename and options.
                $zip = new ZipStream($zipName, $options);

                foreach ($files as [$node, $resourceFile]) {
                    $stream = $resourceNodeRepository->getResourceNodeFileSeekableStream($node, $resourceFile);
                    $zip->addFileFromStream($resourceFile->getOriginalName(), $stream);
                }
                $zip->finish();
            }
        );

        $disposition = $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            DownloadFilenameHelper::primaryFilename($zipName, 'download.zip'),
            DownloadFilenameHelper::asciiFallback($zipName, 'download.zip')
        );
        $response->headers->set('Content-Disposition', $disposition);
        $response->headers->set('Content-Type', 'application/octet-stream');

        return $response;
    }

    #[Route('/{tool}/{type}/{id}/change_visibility', name: 'chamilo_core_resource_change_visibility', methods: ['POST'])]
    public function changeVisibility(
        Request $request,
        CToolRepository $toolRepository,
        ToolChain $toolChain,
        SettingsManager $settingsManager,
        EntityManagerInterface $entityManager,
        SerializerInterface $serializer,
        Security $security,
    ): Response {
        /** @var User $user */
        $user = $security->getUser();
        $isAdmin = $user->isSuperAdmin() || $user->isAdmin();
        $isCourseTeacher = $user->hasRole('ROLE_CURRENT_COURSE_TEACHER')
            || $user->hasRole('ROLE_CURRENT_COURSE_SESSION_TEACHER');

        if (!$isCourseTeacher && !$isAdmin) {
            throw new AccessDeniedHttpException();
        }

        $course = $this->getCourse();
        if (null === $course) {
            throw new NotFoundHttpException($this->trans('Course not found'));
        }

        $session = $this->getSession();
        $id = $request->attributes->getInt('id');
        $resourceNode = $this->getResourceNodeRepository()->find($id);

        if (null === $resourceNode) {
            throw new NotFoundHttpException($this->trans('Resource not found'));
        }

        $courseTool = $toolRepository->findOneBy([
            'resourceNode' => $resourceNode,
            'course' => $course,
        ]);

        if (!$courseTool instanceof CTool) {
            throw new AccessDeniedHttpException($this->trans('Unauthorised access to resource'));
        }

        if ($this->isUserToolVisibilityLocked($course, $courseTool, $toolChain, $settingsManager)) {
            throw new AccessDeniedHttpException($this->trans('This tool visibility cannot be changed'));
        }

        $link = $this->findCourseToolResourceLink($resourceNode, $course, $session);

        if (null === $link) {
            $link = (new ResourceLink())
                ->setResourceNode($resourceNode)
                ->setSession($session)
                ->setCourse($course)
                ->setVisibility(ResourceLink::VISIBILITY_DRAFT)
            ;
            $entityManager->persist($link);
        } elseif (ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility()) {
            $link->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        } else {
            $link->setVisibility(ResourceLink::VISIBILITY_PUBLISHED);
        }

        $entityManager->flush();

        $json = $serializer->serialize(
            $link,
            'json',
            [
                'groups' => ['ctool:read'],
            ]
        );

        return JsonResponse::fromJsonString($json);
    }

    #[Route(
        '/{tool}/{type}/change_visibility/{visibility}',
        name: 'chamilo_core_resource_change_visibility_all',
        methods: ['POST']
    )]
    public function changeVisibilityAll(
        Request $request,
        CToolRepository $toolRepository,
        ToolChain $toolChain,
        SettingsManager $settingsManager,
        EntityManagerInterface $entityManager,
        Security $security
    ): Response {
        /** @var User $user */
        $user = $security->getUser();
        $isAdmin = $user->isSuperAdmin() || $user->isAdmin();
        $isCourseTeacher = $user->hasRole('ROLE_CURRENT_COURSE_TEACHER')
            || $user->hasRole('ROLE_CURRENT_COURSE_SESSION_TEACHER');

        if (!$isCourseTeacher && !$isAdmin) {
            throw new AccessDeniedHttpException();
        }

        $visibility = (string) $request->attributes->get('visibility');
        if (!\in_array($visibility, ['show', 'hide'], true)) {
            throw new BadRequestHttpException($this->trans('Invalid visibility'));
        }

        $course = $this->getCourse();
        if (null === $course) {
            throw new NotFoundHttpException($this->trans('Course not found'));
        }

        $session = $this->getSession();

        /** @var CTool[] $courseTools */
        $courseTools = $toolRepository->getResourcesByCourse($course, $session)
            ->addSelect('tool')
            ->innerJoin('resource.tool', 'tool')
            ->getQuery()
            ->getResult()
        ;

        $canonicalRows = [];
        foreach ($courseTools as $courseTool) {
            $storedName = strtolower(trim($courseTool->getTool()->getTitle()));
            $canonicalName = strtolower($toolChain->normalizeCourseToolName($storedName));

            if ($storedName === $canonicalName) {
                $canonicalRows[$canonicalName] = true;
            }
        }

        $skipTools = ['course_tool'];
        $processedTools = [];

        foreach ($courseTools as $courseTool) {
            $storedName = strtolower(trim($courseTool->getTool()->getTitle()));
            $canonicalName = strtolower($toolChain->normalizeCourseToolName($storedName));

            if ($storedName !== $canonicalName && isset($canonicalRows[$canonicalName])) {
                continue;
            }

            if (isset($processedTools[$canonicalName])) {
                continue;
            }

            if (\in_array($canonicalName, $skipTools, true)) {
                continue;
            }

            $toolModel = $toolChain->getCourseToolFromName($storedName);
            if (!\in_array($toolModel->getCategory(), ['authoring', 'interaction'], true)) {
                continue;
            }

            if ($this->isUserToolVisibilityLocked($course, $courseTool, $toolChain, $settingsManager)) {
                $processedTools[$canonicalName] = true;

                continue;
            }

            $resourceNode = $courseTool->getResourceNode();
            if (null === $resourceNode) {
                continue;
            }

            $link = $this->findCourseToolResourceLink($resourceNode, $course, $session);

            if (null === $link) {
                $link = (new ResourceLink())
                    ->setResourceNode($resourceNode)
                    ->setSession($session)
                    ->setCourse($course)
                    ->setVisibility(ResourceLink::VISIBILITY_DRAFT)
                ;
                $entityManager->persist($link);
            }

            $link->setVisibility(
                'show' === $visibility
                    ? ResourceLink::VISIBILITY_PUBLISHED
                    : ResourceLink::VISIBILITY_DRAFT
            );
            $processedTools[$canonicalName] = true;
        }

        $entityManager->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function findCourseToolResourceLink(
        ResourceNode $resourceNode,
        Course $course,
        ?Session $session
    ): ?ResourceLink {
        $courseId = $course->getId();
        $sessionId = $session?->getId();

        foreach ($resourceNode->getResourceLinks() as $resourceLink) {
            if ($resourceLink->getCourse()?->getId() !== $courseId) {
                continue;
            }

            if ($resourceLink->getSession()?->getId() !== $sessionId) {
                continue;
            }

            if (
                null !== $resourceLink->getGroup()
                || null !== $resourceLink->getUserGroup()
                || null !== $resourceLink->getUser()
            ) {
                continue;
            }

            return $resourceLink;
        }

        return null;
    }

    private function isUserToolVisibilityLocked(
        Course $course,
        CTool $courseTool,
        ToolChain $toolChain,
        SettingsManager $settingsManager
    ): bool {
        $courseToolName = strtolower(
            $toolChain->normalizeCourseToolName($courseTool->getTool()->getTitle())
        );

        if ('member' !== $courseToolName || !$course->isPublic()) {
            return false;
        }

        return $this->isSettingEnabled(
            $settingsManager->getSetting('privacy.disable_change_user_visibility_for_public_courses')
        );
    }

    private function isSettingEnabled(mixed $value): bool
    {
        return true === $value
            || 1 === $value
            || '1' === $value
            || 'true' === strtolower(trim((string) $value));
    }

    #[Route('/resource_files/{resourceNodeId}/variants', name: 'chamilo_core_resource_files_variants', methods: ['GET'])]
    #[IsGranted(ResourceNodeVoter::VIEW, subject: 'resourceNode', message: 'Unauthorised access to resource')]
    public function getVariants(
        #[MapEntity(id: 'resourceNodeId')]
        ResourceNode $resourceNode,
        EntityManagerInterface $em
    ): JsonResponse {
        $variants = $em->getRepository(ResourceFile::class)->createQueryBuilder('rf')
            ->join('rf.resourceNode', 'rn')
            ->leftJoin('rn.creator', 'creator')
            ->where('rf.resourceNode = :resourceNodeId')
            ->andWhere('rf.accessUrl IS NOT NULL')
            ->setParameter('resourceNodeId', (int) $resourceNode->getId())
            ->getQuery()
            ->getResult()
        ;

        $data = [];

        /** @var ResourceFile $variant */
        foreach ($variants as $variant) {
            $data[] = [
                'id' => $variant->getId(),
                'title' => $variant->getOriginalName(),
                'mimeType' => $variant->getMimeType(),
                'size' => $variant->getSize(),
                'updatedAt' => $variant->getUpdatedAt()->format(DATE_ATOM),
                'url' => $variant->getAccessUrl() ? $variant->getAccessUrl()->getUrl() : null,
                'path' => $this->resourceNodeRepository->getResourceFileUrl($variant->getResourceNode(), [], null, $variant),
                'creator' => $variant->getResourceNode()->getCreator() ? $variant->getResourceNode()->getCreator()->getFullName() : 'Unknown',
            ];
        }

        return $this->json($data);
    }

    #[Route('/resource_files/{id}/delete_variant', methods: ['DELETE'], name: 'chamilo_core_resource_files_delete_variant')]
    public function deleteVariant(int $id, EntityManagerInterface $em): JsonResponse
    {
        $variant = $em->getRepository(ResourceFile::class)->find($id);
        if (!$variant) {
            return $this->json(['error' => 'Variant not found'], Response::HTTP_NOT_FOUND);
        }

        $resourceNode = $variant->getResourceNode();
        if (null === $resourceNode) {
            throw new NotFoundHttpException();
        }

        // Require edit permission on the owning resource node (admins pass via ROLE_ADMIN).
        $this->denyAccessUnlessGranted(
            ResourceNodeVoter::EDIT,
            $resourceNode,
            $this->trans('Unauthorised access to resource')
        );

        // Only genuine access-URL variants may be removed here, never a primary resource file.
        if (null === $variant->getAccessUrl()) {
            throw new NotFoundHttpException();
        }

        $em->remove($variant);
        $em->flush();

        return $this->json(['success' => true]);
    }

    /**
     * Whether the user may view every folder between a downloaded folder and one of its descendants.
     *
     * @param array<int, bool> $viewableFolders verdicts already known, seeded with the downloaded folder
     */
    private function canViewFoldersAbove(ResourceNode $node, array &$viewableFolders): bool
    {
        $unchecked = [];
        $parent = $node->getParent();
        while (null !== $parent && !isset($viewableFolders[$parent->getId()])) {
            $unchecked[] = $parent;
            $parent = $parent->getParent();
        }

        $allowed = null !== $parent && $viewableFolders[$parent->getId()];
        foreach (array_reverse($unchecked) as $folder) {
            $allowed = $allowed && $this->isGranted(ResourceNodeVoter::VIEW, $folder);
            $viewableFolders[$folder->getId()] = $allowed;
        }

        return $allowed;
    }

    private function processFile(Request $request, ResourceNode $resourceNode, ResourceFile $resourceFile, string $mode = 'show', string $filter = '', ?Closure $allUserInfo = null): mixed
    {
        $this->denyAccessUnlessGranted(
            ResourceNodeVoter::VIEW,
            $resourceNode,
            $this->trans('Unauthorised view access to resource')
        );

        $fileName = $resourceFile->getOriginalName();
        $fileSize = $resourceFile->getSize();
        $mimeType = $resourceFile->getMimeType() ?: '';
        [$start, $end, $length, $isPartialContent] = $this->resolveFileRange($request, $fileSize);
        $resourceNodeRepo = $this->getResourceNodeRepository();

        $primaryFileName = DownloadFilenameHelper::primaryFilename($fileName);
        $fallbackFileName = DownloadFilenameHelper::asciiFallback($fileName);

        // MIME normalization for HTML
        $looksLikeHtmlByExt = (bool) preg_match('/\.x?html?$/i', (string) $fileName);
        if ('' === $mimeType || false === stripos($mimeType, 'html')) {
            if ($looksLikeHtmlByExt) {
                $mimeType = 'text/html; charset=UTF-8';
            }
        }

        // Restored legacy/MBZ resources can carry a generic text/plain or octet-stream
        // MIME even when the original filename clearly identifies an image. Normalize only
        // image extensions here so /view can use the image pipeline without changing stored data.
        $mimeType = $this->normalizeImageMimeType($mimeType, (string) $fileName);

        // Defense-in-depth: social post and blog attachments must never render HTML inline (XSS mitigation).
        // This covers files uploaded before the MIME-type allowlist was introduced.
        // Keyed on the node's own resource type, not the `{type}` URL segment: the segment is
        // chosen by the client, so requesting the same node UUID through a different route must
        // not drop the protection.
        $isSocialAttachment = \in_array(
            $resourceNode->getResourceType()?->getTitle(),
            ['social_post_attachments', 'blog'],
            true
        );

        // The files a user attaches to an exercise answer are opened by the teachers who grade it.
        // The node type is checked, not the type in the URL, because the node is found by its UUID only.
        $isAttemptFile = 'attempt_file' === $resourceNode->getResourceType()?->getTitle();
        $isMessageAttachment = 'message_attachments' === $resourceNode->getResourceType()?->getTitle()
            || 'message_attachments' === (string) $request->attributes->get('type');

        // Same for the files learners submit to an assignment, attach to its comments, or that a
        // teacher attaches to its correction, and for teacher feedback files on an exercise attempt.
        $isAssignmentFile = \in_array(
            $resourceNode->getResourceType()?->getTitle(),
            ['assignments', 'assignments_comments', 'assignments_corrections', 'attempt_feedback'],
            true
        );

        // Same for files exchanged through the Dropbox tool: any course member can upload one,
        // keyed on the node type, not the `{type}` URL segment, so requesting it through a
        // different route cannot drop the protection.
        $isDropboxFile = 'dropbox' === $resourceNode->getResourceType()?->getTitle();

        // Every other user-uploaded attachment type that is never meant to be viewed as a page
        // in its own right: forum posts, support tickets, portfolio entries and their comments,
        // calendar events and course announcements all accept an attachment from any course
        // member (or, for tickets, any platform user).
        $isOtherUserUploadAttachment = \in_array(
            $resourceNode->getResourceType()?->getTitle(),
            [
                'forum_attachments',
                'ticket_message_attachments',
                'portfolio_items',
                'portfolio_comments',
                'event_attachments',
                'announcements_attachments',
            ],
            true
        );

        // Such files are always delivered as a neutral download, so the browser can never
        // execute them in the Chamilo origin, whatever the requested mode is.
        // XML counts too (an XHTML document runs script), except SVG, which is sanitized below.
        $isPersonalFile = $resourceNodeRepo->isPersonalFileNode($resourceNode);

        $forceSocialHtmlDownload = ($isSocialAttachment || $isAttemptFile || $isMessageAttachment || $isAssignmentFile || $isDropboxFile || $isOtherUserUploadAttachment || $isPersonalFile)
            && (str_contains($mimeType, 'html')
                || (str_contains($mimeType, 'xml') && !str_contains($mimeType, 'svg')));
        if ($forceSocialHtmlDownload) {
            $mimeType = 'application/octet-stream';
        }

        // SVG: sanitize before serving in any mode (view or download).
        // Glide is raster-only and cannot process SVG; sanitization strips embedded scripts regardless of how the file was stored.
        if ('image/svg+xml' === $mimeType) {
            $raw = $resourceNodeRepo->getResourceNodeFileContent($resourceNode, $resourceFile);
            $content = (new SvgSanitizer())->sanitize((string) $raw);

            if (false === $content || '' === $content) {
                throw new BadRequestHttpException('Invalid SVG file');
            }

            $response = new Response($content);
            $dispositionMode = 'download' === $mode
                ? ResponseHeaderBag::DISPOSITION_ATTACHMENT
                : ResponseHeaderBag::DISPOSITION_INLINE;
            $disposition = $response->headers->makeDisposition($dispositionMode, $primaryFileName, $fallbackFileName);
            $response->headers->set('Content-Disposition', $disposition);
            $response->headers->set('Content-Type', 'image/svg+xml');
            $response->headers->set('X-Content-Type-Options', 'nosniff');

            return $response;
        }

        switch ($mode) {
            case 'download':
                $forceDownload = true;

                break;

            case 'show':
            default:
                $forceDownload = $forceSocialHtmlDownload;

                // If it's an image then send it to Glide.
                if (str_contains($mimeType, 'image')
                    && !$this->isUnmodifiedGif($request, $resourceFile, $mimeType, $filter)
                ) {
                    $glide = $this->getGlide();
                    $server = $glide->getServer();
                    $params = $request->query->all();

                    // The filter overwrites the params from GET.
                    if (!empty($filter)) {
                        $params = $glide->getFilters()[$filter] ?? [];
                    }

                    // The image was cropped manually by the user, so we force to render this version,
                    // no matter other crop parameters.
                    $crop = $resourceFile->getCrop();
                    if (!empty($crop)) {
                        $params['crop'] = $crop;
                    }

                    $filePath = $resourceNodeRepo->getFilename($resourceFile);

                    $response = $server->getImageResponse($filePath, $params);

                    $disposition = $response->headers->makeDisposition(
                        ResponseHeaderBag::DISPOSITION_INLINE,
                        $primaryFileName,
                        $fallbackFileName
                    );
                    $response->headers->set('Content-Disposition', $disposition);

                    return $response;
                }

                // Modify the HTML content before displaying it.
                if (str_contains($mimeType, 'html') && !$isSocialAttachment) {
                    $content = $resourceNodeRepo->getResourceNodeFileContent($resourceNode, $resourceFile);

                    if (null !== $allUserInfo) {
                        [$tagsToReplace, $replacementValues] = $allUserInfo();
                        $content = str_replace($tagsToReplace, $replacementValues, $content);
                    }

                    $content = $this->injectGlossaryJs($request, $content, $resourceNode);
                    $content = $this->appendLearningPathContextToEmbeddedDocumentUrls($content, $request);
                    $content = $this->injectMathJaxRenderer($content);
                    if ('document' === $request->attributes->get('tool')) {
                        $content = $this->injectImageMapRenderer($content);
                    }

                    $response = new Response();
                    $disposition = $response->headers->makeDisposition(
                        ResponseHeaderBag::DISPOSITION_INLINE,
                        $primaryFileName,
                        $fallbackFileName
                    );
                    $response->headers->set('Content-Disposition', $disposition);
                    $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
                    if (!$this->isTrustedMarkup($resourceNode)) {
                        $response->headers->set('Content-Security-Policy', self::UNTRUSTED_MARKUP_CSP);
                    }

                    // Translate HTML: show only spans matching the viewer's language, falling
                    // back to the course language, then the platform default language, then
                    // whichever language is present, so the document is never rendered blank.
                    if ('true' === $this->getSettingsManager()->getSetting('editor.translate_html')) {
                        $locale = $this->resolveTranslateHtmlLocale($content);

                        if (null !== $locale) {
                            $localeJson = json_encode(
                                $locale,
                                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
                            );

                            $js = <<<HTML
                    <script>
                    (function () {
                        var userLocale = {$localeJson};

                        function normalizeLocale(locale) {
                            return String(locale || "").replace("-", "_");
                        }

                        function buildLocaleCandidates(locale) {
                            var normalizedLocale = normalizeLocale(locale);
                            var isoCode = normalizedLocale.split("_")[0];
                            var candidates = [];

                            function addCandidate(value) {
                                if (value && candidates.indexOf(value) === -1) {
                                    candidates.push(value);
                                }
                            }

                            addCandidate(isoCode);
                            addCandidate(normalizedLocale);
                            addCandidate(normalizedLocale.replace("_", "-"));

                            return candidates;
                        }

                        function findByLang(selector, candidates) {
                            for (var i = 0; i < candidates.length; i++) {
                                var matches = document.querySelectorAll(
                                    selector.replace("{lang}", candidates[i])
                                );

                                if (matches.length > 0) {
                                    return matches;
                                }
                            }

                            return [];
                        }

                        function hideMatches(matches) {
                            for (var i = 0; i < matches.length; i++) {
                                matches[i].style.display = "none";
                            }
                        }

                        function showMatches(matches) {
                            for (var i = 0; i < matches.length; i++) {
                                matches[i].classList.remove("hidden");
                                matches[i].style.display = "";
                            }
                        }

                        function applyTranslateHtml() {
                            var localeCandidates = buildLocaleCandidates(userLocale);
                            var translateElements = document.querySelectorAll(".mce-translatehtml");

                            if (translateElements.length > 0) {
                                hideMatches(translateElements);
                                showMatches(
                                    findByLang('[lang="{lang}"].mce-translatehtml', localeCandidates)
                                );
                            }

                            var legacyElements = document.querySelectorAll(
                                'span[lang]:not(.mce-translatehtml)'
                            );

                            if (legacyElements.length > 0) {
                                hideMatches(legacyElements);
                                showMatches(
                                    findByLang(
                                        'span[lang="{lang}"]:not(.mce-translatehtml)',
                                        localeCandidates
                                    )
                                );
                            }
                        }

                        if (document.readyState === "loading") {
                            document.addEventListener("DOMContentLoaded", applyTranslateHtml);
                        } else {
                            applyTranslateHtml();
                        }
                    })();
                    </script>
                    HTML;

                            if (false !== stripos($content, '</head>')) {
                                $content = str_ireplace('</head>', $js.'</head>', $content);
                            } elseif (false !== stripos($content, '</body>')) {
                                $content = str_ireplace('</body>', $js.'</body>', $content);
                            } else {
                                $content .= $js;
                            }
                        }
                    }
                    $response->setContent($content);

                    return $response;
                }

                break;
        }

        $response = new StreamedResponse(
            function () use ($resourceNodeRepo, $resourceFile, $start, $length): void {
                $stream = $resourceNodeRepo->getResourceNodeFileStream(
                    $resourceFile->getResourceNode(),
                    $resourceFile
                );

                $this->echoBuffer($stream, $start, $length);
            }
        );

        $disposition = $response->headers->makeDisposition(
            $forceDownload ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $primaryFileName,
            $fallbackFileName
        );

        $response->headers->set('Content-Disposition', $disposition);
        $response->headers->set('Content-Type', $mimeType ?: 'application/octet-stream');

        if ($forceSocialHtmlDownload) {
            $response->headers->set('X-Content-Type-Options', 'nosniff');
        }

        if ((str_contains($mimeType, 'html') || str_contains($mimeType, 'xml')) && !$this->isTrustedMarkup($resourceNode)) {
            $response->headers->set('Content-Security-Policy', self::UNTRUSTED_MARKUP_CSP);
        }

        $response->headers->set('Content-Length', (string) $length);
        $response->headers->set('Accept-Ranges', 'bytes');

        if ($isPartialContent) {
            $response->headers->set('Content-Range', "bytes $start-$end/$fileSize");
            $response->setStatusCode(Response::HTTP_PARTIAL_CONTENT);
        } else {
            $response->setStatusCode(Response::HTTP_OK);
        }

        return $response;
    }

    /**
     * Markup may run scripts in the platform origin only when its author may edit the course it
     * belongs to; anything else is shown in a sandbox. The members of a group can rewrite the files
     * of their group, so the author of those says nothing about their content.
     */
    private function isTrustedMarkup(ResourceNode $resourceNode): bool
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
            if (null !== $link->getGroup()) {
                return false;
            }
        }

        if (!$resourceNode->hasCreator()) {
            return false;
        }

        $creator = $resourceNode->getCreator();

        return $creator->isAdmin()
            || $creator->isSuperAdmin()
            || $this->resourceAccessResolver->teachesResourceCourse($resourceNode, $creator);
    }

    /**
     * Resolve one HTTP byte range for streamed resources.
     *
     * Malformed, unsupported multi-range, or out-of-bounds requests are intentionally ignored
     * and fall back to the complete representation. This keeps the endpoint compatible with
     * clients that retry media requests while still returning a correct 206 response for valid
     * single ranges such as "bytes=0-", "bytes=1000-" and suffix ranges.
     *
     * @return array{0: int, 1: int, 2: int, 3: bool}
     */
    private function resolveFileRange(Request $request, int $fileSize): array
    {
        if ($fileSize <= 0) {
            return [0, 0, 0, false];
        }

        $fullRange = [0, $fileSize - 1, $fileSize, false];
        $rangeHeader = trim((string) $request->headers->get('Range', ''));

        if ('' === $rangeHeader
            || 1 !== preg_match('/^bytes=(\d*)-(\d*)$/', $rangeHeader, $matches)
        ) {
            return $fullRange;
        }

        $startValue = $matches[1];
        $endValue = $matches[2];

        if ('' === $startValue && '' === $endValue) {
            return $fullRange;
        }

        if ('' === $startValue) {
            $suffixLength = (int) $endValue;
            if ($suffixLength <= 0) {
                return $fullRange;
            }

            $length = min($suffixLength, $fileSize);
            $start = $fileSize - $length;

            return [$start, $fileSize - 1, $length, true];
        }

        $start = (int) $startValue;
        if ($start >= $fileSize) {
            return $fullRange;
        }

        $end = '' === $endValue
            ? $fileSize - 1
            : min((int) $endValue, $fileSize - 1);

        if ($end < $start) {
            return $fullRange;
        }

        return [$start, $end, $end - $start + 1, true];
    }

    private function isImageForBrowserCache(ResourceFile $resourceFile): bool
    {
        $mimeType = $this->normalizeImageMimeType(
            (string) $resourceFile->getMimeType(),
            (string) $resourceFile->getOriginalName()
        );

        return str_starts_with(strtolower($mimeType), 'image/');
    }

    /**
     * Lets the browser of this user, and no shared cache, keep a viewed image for a short time, then
     * revalidate it. The ETag covers the stored file and every query parameter, since Glide renders
     * a different image for other sizes or filters.
     */
    private function applyImageBrowserCache(Request $request, ResourceFile $resourceFile, Response $response): void
    {
        $updatedAt = $resourceFile->getUpdatedAt();

        $response->setPrivate();
        $response->setMaxAge(self::IMAGE_BROWSER_CACHE_SECONDS);
        $response->headers->addCacheControlDirective('must-revalidate');
        $response->setExpires(null);
        $response->setEtag(hash('sha256', implode('|', [
            (string) $resourceFile->getId(),
            $updatedAt?->format('U') ?? '',
            (string) $resourceFile->getSize(),
            (string) $resourceFile->getCrop(),
            (string) $request->getQueryString(),
        ])));
        $response->setLastModified($updatedAt);
        // Otherwise the session listener replaces these headers with "private, max-age=0".
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
    }

    /**
     * Whether a GIF is requested as it is, without any Glide parameter, filter or manual crop.
     *
     * Glide encodes the image again even when there is nothing to change, and GD builds a new GIF
     * palette with slightly different colors. The stored file is streamed instead.
     */
    private function isUnmodifiedGif(Request $request, ResourceFile $resourceFile, string $mimeType, string $filter): bool
    {
        return 'image/gif' === $mimeType
            && '' === $filter
            && empty($resourceFile->getCrop())
            && [] === $this->getGlide()->getServer()->getAllParams($request->query->all());
    }

    /**
     * Recover a usable image MIME from the original filename when persisted metadata is generic.
     *
     * This is intentionally restricted to image/* candidates. It fixes restored images that were
     * persisted as text/plain/application/octet-stream without changing how arbitrary files render.
     */
    private function normalizeImageMimeType(string $mimeType, string $fileName): string
    {
        $baseMimeType = strtolower(trim((string) strtok($mimeType, ';')));
        if (!\in_array($baseMimeType, ['', 'text/plain', 'application/octet-stream'], true)) {
            return $mimeType;
        }

        $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
        if ('' === $extension) {
            return $mimeType;
        }

        foreach (MimeTypes::getDefault()->getMimeTypes($extension) as $candidate) {
            if (str_starts_with($candidate, 'image/')) {
                return $candidate;
            }
        }

        return $mimeType;
    }

    /**
     * Loads the MathJax renderer for HTML documents containing a stored formula.
     *
     * /r/document/files/{uuid}/view serves the document's stored HTML directly as a Response —
     * it never renders head.html.twig, so the <script> that loads the renderer there (which is
     * what turns a saved <span class="math-latex" data-latex="..."> back into a rendered
     * formula) is never present on this route. Inject it here instead, the same way
     * injectGlossaryJs() and the translate_html block above inject their own <script> tags.
     * Skipped when MathJax is off platform-wide, and when the document has no formula, so
     * plain documents pay nothing extra.
     */
    private function injectMathJaxRenderer(string $content): string
    {
        if ('true' !== $this->getSettingsManager()->getSetting('editor.enabled_mathjax')) {
            return $content;
        }

        if (false === stripos($content, 'class="math-latex"')) {
            return $content;
        }

        $script = $this->renderView('@ChamiloCore/MathJax/mathjax_render.html.twig');

        if (false !== stripos($content, '</head>')) {
            return str_ireplace('</head>', $script.'</head>', $content);
        }

        if (false !== stripos($content, '</body>')) {
            return str_ireplace('</body>', $script.'</body>', $content);
        }

        return $content.$script;
    }

    /**
     * Resize image maps in the displayed document, including LP document frames.
     * Authoring can be disabled without disabling previously saved content.
     */
    private function injectImageMapRenderer(string $content): string
    {
        if (false === stripos($content, 'usemap') || false === stripos($content, '<map')) {
            return $content;
        }

        $script = $this->renderView('@ChamiloCore/Editor/image_map_render.html.twig');

        if (false !== stripos($content, '</body>')) {
            return str_ireplace('</body>', $script.'</body>', $content);
        }

        return $content.$script;
    }

    /**
     * Propagate LP context to embedded document-file URLs while rendering an LP HTML document.
     *
     * The LP runtime already opens the main document with cid/lp_id/item_id query parameters.
     * Embedded images use their own /r/document/files/{uuid}/view requests, so they do not inherit
     * that query string. Hidden documents used only inside a learning path therefore fail the
     * ResourceNodeVoter check for real students. Rewriting only the response HTML keeps the stored
     * document untouched while giving embedded resources the same verified course/LP context.
     */
    private function appendLearningPathContextToEmbeddedDocumentUrls(string $html, Request $request): string
    {
        if ('' === $html) {
            return $html;
        }

        $lpId = $request->query->getInt('lp_id');
        $lpItemId = $request->query->getInt('lp_item_id');
        if ($lpItemId <= 0) {
            $lpItemId = $request->query->getInt('item_id');
        }
        $origin = strtolower(trim((string) $request->query->get('origin', '')));

        if ($lpId <= 0 && $lpItemId <= 0 && 'learnpath' !== $origin) {
            return $html;
        }

        $context = ['origin' => 'learnpath'];
        foreach (['cid', 'sid', 'gid'] as $key) {
            $value = $request->query->getInt($key);
            if ($value > 0) {
                $context[$key] = $value;
            }
        }
        if ($lpId > 0) {
            $context['lp_id'] = $lpId;
        }
        if ($lpItemId > 0) {
            $context['lp_item_id'] = $lpItemId;
        }

        $pattern = '#(?P<prefix>(?:src|href)\s*=\s*["\\\'])(?P<url>(?:(?:https?:)?//[^"\\\']+)?/r/document/files/[0-9a-fA-F-]{36}/view(?:\?[^"\\\']*)?)(?P<suffix>["\\\'])#i';

        return preg_replace_callback(
            $pattern,
            static function (array $matches) use ($context): string {
                $url = html_entity_decode((string) ($matches['url'] ?? ''), ENT_QUOTES | ENT_HTML5);
                if ('' === $url) {
                    return $matches[0];
                }

                $fragment = '';
                $fragmentPos = strpos($url, '#');
                if (false !== $fragmentPos) {
                    $fragment = substr($url, $fragmentPos);
                    $url = substr($url, 0, $fragmentPos);
                }

                $query = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
                $existing = [];
                if ('' !== $query) {
                    parse_str($query, $existing);
                }

                $missing = array_diff_key($context, $existing);
                if ([] === $missing) {
                    return $matches[0];
                }

                $separator = str_contains($url, '?') ? '&' : '?';
                $url .= $separator.http_build_query($missing, '', '&', PHP_QUERY_RFC3986).$fragment;

                return (string) ($matches['prefix'] ?? '')
                    .htmlspecialchars($url, ENT_QUOTES | ENT_HTML5)
                    .(string) ($matches['suffix'] ?? '');
            },
            $html
        ) ?? $html;
    }

    /**
     * Resolves which language translate_html should show for this document:
     * the viewer's own locale, else the course language, else the platform
     * default language, else whichever language is actually present in the
     * document — so the caller can always inject a locale that matches at
     * least one block, and the document is never rendered blank.
     */
    private function resolveTranslateHtmlLocale(string $content): ?string
    {
        $presentLanguages = $this->translateHtmlLanguageService->inspect($content)['presentLanguages'];

        if ([] === $presentLanguages) {
            return null;
        }

        $user = $this->userHelper->getCurrent();
        $course = $this->getCourse();

        $candidates = [
            $user?->getLocale(),
            $course?->getCourseLanguage(),
            (string) $this->getSettingsManager()->getSetting('language.platform_language'),
        ];

        foreach ($candidates as $candidate) {
            if (null !== $candidate && '' !== $candidate
                && $this->translateHtmlLanguageService->containsMatchingLanguage($presentLanguages, $candidate)
            ) {
                return $candidate;
            }
        }

        return $presentLanguages[0];
    }

    private function injectGlossaryJs(
        Request $request,
        string $content,
        ?ResourceNode $resourceNode = null
    ): string {
        // First normalize broken HTML coming from templates/editors
        $content = $this->normalizeGeneratedHtml($content);

        $tool = (string) $request->attributes->get('tool');
        if ('document' !== $tool) {
            return $content;
        }

        // Global kill switch (applies to all tools/contexts)
        $settingsManager = $this->getSettingsManager();
        $modeRaw = (string) $settingsManager->getSetting('glossary.show_glossary_in_extra_tools', true);
        $mode = strtolower(trim($modeRaw));

        if (\in_array($mode, ['', 'none', 'false', '0'], true)) {
            return $content;
        }

        // Detect when this document is being displayed from a Learning Path context
        $origin = strtolower(trim((string) $request->query->get('origin', '')));
        $isLpContext =
            $request->query->has('lp_id')
            || $request->query->has('learnpath_id')
            || $request->query->has('learnpath_item_id')
            || ('learnpath' === $origin);

        if ($isLpContext) {
            if (!\in_array($mode, [
                'true', 'lp', 'exercise_and_lp', 'document_and_lp', 'document_and_exercise_and_lp',
            ], true)) {
                return $content;
            }
        } elseif (!\in_array($mode, [
            'document', 'document_and_exercise', 'document_and_lp', 'document_and_exercise_and_lp',
        ], true)) {
            return $content;
        }

        $course = $this->getCourse();
        $session = $this->getSession();

        // Glossary entries belong to the course, not to the document's folder.
        $resourceNodeParentId = $course?->getResourceNode()?->getId()
            ?? $resourceNode?->getParent()?->getId();

        $jsConfig = $this->renderView(
            '@ChamiloCore/Glossary/glossary_auto.html.twig',
            [
                'course' => $course,
                'session' => $session,
                'resourceNodeParentId' => $resourceNodeParentId,
            ]
        );

        if (false !== stripos($content, '</body>')) {
            return str_ireplace('</body>', $jsConfig.'</body>', $content);
        }

        return $content.$jsConfig;
    }

    /**
     * Normalize generated HTML documents coming from templates/editors.
     *
     * This method tries to fix the pattern:
     * <head>...</head><!DOCTYPE html><html>...<head>...</head><body>...</body></html>
     *
     * It will:
     * - Extract the first <head>...</head> block (if it appears before <!DOCTYPE).
     * - Keep the proper <!DOCTYPE html><html>... document.
     * - Inject the inner content of the first head into the main <head> of the document.
     */
    private function normalizeGeneratedHtml(string $content): string
    {
        $upper = strtoupper($content);

        $firstHeadStart = stripos($upper, '<HEAD');
        $firstHeadEnd = stripos($upper, '</HEAD>');
        $doctypePos = stripos($upper, '<!DOCTYPE');
        $htmlPos = stripos($upper, '<HTML');

        // If we do not have the pattern <head>...</head> before <!DOCTYPE html>, do nothing.
        if (false === $firstHeadStart || false === $firstHeadEnd || false === $doctypePos) {
            return $content;
        }

        if (!($firstHeadStart <= $firstHeadEnd && $firstHeadEnd < $doctypePos)) {
            // The first <head> is not clearly before the <!DOCTYPE>, keep content as-is.
            return $content;
        }

        // Extract the first <head>...</head> block (including tags).
        $headBlockLength = $firstHeadEnd + \strlen('</head>') - $firstHeadStart;
        $headBlock = substr($content, $firstHeadStart, $headBlockLength);

        // Remove that first <head> block from the beginning part.
        // Everything from <!DOCTYPE ...> will be treated as the "real" document.
        $baseDoc = substr($content, $doctypePos);

        // Extract only the inner content of the first head (we do not want nested <head> tags).
        $innerHead = preg_replace('~^.*?<head[^>]*>|</head>.*$~is', '', $headBlock);
        if (null === $innerHead) {
            // preg_replace error or something weird, bail out and keep original content.
            return $content;
        }
        $innerHead = trim($innerHead);

        // If there is nothing interesting inside the first head, just return the base document.
        if ('' === $innerHead) {
            return $baseDoc;
        }

        // Now inject innerHead into the main <head> of the base document.
        $upperBase = strtoupper($baseDoc);
        $secondHeadStart = stripos($upperBase, '<HEAD');
        if (false === $secondHeadStart) {
            // No <head> in the base document, return base doc unchanged.
            return $baseDoc;
        }

        $secondHeadTagEnd = strpos($baseDoc, '>', $secondHeadStart);
        if (false === $secondHeadTagEnd) {
            // Malformed head tag, do not touch.
            return $baseDoc;
        }

        $insertionPos = $secondHeadTagEnd + 1;

        return substr($baseDoc, 0, $insertionPos)
            .PHP_EOL.$innerHead.PHP_EOL
            .substr($baseDoc, $insertionPos);
    }
}
