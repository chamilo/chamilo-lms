<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceRight;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Helpers\PageHelper;
use Chamilo\CoreBundle\Helpers\ResourceAclHelper;
use Chamilo\CoreBundle\Helpers\SessionVisibilityHelper;
use Chamilo\CoreBundle\Security\CourseGroupToolAccess;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CStudentPublicationComment;
use Chamilo\CourseBundle\Entity\CStudentPublicationRelDocument;
use ChamiloSession;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends Voter<'CREATE'|'VIEW'|'EDIT'|'DELETE'|'EXPORT', ResourceNode>
 */
class ResourceNodeVoter extends Voter
{
    public const VIEW = 'VIEW';
    public const CREATE = 'CREATE';
    public const EDIT = 'EDIT';
    public const DELETE = 'DELETE';
    public const EXPORT = 'EXPORT';
    public const ROLE_CURRENT_COURSE_TEACHER = 'ROLE_CURRENT_COURSE_TEACHER';
    public const ROLE_CURRENT_COURSE_STUDENT = 'ROLE_CURRENT_COURSE_STUDENT';
    public const ROLE_CURRENT_COURSE_GROUP_TEACHER = 'ROLE_CURRENT_COURSE_GROUP_TEACHER';
    public const ROLE_CURRENT_COURSE_GROUP_STUDENT = 'ROLE_CURRENT_COURSE_GROUP_STUDENT';
    public const ROLE_CURRENT_COURSE_SESSION_TEACHER = 'ROLE_CURRENT_COURSE_SESSION_TEACHER';
    public const ROLE_CURRENT_COURSE_SESSION_STUDENT = 'ROLE_CURRENT_COURSE_SESSION_STUDENT';

    public function __construct(
        private Security $security,
        private RequestStack $requestStack,
        private SettingsManager $settingsManager,
        private EntityManagerInterface $entityManager,
        private PageHelper $pageHelper,
        private readonly ResourceAclHelper $resourceAclHelper,
        private readonly CourseGroupToolAccess $groupToolAccess,
        private readonly SessionVisibilityHelper $sessionVisibility,
    ) {}

    public static function getReaderMask(): int
    {
        return ResourceAclHelper::getPermissionMask([self::VIEW]);
    }

    public static function getEditorMask(): int
    {
        return ResourceAclHelper::getPermissionMask([self::VIEW, self::EDIT]);
    }

    protected function supports(string $attribute, $subject): bool
    {
        $options = [
            self::VIEW,
            self::CREATE,
            self::EDIT,
            self::DELETE,
            self::EXPORT,
        ];

        // if the attribute isn't one we support, return false
        if (!\in_array($attribute, $options, true)) {
            return false;
        }

        // only vote on ResourceNode objects inside this voter
        return $subject instanceof ResourceNode;
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token): bool
    {
        /** @var ResourceNode $resourceNode */
        $resourceNode = $subject;
        $resourceTypeName = $resourceNode->getResourceType()->getTitle();

        // Removing a course node would skip CourseHelper::deleteCourse() and its cleanup.
        if (self::DELETE === $attribute && 'courses' === $resourceTypeName) {
            return false;
        }

        // Illustrations are always visible, nothing to check. Changing them follows the rules below.
        if (self::VIEW === $attribute && 'illustrations' === $resourceTypeName) {
            return true;
        }

        $isAdmin = $this->security->isGranted('ROLE_ADMIN');

        // A course's own node follows the CourseVoter rules for the course it belongs to.
        if ('courses' === $resourceTypeName && !$isAdmin) {
            return $this->canAccessCourseNode($attribute, $resourceNode);
        }

        // Checking admin role.
        if ($isAdmin) {
            return true;
        }

        if ('files' === $resourceTypeName && $this->isDeletedFile($resourceNode)) {
            return false;
        }

        if (self::VIEW === $attribute && $this->canViewOwnStudentPublicationRelatedResource($resourceNode, $token)) {
            return true;
        }

        if (self::VIEW === $attribute && $this->isBlogResource($resourceNode)) {
            return true;
        }

        // Special case: allow file assets that are embedded inside a visible system announcement.
        if (self::VIEW === $attribute && $this->isAnnouncementFileVisibleForCurrentRequest($resourceNode, $token)) {
            return true;
        }

        // Special case: allow quiz attempt feedback audio files to be played by
        // authorized users (student/teacher) when opened from exercise/LP views.
        if (self::VIEW === $attribute && $this->isQuizAttemptFeedbackVisibleForCurrentRequest($resourceNode, $token)) {
            return true;
        }

        if (self::VIEW === $attribute && $this->isPersonalDocumentFileVisibleForCurrentRequest($resourceNode, $token)) {
            return true;
        }

        if (self::VIEW === $attribute && $this->isPersonalFileVisibleForAll($resourceNode, $token)) {
            return true;
        }

        switch ($attribute) {
            case self::VIEW:
                if ($resourceNode->isPublic()) {
                    return true;
                }

                // Exception: allow access to hotspot question images if student can view the quiz
                $questionRepo = $this->entityManager->getRepository(CQuizQuestion::class);
                $question = $questionRepo->findOneBy(['resourceNode' => $resourceNode]);
                if ($question) {
                    // Check if it's a Hotspot-type question
                    if (\in_array($question->getType(), [6, 7, 8, 20, 13], true)) { // HOT_SPOT, HOT_SPOT_ORDER, HOT_SPOT_DELINEATION, ANNOTATION
                        $rel = $this->entityManager
                            ->getRepository(CQuizRelQuestion::class)
                            ->findOneBy(['question' => $question])
                        ;

                        if ($rel && $rel->getQuiz()) {
                            $quiz = $rel->getQuiz();
                            // Allow if the user has VIEW rights on the quiz
                            if ($this->security->isGranted('VIEW', $quiz)) {
                                return true;
                            }
                        }
                    }
                }

                // no break
            case self::EDIT:
                break;
        }

        // A learner is the creator of the node of their own submission: apply the submission rules before the
        // creator shortcut, so the generic ResourceNode operations cannot bypass them.
        $currentUser = $token->getUser();
        if (\in_array($attribute, [self::EDIT, self::DELETE], true)
            && 'student_publications' === $resourceTypeName
            && $currentUser instanceof User
            && !$this->mayChangeSubmission($attribute, $resourceNode, $currentUser)
        ) {
            return false;
        }

        $user = $token->getUser();
        // Check if I'm the owner.
        $creator = $resourceNode->getCreator();

        if ($creator instanceof UserInterface
            && $user instanceof UserInterface
            && $user->getUserIdentifier() === $creator->getUserIdentifier()
        ) {
            return true;
        }

        $resourceTypeTitle = $resourceNode->getResourceType()->getTitle();
        if (
            \in_array($resourceTypeTitle, [
                'student_publications',
                'student_publications_corrections',
                'student_publications_comments',
            ], true)
        ) {
            if ($creator instanceof UserInterface
                && $user instanceof UserInterface
                && $user->getUserIdentifier() === $creator->getUserIdentifier()
            ) {
                return true;
            }

            if (!$user instanceof User) {
                return false;
            }

            // The context roles are handed out on open courses to any authenticated
            // visitor, and they describe the course of the request rather than the one
            // the submission belongs to. Neither is good enough to hand over somebody
            // else's work, so membership of the submission's own course is required.
            if (self::VIEW === $attribute) {
                $submission = $this->findStudentSubmission($resourceNode, $resourceTypeTitle);
                if (null !== $submission) {
                    return $this->canViewOthersSubmission($submission, $user);
                }

                if ($this->isAssignmentFolder($resourceNode, $resourceTypeTitle)) {
                    return $this->teachesResourceCourse($resourceNode, $user)
                        || $this->belongsToResourceCourseAndGroup($resourceNode, $user, true);
                }

                return $this->teachesResourceCourse($resourceNode, $user)
                    || $this->belongsToResourceCourseAndGroup($resourceNode, $user);
            }

            // Everything else changes the submission, which its author (cleared above) and
            // the teachers of its course may do — never a fellow student of that course.
            return $this->teachesResourceCourse($resourceNode, $user);
        }

        // A document attached to an assignment is readable by whoever can view that assignment.
        if (self::VIEW === $attribute && 'files' === $resourceNode->getResourceType()->getTitle()) {
            $document = $this->entityManager
                ->getRepository(CDocument::class)
                ->findOneBy(['resourceNode' => $resourceNode])
            ;

            if ($document) {
                $relations = $this->entityManager
                    ->getRepository(CStudentPublicationRelDocument::class)
                    ->findBy(['document' => $document])
                ;

                foreach ($relations as $relation) {
                    $publicationNode = $relation->getPublication()->getResourceNode();

                    if (null !== $publicationNode && $this->security->isGranted(self::VIEW, $publicationNode)) {
                        return true;
                    }
                }
            }
        }

        // Checking links connected to this resource.
        $request = $this->requestStack->getCurrentRequest();

        $courseId = 0;
        $sessionId = 0;
        $groupId = 0;
        $isFromLearningPath = false;

        if (null !== $request) {
            $courseId = (int) $request->get('cid');
            $sessionId = (int) $request->get('sid');
            $groupId = (int) $request->get('gid');

            // Detect learning path context from request parameters.
            $lpId = $request->query->getInt('lp_id', 0);
            $lpItemId = $request->query->getInt('lp_item_id', 0);
            $origin = (string) $request->query->get('origin', '');

            $isFromLearningPath = $lpId > 0 || $lpItemId > 0 || 'learnpath' === $origin;

            // Try Session values.
            if (empty($courseId) && $request->hasSession()) {
                $courseId = (int) $request->getSession()->get('cid');
                $sessionId = (int) $request->getSession()->get('sid');
                $groupId = (int) $request->getSession()->get('gid');

                if (0 === $courseId) {
                    $courseId = (int) ChamiloSession::read('cid');
                    $sessionId = (int) ChamiloSession::read('sid');
                    $groupId = (int) ChamiloSession::read('gid');
                }
            }
        }

        $links = $resourceNode->getResourceLinks();
        $firstLink = $links->first();
        if ($resourceNode->hasResourceFile() && $firstLink) {
            if (0 === $courseId && $firstLink->getCourse() instanceof Course) {
                $courseId = (int) $firstLink->getCourse()->getId();
            }
            if (0 === $sessionId && $firstLink->getSession() instanceof Session) {
                $sessionId = (int) $firstLink->getSession()->getId();
            }
            if (0 === $groupId && $firstLink->getGroup() instanceof CGroup) {
                $groupId = (int) $firstLink->getGroup()->getIid();
            }
            // A course open to the world opens its files for reading only.
            if (self::VIEW === $attribute
                && $firstLink->getCourse() instanceof Course
                && $firstLink->getCourse()->isPublic()
            ) {
                return true;
            }
        }

        $linkFound = 0;
        $link = null;

        foreach ($links as $link) {
            // Check if resource was sent to the current user.
            $linkUser = $link->getUser();
            if ($linkUser instanceof UserInterface
                && $user instanceof UserInterface
                && $linkUser->getUserIdentifier() === $user->getUserIdentifier()) {
                $linkFound = 2;

                break;
            }

            $linkCourse = $link->getCourse();

            // Course found, but courseId not set, skip course checking.
            if ($linkCourse instanceof Course && empty($courseId)) {
                continue;
            }

            $linkSession = $link->getSession();
            $linkGroup = $link->getGroup();

            if (null === $linkUser
                && $linkGroup instanceof CGroup && !empty($groupId)
                && $linkSession instanceof Session && !empty($sessionId)
                && $linkCourse instanceof Course
                && ($linkCourse->getId() === $courseId
                && $linkSession->getId() === $sessionId
                && $linkGroup->getIid() === $groupId)
            ) {
                $linkFound = 3;

                break;
            }

            // Check if resource was sent inside a group in a base course.
            if (null === $linkUser
                && empty($sessionId)
                && $linkGroup instanceof CGroup && !empty($groupId)
                && $linkCourse instanceof Course
                && ($linkCourse->getId() === $courseId && $linkGroup->getIid() === $groupId)
                // Prevent matching a session-scoped group link as a base-course group link.
                && null === $linkSession
            ) {
                $linkFound = 4;

                break;
            }

            // Check if resource was sent to a course inside a session.
            if (null === $linkUser
                && $linkSession instanceof Session && !empty($sessionId)
                && $linkCourse instanceof Course
                && ($linkCourse->getId() === $courseId && $linkSession->getId() === $sessionId)
                // Prevent leaking group-scoped resources into the session course context.
                && null === $linkGroup
            ) {
                $linkFound = 5;

                break;
            }

            // Check if resource was sent to a course (course context only).
            if (null === $linkUser
                && $linkCourse instanceof Course
                && $linkCourse->getId() === $courseId
                && null === $linkSession
                && null === $linkGroup
            ) {
                $linkFound = 6;

                break;
            }
        }

        if (0 === $linkFound) {
            return false;
        }

        // Only the teachers, tutors and coaches below keep their rights whatever the state of the group's tool.
        $learnerMayRead = $this->isGroupToolOfLinkOpenTo($link, $resourceNode, $user instanceof User ? $user : null);

        // Getting rights from the link
        $rightsFromResourceLink = $link->getResourceRights();

        $rights = [];
        if ($rightsFromResourceLink->count() > 0) {
            // Taken rights from the link.
            $rights = $rightsFromResourceLink;
        }

        // By default, the rights are:
        // Teachers: CRUD.
        // Students: Only read.
        // Anons: Only read.
        $readerMask = self::getReaderMask();
        $editorMask = self::getEditorMask();

        if ($courseId && $link->hasCourse() && $link->getCourse()->getId() === $courseId) {
            // If teacher.
            if ($this->security->isGranted(self::ROLE_CURRENT_COURSE_TEACHER)) {
                $resourceRight = (new ResourceRight())
                    ->setMask($editorMask)
                    ->setRole(self::ROLE_CURRENT_COURSE_TEACHER)
                ;
                $rights[] = $resourceRight;
            }

            // If student.
            // Normal case: resource must be published.
            // Exception: when the resource is being opened from a learning path item,
            // allow VIEW even if the underlying ResourceLink visibility is hidden in the tool.
            if ($learnerMayRead
                && $this->security->isGranted(self::ROLE_CURRENT_COURSE_STUDENT)
                && (ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility() || $isFromLearningPath)
            ) {
                $resourceRight = (new ResourceRight())
                    ->setMask($readerMask)
                    ->setRole(self::ROLE_CURRENT_COURSE_STUDENT)
                ;
                $rights[] = $resourceRight;
            }

            // For everyone.
            if ($learnerMayRead
                && ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility()
                && $link->getCourse()->isPublic()
            ) {
                $resourceRight = (new ResourceRight())
                    ->setMask($readerMask)
                    ->setRole('IS_AUTHENTICATED_ANONYMOUSLY')
                ;
                $rights[] = $resourceRight;
            }
        }

        if (!empty($groupId)) {
            if ($this->security->isGranted(self::ROLE_CURRENT_COURSE_GROUP_TEACHER)) {
                $resourceRight = (new ResourceRight())
                    ->setMask($editorMask)
                    ->setRole(self::ROLE_CURRENT_COURSE_GROUP_TEACHER)
                ;
                $rights[] = $resourceRight;
            }

            if ($learnerMayRead
                && $this->security->isGranted(self::ROLE_CURRENT_COURSE_GROUP_STUDENT)) {
                $resourceRight = (new ResourceRight())
                    ->setMask($readerMask)
                    ->setRole(self::ROLE_CURRENT_COURSE_GROUP_STUDENT)
                ;
                $rights[] = $resourceRight;
            }
        }

        if (!empty($sessionId)) {
            // A base-course link (no session) is shared by every session, so matching it here only
            // means the coach may read it like their own students do; editing it belongs to a
            // teacher of the base course, not to a coach who merely opened it from a session.
            $linkBelongsToSession = $link->getSession() instanceof Session && $link->getSession()->getId() === $sessionId;

            if ($this->security->isGranted(self::ROLE_CURRENT_COURSE_SESSION_TEACHER)) {
                $resourceRight = (new ResourceRight())
                    ->setMask($linkBelongsToSession ? $editorMask : $readerMask)
                    ->setRole(self::ROLE_CURRENT_COURSE_SESSION_TEACHER)
                ;
                $rights[] = $resourceRight;
            }

            if ($learnerMayRead
                && $this->security->isGranted(self::ROLE_CURRENT_COURSE_SESSION_STUDENT)) {
                $resourceRight = (new ResourceRight())
                    ->setMask($readerMask)
                    ->setRole(self::ROLE_CURRENT_COURSE_SESSION_STUDENT)
                ;
                $rights[] = $resourceRight;
            }
        }

        if (empty($rights)
            && $learnerMayRead
            && ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility()
            && $this->mayUseDefaultReadFallback($link, $resourceNode, $user)
        ) {
            // Give just read access.
            $resourceRight = (new ResourceRight())
                ->setMask($readerMask)
                ->setRole('ROLE_USER')
            ;
            $rights[] = $resourceRight;
        }

        return $this->resourceAclHelper->isAllowed($attribute, $link, $rights);
    }

    /**
     * Checks if the current request is viewing a document file that is embedded
     * inside a visible system announcement, delegating the heavy logic to PageHelper.
     */
    /**
     * Whether the submission rules let this user change a submission file. Teachers of its course are not bound by
     * them; neither are assignment folders.
     */
    private function mayChangeSubmission(string $attribute, ResourceNode $resourceNode, User $user): bool
    {
        $submission = $this->entityManager->getRepository(CStudentPublication::class)->findOneBy(['resourceNode' => $resourceNode]);
        if (!$submission instanceof CStudentPublication
            || 'file' !== $submission->getFiletype()
            || $submission->getUser()->getId() !== $user->getId()
        ) {
            return true;
        }

        $course = $submission->getFirstResourceLink()?->getCourse();
        if (null === $course) {
            return false;
        }

        if ($course->hasUserAsTeacher($user)
            || $this->security->isGranted(self::ROLE_CURRENT_COURSE_SESSION_TEACHER)
        ) {
            return true;
        }

        if (1 !== (int) api_get_course_setting('student_delete_own_publication', $course)
            || $submission->getQualificatorId() > 0
            || null !== $submission->getDateOfQualification()
        ) {
            return false;
        }

        return self::DELETE === $attribute
            || 'true' !== $this->settingsManager->getSetting('work.block_student_publication_edition');
    }

    /**
     * Reading a course node needs VIEW on the course; changing or adding to it needs EDIT.
     * A course node without its course is admin-only.
     */
    private function canAccessCourseNode(string $attribute, ResourceNode $resourceNode): bool
    {
        $course = $this->entityManager->getRepository(Course::class)->findOneBy(['resourceNode' => $resourceNode]);

        if (!$course instanceof Course) {
            return false;
        }

        $courseAttribute = match ($attribute) {
            self::VIEW, self::EXPORT => CourseVoter::VIEW,
            default => CourseVoter::EDIT,
        };

        return $this->security->isGranted($courseAttribute, $course);
    }

    private function isAnnouncementFileVisibleForCurrentRequest(ResourceNode $resourceNode, TokenInterface $token): bool
    {
        $type = $resourceNode->getResourceType()?->getTitle();
        if ('files' !== $type) {
            return false;
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return false;
        }

        $pathInfo = (string) $request->getPathInfo();
        if ('' === $pathInfo) {
            return false;
        }

        // Extract file identifier from /r/document/files/{identifier}/view.
        $segments = explode('/', trim($pathInfo, '/'));
        $identifier = null;
        if (\count($segments) >= 4) {
            // ... /r/document/files/{identifier}/view
            $identifier = $segments[\count($segments) - 2] ?? null;
        }

        $userFromToken = $token->getUser();
        $user = $userFromToken instanceof UserInterface ? $userFromToken : null;
        $locale = $request->getLocale();

        return $this->pageHelper->isFilePathExposedByVisibleAnnouncement(
            $pathInfo,
            \is_string($identifier) ? $identifier : null,
            $user,
            $locale
        );
    }

    /**
     * Allows access to quiz attempt feedback audio files for authenticated users.
     *
     * This is a narrow compatibility exception for:
     * /r/quiz/attempt_feedback/{uuid}/view
     *
     * It avoids depending on cid/sid contextual roles, which are often missing
     * on direct /r/... resource requests.
     */
    private function isQuizAttemptFeedbackVisibleForCurrentRequest(ResourceNode $resourceNode, TokenInterface $token): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return false;
        }

        $pathInfo = (string) $request->getPathInfo();
        if ('' === $pathInfo) {
            return false;
        }

        // Match only:
        // /r/quiz/attempt_feedback/{uuid}/view
        // /r/quiz/attempt_file/{uuid}/view
        if (!preg_match('#^/r/quiz/(attempt_feedback|attempt_file)/[0-9a-fA-F-]{36}/view$#', $pathInfo)) {
            return false;
        }

        $user = $token->getUser();
        if (!$user instanceof UserInterface) {
            return false;
        }

        // Reject explicit cross-site requests when headers are present.
        if ($this->hasCrossSiteHeaderMismatch($request)) {
            return false;
        }

        // Keep the exception scoped to expected resource types.
        $type = strtolower((string) ($resourceNode->getResourceType()?->getTitle() ?? ''));
        if (!\in_array($type, ['files', 'quiz', 'attempt_feedback', 'attempt_file'], true)) {
            return false;
        }

        return true;
    }

    /**
     * Allows access to personal files for all authenticated users when the
     * corresponding platform setting is enabled.
     */
    private function isPersonalFileVisibleForAll(ResourceNode $resourceNode, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof UserInterface) {
            return false;
        }

        if (!$resourceNode->hasResourceFile()) {
            return false;
        }

        if (!$this->isTruthySettingValue(
            $this->settingsManager->getSetting('security.access_to_personal_file_for_all', true)
        )) {
            return false;
        }

        return $this->isPersonalFileResource($resourceNode);
    }

    /**
     * Allows authenticated users to view direct document file resources that
     * are backed by a personal file when the global setting is enabled.
     *
     * This targets URLs like:
     * /r/document/files/{uuid}/view
     */
    private function isPersonalDocumentFileVisibleForCurrentRequest(ResourceNode $resourceNode, TokenInterface $token): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return false;
        }

        $user = $token->getUser();
        if (!$user instanceof UserInterface) {
            return false;
        }

        $pathInfo = (string) $request->getPathInfo();
        if ('' === $pathInfo) {
            return false;
        }

        if (!preg_match('#^/r/document/files/[0-9a-fA-F-]{36}/view$#', $pathInfo)) {
            return false;
        }

        if ($this->hasCrossSiteHeaderMismatch($request)) {
            return false;
        }

        if (!$resourceNode->hasResourceFile()) {
            return false;
        }

        if (!$this->isTruthySettingValue(
            $this->settingsManager->getSetting('security.access_to_personal_file_for_all', true)
        )) {
            return false;
        }

        return $this->isPersonalFileResource($resourceNode);
    }

    /**
     * Detects whether the resource node belongs to the personal files area.
     *
     * The primary source of truth is the personal_file table because some
     * personal files do not have any resource_link row.
     */
    private function isPersonalFileResource(ResourceNode $resourceNode): bool
    {
        foreach ($resourceNode->getResourceLinks() as $resourceLink) {
            if ($resourceLink->getUser() instanceof UserInterface) {
                return true;
            }
        }

        $resourceNodeId = $resourceNode->getId();
        if (null === $resourceNodeId) {
            return false;
        }

        $sql = 'SELECT 1 FROM personal_file WHERE resource_node_id = :resourceNodeId LIMIT 1';
        $exists = $this->entityManager
            ->getConnection()
            ->fetchOne($sql, ['resourceNodeId' => $resourceNodeId])
        ;

        return false !== $exists && null !== $exists;
    }

    private function isTruthySettingValue(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        $normalized = strtolower(trim((string) $value));

        return \in_array($normalized, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Returns true when Origin/Referer explicitly points to another host.
     * Missing headers are allowed (common in some browsers/privacy settings).
     */
    private function hasCrossSiteHeaderMismatch(Request $request): bool
    {
        $currentHost = (string) $request->getSchemeAndHttpHost();

        foreach (['origin', 'referer'] as $headerName) {
            $headerValue = trim((string) $request->headers->get($headerName, ''));
            if ('' === $headerValue) {
                continue;
            }

            $parsed = parse_url($headerValue);
            if (!\is_array($parsed)) {
                continue;
            }

            $scheme = isset($parsed['scheme']) ? (string) $parsed['scheme'] : '';
            $host = isset($parsed['host']) ? (string) $parsed['host'] : '';
            $port = isset($parsed['port']) ? (int) $parsed['port'] : null;

            if ('' === $scheme || '' === $host) {
                continue;
            }

            $headerHost = $scheme.'://'.$host.(null !== $port ? ':'.$port : '');
            if ($headerHost !== $currentHost) {
                return true;
            }
        }

        return false;
    }

    private function isBlogResource(ResourceNode $node): bool
    {
        $type = $node->getResourceType()?->getTitle();
        if (\in_array($type, ['blog', 'blogs', 'c_blog', 'c_blogs'], true)) {
            return true;
        }

        $firstLink = $node->getResourceLinks()->first();
        if ($firstLink && method_exists($firstLink, 'getTool') && $firstLink->getTool()) {
            $toolName = method_exists($firstLink->getTool(), 'getName')
                ? $firstLink->getTool()->getName()
                : $firstLink->getTool()->getTitle();

            if (\in_array(strtolower((string) $toolName), ['blog', 'blogs'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deleting a document or a personal file keeps its node and its file, which then belong to no resource.
     */
    private function isDeletedFile(ResourceNode $resourceNode): bool
    {
        if (null === $resourceNode->getId() || !$resourceNode->hasResourceFile()) {
            return false;
        }

        foreach ([CDocument::class, PersonalFile::class, GradebookCertificate::class] as $owner) {
            if ($this->entityManager->getRepository($owner)->count(['resourceNode' => $resourceNode->getId()]) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * VISIBILITY_PUBLISHED means published inside its own course, never portal-wide: the course's
     * own visibility answers that. The course id reaching this point falls back to the resource's
     * first link, so the link-matching loop also matches a request carrying no context, and the
     * context roles describe the course of the request rather than the one the link belongs to.
     * A course link therefore needs an open course or a real subscription to it.
     */
    private function mayUseDefaultReadFallback(
        ResourceLink $link,
        ResourceNode $resourceNode,
        ?UserInterface $user
    ): bool {
        $linkCourse = $link->getCourse();
        if (!$linkCourse instanceof Course) {
            return true;
        }

        // Only the admins, who are granted earlier, enter a hidden course, and only the teachers and coaches a
        // Closed one, but they may share the resource with another course that the user can read.
        if ($linkCourse->isHidden() || Course::CLOSED === $linkCourse->getVisibility()) {
            return $user instanceof User
                && ($this->belongsToLink($link, $user) || $this->mayReadThroughOtherCourse($link, $user));
        }

        if ($linkCourse->isPublic()) {
            return true;
        }

        // An OPEN_PLATFORM course opens its contents to every registered user, unless the
        // administrator requires a subscription first. CourseVoter reads the same pair.
        if (Course::OPEN_PLATFORM === $linkCourse->getVisibility()
            && !$this->isTruthySettingValue(
                $this->settingsManager->getSetting('course.block_registered_users_access_to_open_course_contents', true)
            )
        ) {
            return true;
        }

        return $user instanceof User && $this->belongsToResourceCourse($resourceNode, $user);
    }

    /**
     * A resource of a hidden or Closed course stays readable through another course that also shares it with
     * all its members. A link to a group, a class or a user is read in its own context only, a link to a
     * session needs a subscription to it, and a Closed course is only open to its teachers and coaches.
     */
    private function mayReadThroughOtherCourse(ResourceLink $link, User $user): bool
    {
        foreach ($link->getResourceNode()->getResourceLinks() as $other) {
            $otherCourse = $other->getCourse();
            if ($other === $link
                || !$otherCourse instanceof Course
                || $otherCourse->isHidden()
                || ResourceLink::VISIBILITY_PUBLISHED !== $other->getVisibility()
                || null !== $other->getGroup()
                || null !== $other->getUserGroup()
                || null !== $other->getUser()
            ) {
                continue;
            }

            // belongsToLink() does not come back here, so two Closed courses do not call each other.
            $mayRead = $other->getSession() instanceof Session || Course::CLOSED === $otherCourse->getVisibility()
                ? $this->belongsToLink($other, $user)
                : $this->mayUseDefaultReadFallback($other, $other->getResourceNode(), $user);
            if ($mayRead) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user takes part in one of the courses the resource is linked to,
     * as a real subscription rather than as a visitor of an open course.
     */
    private function belongsToResourceCourse(ResourceNode $resourceNode, User $user): bool
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
            if (true === $link->getCourse()?->isHidden()) {
                continue;
            }

            // Corrections and feedback are linked to the student they were sent to.
            $linkUser = $link->getUser();
            if ($linkUser instanceof User && $linkUser->getId() === $user->getId()) {
                return true;
            }

            $linkCourse = $link->getCourse();
            if (!$linkCourse instanceof Course) {
                continue;
            }

            $linkSession = $link->getSession();

            // Only the teachers and coaches take part in a Closed course.
            if (Course::CLOSED === $linkCourse->getVisibility()) {
                if ($this->isTeacherOrCoachOfLink($link, $linkCourse, $user)) {
                    return true;
                }

                continue;
            }

            if ($linkSession instanceof Session) {
                if ($linkSession->hasUserAsGeneralCoach($user)
                    || $linkSession->hasCourseCoachInCourse($user, $linkCourse)
                    || $linkSession->hasUserInCourse($user, $linkCourse, Session::STUDENT)
                ) {
                    return true;
                }

                continue;
            }

            if ($linkCourse->hasUserAsTeacher($user)
                || $linkCourse->hasSubscriptionByUser($user)
                || $this->isSubscribedToCourseThroughSession($user, $linkCourse)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Base-course content is shared with every session of the course, so a user enrolled in the
     * course only through a session (student or course coach, or general coach of a session
     * holding it) takes part in it too — the same terms CourseAccessResolver grants the session
     * context roles on.
     */
    private function isSubscribedToCourseThroughSession(User $user, Course $course): bool
    {
        $subscribed = $this->entityManager
            ->getRepository(SessionRelCourseRelUser::class)
            ->count(['user' => $user, 'course' => $course])
        ;
        if ($subscribed > 0) {
            return true;
        }

        foreach ($user->getSessionsAsGeneralCoach() as $session) {
            if ($session->hasCourse($course)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The teaching half of belongsToResourceCourse(): the course the resource belongs to, not the
     * one the request carries, and without the student terms that method also accepts.
     */
    private function teachesResourceCourse(ResourceNode $resourceNode, User $user): bool
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
            $linkCourse = $link->getCourse();
            if (!$linkCourse instanceof Course) {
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

    /**
     * An assignment (folder), as opposed to a learner submission, a correction or a comment.
     */
    private function isAssignmentFolder(ResourceNode $resourceNode, string $resourceTypeTitle): bool
    {
        if ('student_publications' !== $resourceTypeTitle) {
            return false;
        }

        $publication = $this->entityManager
            ->getRepository(CStudentPublication::class)
            ->findOneBy(['resourceNode' => $resourceNode])
        ;

        return $publication instanceof CStudentPublication && 'folder' === $publication->getFiletype();
    }

    /**
     * The learner submission a student publication node, its correction or its comment belongs
     * to; null for an assignment.
     */
    private function findStudentSubmission(ResourceNode $resourceNode, string $resourceTypeTitle): ?CStudentPublication
    {
        $publicationRepo = $this->entityManager->getRepository(CStudentPublication::class);
        $publication = match ($resourceTypeTitle) {
            'student_publications' => $publicationRepo->findOneBy(['resourceNode' => $resourceNode]),
            'student_publications_corrections' => null !== $resourceNode->getParent()
                ? $publicationRepo->findOneBy(['resourceNode' => $resourceNode->getParent()])
                : null,
            'student_publications_comments' => $this->entityManager
                ->getRepository(CStudentPublicationComment::class)
                ->findOneBy(['resourceNode' => $resourceNode])
                ?->getPublication(),
            default => null,
        };

        if ($publication instanceof CStudentPublication && 'file' === $publication->getFiletype()) {
            return $publication;
        }

        return null;
    }

    /**
     * Someone else's submission is for the people who correct it. Another learner only reads it
     * when its course shows new submissions to everybody (show_score 0) and it was accepted and
     * published, as getFile() in work.lib.php does.
     */
    private function canViewOthersSubmission(CStudentPublication $submission, User $user): bool
    {
        if ($this->correctsSubmission($submission, $user)) {
            return true;
        }

        if (true !== $submission->getAccepted()) {
            return false;
        }

        foreach ($submission->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            $course = $link->getCourse();
            if ($course instanceof Course
                && 0 === (int) $course->getShowScore()
                && $link->isPublished()
                && $this->belongsToLink($link, $user)
                && $this->isGroupToolOfLinkOpenTo($link, $submission->getResourceNode(), $user)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user takes part in the course or session the link points to, or is the user
     * the link was sent to.
     */
    private function belongsToLink(ResourceLink $link, User $user): bool
    {
        // Corrections and feedback are linked to the student they were sent to.
        $linkCourse = $link->getCourse();
        if ($linkCourse instanceof Course && $linkCourse->isHidden()) {
            return false;
        }

        $linkUser = $link->getUser();
        if ($linkUser instanceof User && $linkUser->getId() === $user->getId()) {
            return true;
        }

        if (!$linkCourse instanceof Course) {
            return false;
        }

        // Only the teachers and coaches take part in a Closed course.
        if (Course::CLOSED === $linkCourse->getVisibility()) {
            return $this->isTeacherOrCoachOfLink($link, $linkCourse, $user);
        }

        $linkSession = $link->getSession();
        if ($linkSession instanceof Session) {
            return $linkSession->hasUserAsGeneralCoach($user)
                || $linkSession->hasCourseCoachInCourse($user, $linkCourse)
                || $linkSession->hasUserInCourse($user, $linkCourse, Session::STUDENT);
        }

        return $linkCourse->hasUserAsTeacher($user)
            || $linkCourse->hasSubscriptionByUser($user)
            || $this->isSubscribedToCourseThroughSession($user, $linkCourse);
    }

    /**
     * The coaches of the sessions of the course read its base content too, as every session shares it,
     * while their session is open to them.
     */
    private function isTeacherOrCoachOfLink(ResourceLink $link, Course $course, User $user): bool
    {
        $session = $link->getSession();
        if ($session instanceof Session) {
            return $session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course);
        }

        if ($course->hasUserAsTeacher($user)) {
            return true;
        }

        $subscriptions = $this->entityManager
            ->getRepository(SessionRelCourseRelUser::class)
            ->findBy(['user' => $user, 'course' => $course, 'status' => Session::COURSE_COACH])
        ;
        foreach ($subscriptions as $subscription) {
            if ($this->isSessionOpenTo($subscription->getSession(), $user)) {
                return true;
            }
        }

        foreach ($user->getSessionsAsGeneralCoach() as $coachedSession) {
            if ($coachedSession->hasCourse($course) && $this->isSessionOpenTo($coachedSession, $user)) {
                return true;
            }
        }

        return false;
    }

    private function isSessionOpenTo(Session $session, User $user): bool
    {
        return !\in_array(
            $this->sessionVisibility->getSessionVisibility($session, $user),
            [Session::INVISIBLE, Session::LIST_ONLY],
            true
        );
    }

    /**
     * The teachers and tutors of the course the submission was sent in, and the general and
     * course coaches of its session, looked up on the submission's own links.
     */
    private function correctsSubmission(CStudentPublication $submission, User $user): bool
    {
        foreach ($submission->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            $course = $link->getCourse();
            if (!$course instanceof Course) {
                continue;
            }

            if ($course->hasUserAsTeacher($user) || true === $course->getSubscriptionByUser($user)?->isTutor()) {
                return true;
            }

            $session = $link->getSession();
            if ($session instanceof Session
                && ($session->hasCourseCoachInCourse($user, $course) || $session->hasUserAsGeneralCoach($user))
            ) {
                return true;
            }
        }

        return false;
    }

    private function canViewOwnStudentPublicationRelatedResource(ResourceNode $resourceNode, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof UserInterface) {
            return false;
        }

        $resourceTypeTitle = $resourceNode->getResourceType()->getTitle();

        if ('student_publications' === $resourceTypeTitle) {
            $publication = $this->entityManager
                ->getRepository(CStudentPublication::class)
                ->findOneBy(['resourceNode' => $resourceNode])
            ;

            if ($publication instanceof CStudentPublication) {
                return $publication->getUser()->getUserIdentifier() === $user->getUserIdentifier();
            }

            return false;
        }

        if ('student_publications_comments' === $resourceTypeTitle) {
            $comment = $this->entityManager
                ->getRepository(CStudentPublicationComment::class)
                ->findOneBy(['resourceNode' => $resourceNode])
            ;

            if ($comment instanceof CStudentPublicationComment) {
                return $comment->getPublication()->getUser()->getUserIdentifier() === $user->getUserIdentifier();
            }

            return false;
        }

        if ('student_publications_corrections' === $resourceTypeTitle) {
            $parentNode = $resourceNode->getParent();
            if (!$parentNode instanceof ResourceNode) {
                return false;
            }

            $publication = $this->entityManager
                ->getRepository(CStudentPublication::class)
                ->findOneBy(['resourceNode' => $parentNode])
            ;

            if ($publication instanceof CStudentPublication) {
                return $publication->getUser()->getUserIdentifier() === $user->getUserIdentifier();
            }

            return false;
        }

        return false;
    }

    /**
     * A link inside a group opens its resource to learners only when they may use that group's tool.
     */
    private function isGroupToolOfLinkOpenTo(ResourceLink $link, ResourceNode $resourceNode, ?User $user): bool
    {
        $group = $link->getGroup();
        if (!$group instanceof CGroup || null !== $link->getUser()) {
            return true;
        }

        // As in GroupVoter, the teachers and coaches of the course use every tool of its groups.
        if ($user instanceof User && $this->teachesCourseOfLink($link, $user)) {
            return true;
        }

        $tool = CourseGroupTool::tryFrom($resourceNode->getResourceType()->getTool()->getTitle());

        return $this->groupToolAccess->isToolOpenTo($user, $group, $tool);
    }

    /**
     * Whether the user is a teacher of the link's course, or a coach of the link's session. A link
     * of the base course is shared with every session, so the coaches of all of them count.
     */
    private function teachesCourseOfLink(ResourceLink $link, User $user): bool
    {
        $course = $link->getCourse();
        if (!$course instanceof Course) {
            return false;
        }

        if ($course->hasUserAsTeacher($user)) {
            return true;
        }

        $session = $link->getSession();
        if ($session instanceof Session) {
            return $session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course);
        }

        $coached = $this->entityManager
            ->getRepository(SessionRelCourseRelUser::class)
            ->count(['user' => $user, 'course' => $course, 'status' => Session::COURSE_COACH])
        ;
        if ($coached > 0) {
            return true;
        }

        foreach ($user->getSessionsAsGeneralCoach() as $coachedSession) {
            if ($coachedSession->hasCourse($course)) {
                return true;
            }
        }

        return false;
    }

    private function belongsToResourceCourseAndGroup(ResourceNode $resourceNode, User $user, bool $publishedOnly = false): bool
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
            if ($publishedOnly && !$link->isPublished()) {
                continue;
            }

            if ($this->belongsToLink($link, $user)
                && $this->isGroupToolOfLinkOpenTo($link, $resourceNode, $user)
            ) {
                return true;
            }
        }

        return false;
    }
}
