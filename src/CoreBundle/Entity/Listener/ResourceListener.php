<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity\Listener;

use Chamilo\CoreBundle\Controller\Api\BaseResourceFileAction;
use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\EntityAccessUrlInterface;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceFormat;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceToRootInterface;
use Chamilo\CoreBundle\Entity\ResourceType;
use Chamilo\CoreBundle\Entity\ResourceWithAccessUrlInterface;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\ResourceHelper;
use Chamilo\CoreBundle\Tool\ToolChain;
use Chamilo\CoreBundle\Traits\AccessUrlListenerTrait;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLpItem;
use Cocur\Slugify\SlugifyInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\Persistence\ObjectManager;
use Exception;
use InvalidArgumentException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

use const JSON_THROW_ON_ERROR;
use const PATHINFO_EXTENSION;

class ResourceListener
{
    use AccessUrlListenerTrait;

    public function __construct(
        protected SlugifyInterface $slugify,
        protected ToolChain $toolChain,
        protected RequestStack $request,
        protected Security $security,
        protected ResourceHelper $trackEDefaultHelper
    ) {}

    /**
     * Only in creation.
     *
     * @throws Exception
     */
    public function prePersist(AbstractResource $resource, PrePersistEventArgs $eventArgs): void
    {
        $em = $eventArgs->getObjectManager();
        $request = $this->request;

        /**
         * Current authenticated user (may be null in CLI/migrations).
         * Always initialize to avoid "Undefined variable" warnings.
         *
         * @var User|null $currentUser
         */
        $currentUser = $this->security->getUser();
        if (!$currentUser instanceof User) {
            $currentUser = null;
        }

        // 1. Set AccessUrl.
        if ($resource instanceof ResourceWithAccessUrlInterface) {
            // Checking if this resource is connected with a AccessUrl.
            if (0 === $resource->getUrls()->count()) {
                // The AccessUrl was not added using $resource->addAccessUrl(),
                // Try getting the URL from the session bag if possible.
                $accessUrl = $this->getAccessUrl($em, $request);
                if (null === $accessUrl) {
                    throw new Exception('This resource needs an AccessUrl use $resource->addAccessUrl();');
                }
                $resource->addAccessUrl($accessUrl);
            }
        }

        // This will attach the resource to the main resource node root (For example a Course).
        if ($resource instanceof ResourceToRootInterface) {
            $accessUrl = $this->getAccessUrl($em, $request);
            $resource->setParent($accessUrl);
        }

        // 2. Set creator.
        // Priority order:
        //   1) Resource node creator (if explicitly provided)
        //   2) Resource creator (set via $resource->setCreator())
        //   3) Current authenticated user (Security token)
        // Then normalize to a managed reference to avoid duplicate INSERT on user.username.
        $creator = $resource->getResourceNodeCreator();
        if (!$creator instanceof User) {
            $creator = null;
        }

        if (null === $creator) {
            $explicitCreator = $resource->getCreator();
            if ($explicitCreator instanceof User) {
                $creator = $explicitCreator;
            }
        }

        if (null === $creator && $currentUser instanceof User) {
            $creator = $currentUser;
        }

        if (!$creator instanceof User) {
            throw new UserNotFoundException('User creator not found, use $resource->setCreator();');
        }

        // Ensure creator is managed by this EntityManager.
        if (!$em->contains($creator)) {
            $creatorId = $creator->getId();
            if (null === $creatorId) {
                throw new UserNotFoundException('Invalid creator user entity (missing ID).');
            }

            $creator = $em->getReference(User::class, (int) $creatorId);
        }

        // Ensure the resource itself has creator set (not only the ResourceNode).
        if (null === $resource->getCreator()) {
            $resource->setCreator($creator);
        }

        // 3. Set ResourceType.
        // @todo use static table instead of Doctrine
        $resourceTypeRepo = $em->getRepository(ResourceType::class);
        $entityClass = $eventArgs->getObject()::class;

        $name = $this->toolChain->getResourceTypeNameByEntity($entityClass);
        if (empty($name)) {
            return;
        }

        $resourceType = $resourceTypeRepo->findOneBy([
            'title' => $name,
        ]);

        if (null === $resourceType) {
            throw new InvalidArgumentException(\sprintf('ResourceType: "%s" not found for entity "%s"', $name, $entityClass));
        }

        // 4. Set ResourceNode parent.
        // Add resource directly to the resource node root (Example: a Course resource).
        $parentNode = null;
        if ($resource instanceof ResourceWithAccessUrlInterface) {
            $parentUrl = null;
            if ($resource->getUrls()->count() > 0) {
                $urlRelResource = $resource->getUrls()->first();
                if (!$urlRelResource instanceof EntityAccessUrlInterface) {
                    $msg = '$resource->getUrls() must return a Collection that implements EntityAccessUrlInterface';

                    throw new InvalidArgumentException($msg);
                }
                if (!$urlRelResource->getUrl()->hasResourceNode()) {
                    $msg = 'An item from the Collection $resource->getUrls() must implement EntityAccessUrlInterface.';

                    throw new InvalidArgumentException($msg);
                }
                $parentUrl = $urlRelResource->getUrl()->getResourceNode();
            }

            if (null === $parentUrl) {
                throw new InvalidArgumentException('The resource needs an AccessUrl: use $resource->addAccessUrl()');
            }
            $parentNode = $parentUrl;
        }

        // Reads the parentResourceNodeId parameter set in BaseResourceFileAction.php
        if ($resource->hasParentResourceNode()) {
            $nodeRepo = $em->getRepository(ResourceNode::class);
            $parent = $nodeRepo->find($resource->getParentResourceNode());
            if (null !== $parent) {
                $this->assertParentNodeBelongsToRequestCourse($resource, $parent);
                $parentNode = $parent;
            }
        }

        if (null === $parentNode) {
            // Try getting the parent node from the resource.
            if (null !== $resource->getParent()) {
                $parentNode = $resource->getParent()->getResourceNode();
            }
        }

        // Last chance check parentResourceNodeId from request.
        if (null !== $request && null === $parentNode) {
            $currentRequest = $request->getCurrentRequest();
            if (null !== $currentRequest) {
                $bodyParentResourceNodeId = $currentRequest->request->get('parentResourceNodeId');
                $resourceNodeIdFromRequest = $currentRequest->query->get(
                    'parentResourceNodeId',
                    null !== $bodyParentResourceNodeId ? (string) $bodyParentResourceNodeId : null
                );
                if (empty($resourceNodeIdFromRequest)) {
                    $contentData = $request->getCurrentRequest()->getContent();
                    $contentData = json_decode($contentData, true, 512, JSON_THROW_ON_ERROR);
                    $resourceNodeIdFromRequest = $contentData['parentResourceNodeId'] ?? '';
                }

                if (!empty($resourceNodeIdFromRequest)) {
                    $nodeRepo = $em->getRepository(ResourceNode::class);
                    $parent = $nodeRepo->find($resourceNodeIdFromRequest);
                    if (null !== $parent) {
                        $this->assertParentNodeBelongsToRequestCourse($resource, $parent);
                        $parentNode = $parent;
                    }
                }
            }
        }

        if (null === $parentNode && !$resource instanceof AccessUrl) {
            $msg = \sprintf('Resource %s needs a parent', $resource->getResourceName());

            throw new InvalidArgumentException($msg);
        }

        if ($resource instanceof PersonalFile) {
            // In CLI/migrations there is no authenticated user, so fallback to the parent node creator.
            if (null === $currentUser) {
                $currentUser = $parentNode?->getCreator();
            }

            if (!$currentUser instanceof User) {
                throw new UserNotFoundException('PersonalFile validation requires a user context (creator or parent node creator).');
            }

            // Ensure the user is managed by this EntityManager so lazy associations resolve.
            if (!$em->contains($currentUser)) {
                $managedUser = $em->find(User::class, $currentUser->getId());
                if ($managedUser instanceof User) {
                    $currentUser = $managedUser;
                }
            }

            $currentUserNode = $currentUser->getResourceNode();

            $valid = $parentNode->getCreator()->getUsername() === $currentUser->getUsername()
                || (null !== $currentUserNode && $parentNode->getId() === $currentUserNode->getId());

            // Walk up the parent tree to check if the target belongs to the user's personal space.
            if (!$valid && null !== $currentUserNode) {
                $node = $parentNode->getParent();
                while (null !== $node) {
                    if ($node->getId() === $currentUserNode->getId()
                        || $node->getCreator()->getUsername() === $currentUser->getUsername()
                    ) {
                        $valid = true;

                        break;
                    }
                    $node = $node->getParent();
                }
            }

            if (!$valid) {
                $msg = \sprintf('User %s cannot add a file to another user', $currentUser->getUsername());

                throw new InvalidArgumentException($msg);
            }
        }

        // 4. Create ResourceNode for the Resource
        $resourceNode = (new ResourceNode())
            ->setCreator($creator)
            ->setResourceType($resourceType)
            ->setParent($parentNode)
        ;

        $txtTypes = [
            'events',
            'event_attachments',
            'illustrations',
            'links',
            'files',
            'courses',
            'users',
            'external_tools',
            'usergroups',
        ];
        $resourceFormatRepo = $em->getRepository(ResourceFormat::class);
        $formatName = (\in_array($name, $txtTypes, true) ? 'txt' : 'html');
        $resourceFormat = $resourceFormatRepo->findOneBy([
            'title' => $formatName,
        ]);
        if ($resourceFormat) {
            $resourceNode->setResourceFormat($resourceFormat);
        }

        $resource->setResourceNode($resourceNode);

        // Update resourceNode title from Resource.
        $this->updateResourceName($resource);

        // Bind a single-entry resourceLinkList to the session-resolved course
        // context before the links are materialized, so the request body cannot
        // target a foreign course (IDOR).
        $this->normalizeSingleLinkContextFromSession($resource);

        BaseResourceFileAction::setLinks($resource, $em);

        // Upload File was set in BaseResourceFileAction.php
        if ($resource->hasUploadFile()) {
            $uploadedFile = $resource->getUploadFile();

            // File upload.
            if ($uploadedFile instanceof UploadedFile) {
                $resourceFile = (new ResourceFile())
                    ->setTitle($uploadedFile->getFilename())
                    ->setOriginalName($uploadedFile->getFilename())
                    ->setFile($uploadedFile)
                ;
                $resourceNode->addResourceFile($resourceFile);
                $em->persist($resourceNode);
            }
        }

        $resource->setResourceNode($resourceNode);

        $this->applyResourceLanguageFromRequest($resource, $eventArgs);

        // All resources should have a parent, except AccessUrl.
        if (!($resource instanceof AccessUrl) && null === $resourceNode->getParent()) {
            $message = \sprintf(
                'ResourceListener: Resource %s, has a resource node, but this resource node must have a parent',
                $resource->getResourceName()
            );

            throw new InvalidArgumentException($message);
        }

        if ($resource instanceof CCalendarEvent) {
            $this->addCCalendarEventGlobalLink($resource, $eventArgs);
        }
    }

    public function updateResourceName(AbstractResource $resource): void
    {
        $resourceName = $resource->getResourceName();

        // Legacy Chamilo 1.x data may have empty titles/filenames. Use a safe
        // fallback so migrations do not abort on dirty rows.
        if (empty($resourceName)) {
            $resourceName = 'resource-'.$resource->getResourceIdentifier();
        }

        $resourceNode = $resource->getResourceNode();
        if (null === $resourceNode) {
            return;
        }

        $extension = $this->slugify->slugify(pathinfo($resourceName, PATHINFO_EXTENSION));
        if (empty($extension)) {
            // $slug = $this->slugify->slugify($resourceName);
        }
        $resourceNode->setTitle($resourceName);
    }

    /**
     * Forces a single-entry resourceLinkList to bind to the current course
     * context resolved by CidReqListener (stored in the session), which is the
     * same context that gated the operation's `security:` expression.
     *
     * Only the link visibility is taken from the request body; the cid/sid/gid
     * are overwritten with the session context, so a request body cannot bind a
     * resource to a foreign course (IDOR). Requests carrying more than one link
     * are an explicit multi-context write and are left untouched, as are
     * user/usergroup-scoped links (e.g. personal files) and any non-API or
     * out-of-course-context persist (course copy, fixtures, CLI commands).
     *
     * CAssignment and CAttendance have no legitimate multi-course/multi-session use case
     * (unlike CCalendarEvent, which a teacher may send to several courses at once), so for
     * those two the context always wins, however many entries the body sent: otherwise a
     * second, attacker-chosen entry let a teacher plant an assignment or attendance sheet
     * in any other course (api-coursebundle-02).
     */
    public function normalizeSingleLinkContextFromSession(AbstractResource $resource): void
    {
        $links = $resource->getResourceLinkArray();
        $forceSingleContext = $resource instanceof CAssignment || $resource instanceof CAttendance;

        // Multiple entries are an explicit multi-context request: honor them inside the current course only.
        if (!$forceSingleContext && 1 !== \count($links)) {
            $this->assertLinksInCurrentCourse($links);

            return;
        }

        $entry = $links[0] ?? [];
        if (!\is_array($entry)) {
            if (!$forceSingleContext) {
                return;
            }
            $entry = [];
        }

        // User/usergroup-scoped links (e.g. personal files) are not course links.
        if (!$forceSingleContext && (!empty($entry['uid']) || !empty($entry['ugid']))) {
            return;
        }

        $request = $this->request->getMainRequest();
        if (null === $request || !$request->hasSession()) {
            return;
        }

        // Restrict to API Platform requests: the only path where the
        // resourceLinkList originates from untrusted request input. Programmatic
        // persists must keep their explicit context.
        if (!str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        $session = $request->getSession();

        $course = $session->get('course');
        if (!$course instanceof Course) {
            return;
        }

        $context = ['cid' => (int) $course->getId()];

        $courseSession = $session->get('session');
        if ($courseSession instanceof Session) {
            $context['sid'] = (int) $courseSession->getId();
        }

        $group = $session->get('group');
        if ($group instanceof CGroup) {
            $context['gid'] = (int) $group->getIid();
        } elseif ($resource instanceof CCalendarEvent && !empty($entry['gid'])) {
            // A course event sent to one group: CCalendarEventVoter (CREATE) already checked
            // that the group belongs to the course, see AgendaHelper::getNewEventLinks().
            $context['gid'] = (int) $entry['gid'];
        }

        $context['visibility'] = isset($entry['visibility'])
            ? (int) $entry['visibility']
            : ResourceLink::VISIBILITY_PUBLISHED;

        $resource->setResourceLinkArray([$context]);
    }

    /**
     * CDocument/CLink/CGlossary nodes are created from a dedicated controller that already
     * calls BaseResourceFileAction::assertParentNodeIsInCurrentCourse() before the body reaches
     * the processor. CAssignment (via its own parentResourceNode in assignment:write) and
     * CAttendance (via the unchecked parentResourceNodeId fallback below, which its own frontend
     * relies on) are the two AbstractResource types that reach a parent node without going
     * through such a controller, so without this a teacher could nest a new assignment's or
     * attendance sheet's node under another course's tree while its resource link stayed bound to
     * their own course, corrupting that course's path and quota (api-coursebundle-02).
     */
    private function assertParentNodeBelongsToRequestCourse(AbstractResource $resource, ResourceNode $parentNode): void
    {
        if (!$resource instanceof CAssignment && !$resource instanceof CAttendance) {
            return;
        }

        $request = $this->request->getMainRequest();
        if (null === $request || !$request->hasSession() || !str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        $course = $request->getSession()->get('course');
        if (!$course instanceof Course) {
            return;
        }

        $courseNode = $course->getResourceNode();
        if (null === $courseNode || (int) $parentNode->getId() === (int) $courseNode->getId()) {
            return;
        }

        // Materialized paths end each segment with "-<id>/", so the prefix cannot match a
        // different course by accident.
        if (!str_starts_with((string) $parentNode->getPath(), (string) $courseNode->getPath())) {
            throw new AccessDeniedHttpException('The parent resource node does not belong to the current course.');
        }
    }

    private function assertLinksInCurrentCourse(array $links): void
    {
        $request = $this->request->getMainRequest();
        if (null === $request || !$request->hasSession() || !str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $course = $request->getSession()->get('course');
        $courseId = $course instanceof Course ? (int) $course->getId() : 0;

        foreach ($links as $entry) {
            if (\is_array($entry) && !empty($entry['cid']) && (int) $entry['cid'] !== $courseId) {
                throw new AccessDeniedHttpException('Resource link outside the current course.');
            }
        }
    }

    private function applyResourceLanguageFromRequest(AbstractResource $resource, LifecycleEventArgs $eventArgs): void
    {
        $currentRequest = $this->request->getCurrentRequest();
        $hasLanguage = false;
        $rawLanguage = null;

        if (null !== $currentRequest) {
            if ($currentRequest->request->has('language')) {
                $hasLanguage = true;
                $rawLanguage = $currentRequest->request->get('language');
            } else {
                $content = trim($currentRequest->getContent());
                if ('' !== $content) {
                    $payload = json_decode($content, true);
                    if (\is_array($payload) && \array_key_exists('language', $payload)) {
                        $hasLanguage = true;
                        $rawLanguage = $payload['language'];
                    }
                }
            }
        }

        if (!$hasLanguage && null !== $resource->language) {
            $hasLanguage = true;
            $rawLanguage = $resource->language;
        }

        if (!$hasLanguage) {
            return;
        }

        $em = $eventArgs->getObjectManager();
        $language = $this->findLanguage($rawLanguage, $em);
        $resourceNode = $resource->getResourceNode();

        if (null === $resourceNode) {
            return;
        }

        $resourceNode->setLanguage($language);

        foreach ($resourceNode->getResourceFiles() as $resourceFile) {
            if ($resourceFile instanceof ResourceFile) {
                $resourceFile->setLanguage($language);
            }
        }
    }

    private function findLanguage(mixed $rawLanguage, ObjectManager $em): ?Language
    {
        if (null === $rawLanguage) {
            return null;
        }

        if (\is_array($rawLanguage)) {
            if (isset($rawLanguage['@id'])) {
                $rawLanguage = $rawLanguage['@id'];
            } elseif (isset($rawLanguage['isocode'])) {
                $rawLanguage = $rawLanguage['isocode'];
            } elseif (isset($rawLanguage['id'])) {
                $rawLanguage = $rawLanguage['id'];
            }
        }

        $languageCode = trim((string) $rawLanguage);
        if ('' === $languageCode) {
            return null;
        }

        if (preg_match('#/api/languages/(\d+)$#', $languageCode, $matches) || ctype_digit($languageCode)) {
            $languageId = isset($matches[1]) ? (int) $matches[1] : (int) $languageCode;
            $language = $em->getRepository(Language::class)->find($languageId);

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

    private function addCCalendarEventGlobalLink(CCalendarEvent $event, PrePersistEventArgs $eventArgs): void
    {
        $currentRequest = $this->request->getCurrentRequest();

        if (null === $currentRequest) {
            return;
        }

        $type = $currentRequest->query->get('type');
        if (null === $type) {
            $content = $currentRequest->getContent();
            $params = json_decode($content, true);
            if (isset($params['isGlobal']) && 1 === (int) $params['isGlobal']) {
                $type = 'global';
            }
        }

        if ('global' === $type) {
            $em = $eventArgs->getObjectManager();
            $resourceNode = $event->getResourceNode();

            $globalLink = new ResourceLink();
            $globalLink->setCourse(null)
                ->setSession(null)
                ->setGroup(null)
                ->setUser(null)
            ;

            $alreadyHasGlobalLink = false;
            foreach ($resourceNode->getResourceLinks() as $existingLink) {
                if (null === $existingLink->getCourse() && null === $existingLink->getSession()
                    && null === $existingLink->getGroup()
                    && null === $existingLink->getUser()
                ) {
                    $alreadyHasGlobalLink = true;

                    break;
                }
            }

            if (!$alreadyHasGlobalLink) {
                $resourceNode->addResourceLink($globalLink);
                $em->persist($globalLink);
            }
        }
    }

    /**
     * When updating a Resource.
     */
    public function preUpdate(AbstractResource $resource, PreUpdateEventArgs $eventArgs): void
    {
        $resourceNode = $resource->getResourceNode();

        if (null === $resourceNode) {
            return;
        }

        $parentResourceNode = $resource->getParent()?->resourceNode;

        if ($parentResourceNode) {
            $resourceNode->setParent($parentResourceNode);
        }

        $this->updateResourceName($resource);

        $this->applyResourceLanguageFromRequest($resource, $eventArgs);

        // error_log('Resource listener preUpdate');
        // $this->setLinks($resource, $eventArgs->getEntityManager());
    }

    public function preRemove(AbstractResource $resource, LifecycleEventArgs $args): void
    {
        if (!$resource instanceof CDocument) {
            return;
        }

        $em = $args->getObjectManager();
        \assert($em instanceof EntityManagerInterface);
        $em->createQueryBuilder()
            ->delete(CLpItem::class, 'i')
            ->where('i.path = :path')
            ->andWhere('i.itemType = :type')
            ->setParameter('path', $resource->getIid())
            ->setParameter('type', 'document')
            ->getQuery()
            ->execute()
        ;

        // The documents of a deleted folder are deleted with it: nobody can reach them to do it later.
        $children = $em->getRepository(CDocument::class)->createQueryBuilder('d')
            ->innerJoin('d.resourceNode', 'node')
            ->where('node.parent = :parent')
            ->setParameter('parent', (int) $resource->getResourceNode()?->getId())
            ->getQuery()
            ->getResult()
        ;
        foreach ($children as $child) {
            $em->remove($child);
        }
    }
}
