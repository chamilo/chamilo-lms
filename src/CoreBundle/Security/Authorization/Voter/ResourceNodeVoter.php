<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AttemptFeedback;
use Chamilo\CoreBundle\Entity\AttemptFile;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceRight;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Helpers\CourseFromRequestHelper;
use Chamilo\CoreBundle\Helpers\PageHelper;
use Chamilo\CoreBundle\Helpers\ResourceAclHelper;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CoreBundle\Security\CourseGroupToolAccess;
use Chamilo\CoreBundle\Security\ResourceAccessResolver;
use Chamilo\CoreBundle\Service\Assignment\MobileAssignmentSubmissionAccess;
use Chamilo\CoreBundle\Service\Forum\ForumGroupAccess;
use Chamilo\CoreBundle\Service\Forum\ForumPostVisibility;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathAccessChecker;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CStudentPublicationComment;
use Chamilo\CourseBundle\Entity\CStudentPublicationRelDocument;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use ChamiloSession;
use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends Voter<'CREATE'|'VIEW'|'EDIT'|'DELETE'|'EXPORT', ResourceNode>
 */
class ResourceNodeVoter extends Voter
{
    public const string VIEW = 'VIEW';
    public const string CREATE = 'CREATE';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';
    public const string EXPORT = 'EXPORT';
    public const string ROLE_CURRENT_COURSE_TEACHER = 'ROLE_CURRENT_COURSE_TEACHER';
    public const string ROLE_CURRENT_COURSE_STUDENT = 'ROLE_CURRENT_COURSE_STUDENT';
    public const string ROLE_CURRENT_COURSE_GROUP_TEACHER = 'ROLE_CURRENT_COURSE_GROUP_TEACHER';
    public const string ROLE_CURRENT_COURSE_GROUP_STUDENT = 'ROLE_CURRENT_COURSE_GROUP_STUDENT';
    public const string ROLE_CURRENT_COURSE_SESSION_TEACHER = 'ROLE_CURRENT_COURSE_SESSION_TEACHER';
    public const string ROLE_CURRENT_COURSE_SESSION_STUDENT = 'ROLE_CURRENT_COURSE_SESSION_STUDENT';

    public function __construct(
        private Security $security,
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private RequestStack $requestStack,
        private SettingsManager $settingsManager,
        private EntityManagerInterface $entityManager,
        private PageHelper $pageHelper,
        private readonly ResourceAclHelper $resourceAclHelper,
        private readonly CourseFromRequestHelper $courseFromRequest,
        private readonly CLpItemRepository $lpItemRepository,
        private readonly ResourceAccessResolver $resourceAccessResolver,
        private readonly LearningPathAccessChecker $learningPathAccessChecker,
        private readonly CourseGroupToolAccess $groupToolAccess,
        private readonly ForumGroupAccess $forumGroupAccess,
        private readonly ForumPostVisibility $forumPostVisibility,
        private readonly MobileAssignmentSubmissionAccess $mobileAssignmentSubmissionAccess,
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

    // Context roles (ROLE_CURRENT_COURSE_*) live in User::$temporaryRoles and appear in
    // $user->getRoles(), but Symfony's AbstractToken::getRoleNames() only returns roles
    // fixed at token-creation time. isGranted() therefore misses them.
    private function hasContextRole(string $role): bool
    {
        return \in_array($role, $this->security->getUser()?->getRoles() ?? [], true);
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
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

        $isAdmin = $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']);

        // A course's own node follows the CourseVoter rules for the course it belongs to.
        if ('courses' === $resourceTypeName && !$isAdmin) {
            return $this->canAccessCourseNode($attribute, $resourceNode, $token);
        }

        // Checking admin role.
        if ($isAdmin) {
            return true;
        }

        if ('files' === $resourceTypeName && $this->isDeletedFile($resourceNode)) {
            return false;
        }

        if (!$this->forumGroupAccess->canAccessNode($resourceNode, $token->getUser() instanceof User ? $token->getUser() : null)) {
            return false;
        }

        if (!$this->forumPostVisibility->canAccessNode($resourceNode, $token->getUser() instanceof User ? $token->getUser() : null)) {
            return false;
        }

        if (self::VIEW === $attribute && $this->canViewOwnStudentPublicationRelatedResource($resourceNode, $token)) {
            return true;
        }

        // Special case: allow file assets that are embedded inside a visible system announcement.
        if (self::VIEW === $attribute && $this->isAnnouncementFileVisibleForCurrentRequest($resourceNode, $token)) {
            return true;
        }

        if (self::VIEW === $attribute && $this->canViewExerciseAttemptFile($resourceNode, $token)) {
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
                            if ($this->accessDecisionManager->decide($token, ['VIEW'], $quiz)) {
                                return true;
                            }
                        }
                    }
                }

                // no break
            case self::EDIT:
                break;
        }

        $user = $token->getUser();

        // A submission's own creator (the student) is also its ResourceNode's creator, so the
        // shortcut below would otherwise let them EDIT/DELETE it directly through the generic
        // ResourceNode operations, bypassing every student-only rule
        // MobileAssignmentSubmissionAccess::capabilities() enforces (course setting, already
        // reviewed, locked session) -- the same rule CStudentPublicationDeleteProcessor applies on the
        // publication's own Delete operation. Must run before the creator shortcut, and
        // only for an actual submission file: a student is never the creator of the assignment
        // folder itself.
        if (\in_array($attribute, [self::EDIT, self::DELETE], true)
            && 'student_publications' === $resourceNode->getResourceType()?->getTitle()
            && $user instanceof User
        ) {
            $submission = $this->entityManager->getRepository(CStudentPublication::class)->findOneBy(['resourceNode' => $resourceNode]);

            if ($submission instanceof CStudentPublication
                && 'file' === $submission->getFiletype()
                && !$this->teachesResourceCourse($resourceNode, $user)
            ) {
                $resourceLink = $submission->getFirstResourceLink();
                $course = $resourceLink?->getCourse();
                if (null === $course) {
                    return false;
                }

                $capabilities = $this->mobileAssignmentSubmissionAccess->capabilities(
                    $submission,
                    $user,
                    $course,
                    $resourceLink->getSession(),
                );

                return self::DELETE === $attribute ? $capabilities['canDelete'] : $capabilities['canEdit'];
            }
        }

        // The learner creates the files of their attempt, but only the exercise tool may change or remove them.
        if (\in_array($attribute, [self::EDIT, self::DELETE], true) && 'attempt_file' === $resourceTypeName) {
            return false;
        }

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

                    if (null !== $publicationNode && $this->accessDecisionManager->decide($token, [self::VIEW], $publicationNode)) {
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
        $lpId = 0;
        $lpItemId = 0;

        if (null !== $request) {
            // Context from the request URL (cid/sid/gid or their 1.11.x forms).
            // A course referenced by code returns null here and flows through the
            // session fallback below, already resolved by CidReqListener.
            $courseId = $this->courseFromRequest->getCourseId($request) ?? 0;
            $sessionId = $this->courseFromRequest->getSessionId($request) ?? 0;
            $groupId = $this->courseFromRequest->getGroupId($request) ?? 0;

            // Learning path context from request parameters. The identifiers are
            // attacker-controlled, so the referenced item has to actually point at this
            // resource: presence alone must never unlock a hidden one. That check is
            // deferred to the only branch reading it, so it costs nothing otherwise.
            $lpId = $request->query->getInt('lp_id', 0);
            $lpItemId = $request->query->getInt('lp_item_id', 0)
                ?: $request->query->getInt('item_id', 0);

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
            // A course open to the world opens its published base-course files for
            // reading only. A draft or pending link, or one scoped to a session,
            // group or single user, stays private even in a public course.
            if (self::VIEW === $attribute
                && $firstLink->getCourse() instanceof Course
                && $firstLink->getCourse()->isPublic()
                && ResourceLink::VISIBILITY_PUBLISHED === $firstLink->getVisibility()
                && !$firstLink->getSession() instanceof Session
                && !$firstLink->getGroup() instanceof CGroup
                && null === $firstLink->getUser()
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
            if ($this->hasContextRole(self::ROLE_CURRENT_COURSE_TEACHER)) {
                $resourceRight = (new ResourceRight())
                    ->setMask($editorMask)
                    ->setRole(self::ROLE_CURRENT_COURSE_TEACHER)
                ;
                $rights[] = $resourceRight;
            }

            // If student.
            if ($learnerMayRead
                && $this->hasContextRole(self::ROLE_CURRENT_COURSE_STUDENT)
                && $this->isReadableByLearners($link, $resourceNode, $user instanceof User ? $user : null, $courseId, $sessionId, $groupId, $lpId, $lpItemId)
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
            if ($this->hasContextRole(self::ROLE_CURRENT_COURSE_GROUP_TEACHER)) {
                $resourceRight = (new ResourceRight())
                    ->setMask($editorMask)
                    ->setRole(self::ROLE_CURRENT_COURSE_GROUP_TEACHER)
                ;
                $rights[] = $resourceRight;
            }

            if ($learnerMayRead
                && $this->hasContextRole(self::ROLE_CURRENT_COURSE_GROUP_STUDENT)
                && $this->isReadableByLearners($link, $resourceNode, $user instanceof User ? $user : null, $courseId, $sessionId, $groupId, $lpId, $lpItemId)
            ) {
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

            if ($this->hasContextRole(self::ROLE_CURRENT_COURSE_SESSION_TEACHER)) {
                $resourceRight = (new ResourceRight())
                    ->setMask($linkBelongsToSession ? $editorMask : $readerMask)
                    ->setRole(self::ROLE_CURRENT_COURSE_SESSION_TEACHER)
                ;
                $rights[] = $resourceRight;
            }

            if ($learnerMayRead
                && $this->hasContextRole(self::ROLE_CURRENT_COURSE_SESSION_STUDENT)
                && $this->isReadableByLearners($link, $resourceNode, $user instanceof User ? $user : null, $courseId, $sessionId, $groupId, $lpId, $lpItemId)
            ) {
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
            && $this->mayUseDefaultReadFallback($link, $user)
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
     * Reading a course node needs VIEW on the course; changing or adding to it needs EDIT.
     * A course node without its course is admin-only.
     */
    private function canAccessCourseNode(string $attribute, ResourceNode $resourceNode, TokenInterface $token): bool
    {
        $course = $this->entityManager->getRepository(Course::class)->findOneBy(['resourceNode' => $resourceNode]);

        if (!$course instanceof Course) {
            return false;
        }

        $courseAttribute = match ($attribute) {
            self::VIEW, self::EXPORT => CourseVoter::VIEW,
            default => CourseVoter::EDIT,
        };

        return $this->accessDecisionManager->decide($token, [$courseAttribute], $course);
    }

    /**
     * Checks if the current request is viewing a document file that is embedded
     * inside a visible system announcement, delegating the heavy logic to PageHelper.
     */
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
     * The files of an exercise attempt (the learner's answer files and the teacher's recorded
     * comments) have no resource link: whoever may read the attempt may read its files.
     */
    private function canViewExerciseAttemptFile(ResourceNode $resourceNode, TokenInterface $token): bool
    {
        $entityClass = match ($resourceNode->getResourceType()?->getTitle()) {
            'attempt_feedback' => AttemptFeedback::class,
            'attempt_file' => AttemptFile::class,
            default => null,
        };

        if (null === $entityClass) {
            return false;
        }

        $attachments = $this->entityManager
            ->getRepository($entityClass)
            ->findBy(['resourceNode' => $resourceNode])
        ;

        foreach ($attachments as $attachment) {
            $attempt = $attachment->getAttempt()->getTrackEExercise();
            if ($this->accessDecisionManager->decide($token, [TrackEExerciseVoter::VIEW], $attempt)) {
                return true;
            }
        }

        return false;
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
    private function mayUseDefaultReadFallback(ResourceLink $link, ?UserInterface $user): bool
    {
        $linkCourse = $link->getCourse();
        if (!$linkCourse instanceof Course) {
            return true;
        }

        // These courses may still share the resource with another course that the user can read.
        if ($linkCourse->isHidden() || Course::CLOSED === $linkCourse->getVisibility()) {
            return $user instanceof User && $this->resourceAccessResolver->mayReadPublishedLink($link, $user);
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

        // The subscription must be to this link's course or session: a member of another course
        // the resource is shared with does not read it through this link.
        return $user instanceof User && $this->resourceAccessResolver->belongsToLink($link, $user);
    }

    /**
     * Whether the user takes part in one of the courses the resource is linked to,
     * as a real subscription rather than as a visitor of an open course.
     */
    private function belongsToResourceCourse(ResourceNode $resourceNode, User $user): bool
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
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
        $criteria = Criteria::create()->where(Criteria::expr()->eq('course', $course));
        if ($user->getSessionRelCourseRelUsers()->matching($criteria)->count() > 0) {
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
     * A link inside a group opens its resource to learners only when they may use that group's tool.
     */
    private function isGroupToolOfLinkOpenTo(ResourceLink $link, ResourceNode $resourceNode, ?User $user): bool
    {
        $group = $link->getGroup();
        if (!$group instanceof CGroup || null !== $link->getUser()) {
            return true;
        }

        $tool = CourseGroupTool::tryFrom($resourceNode->getResourceType()->getTool()->getTitle());

        return $this->groupToolAccess->isToolOpenTo($user, $group, $tool);
    }

    private function belongsToResourceCourseAndGroup(ResourceNode $resourceNode, User $user, bool $publishedOnly = false): bool
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
            if ($publishedOnly && !$link->isPublished()) {
                continue;
            }

            if ($this->resourceAccessResolver->belongsToLink($link, $user)
                && $this->isGroupToolOfLinkOpenTo($link, $resourceNode, $user)
            ) {
                return true;
            }
        }

        return false;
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
                && $this->resourceAccessResolver->belongsToLink($link, $user)
                && $this->isGroupToolOfLinkOpenTo($link, $submission->getResourceNode(), $user)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The teachers and tutors of the course the submission was sent in, and the general and
     * course coaches of its session, looked up on the submission's own links.
     */
    private function correctsSubmission(CStudentPublication $submission, User $user): bool
    {
        foreach ($submission->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            $course = $link->getCourse();
            if (!$course instanceof Course || $course->isHidden()) {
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
     * A learner reads a resource only while its link is published. Exception: when the resource
     * is being opened from an item of a learning path the learner may open, VIEW is allowed even
     * if the link is hidden in the tool.
     */
    private function isReadableByLearners(
        ResourceLink $link,
        ResourceNode $resourceNode,
        ?User $user,
        int $courseId,
        int $sessionId,
        int $groupId,
        int $lpId,
        int $lpItemId
    ): bool {
        if (ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility()) {
            return true;
        }

        $itemLpId = $this->findLearningPathOfItemForResource($resourceNode, $lpId, $lpItemId);

        return null !== $itemLpId
            && $this->isLearningPathOpenToLearner($itemLpId, $user, $courseId, $sessionId, $groupId);
    }

    /**
     * Same rule as the learning path player: the path is linked and visible in the context, open
     * to the user, within its dates, in a visible category and past its prerequisite.
     */
    private function isLearningPathOpenToLearner(int $lpId, ?User $user, int $courseId, int $sessionId, int $groupId): bool
    {
        if (null === $user || $courseId <= 0) {
            return false;
        }

        $learningPath = $this->entityManager->find(CLp::class, $lpId);
        $course = $this->entityManager->find(Course::class, $courseId);

        if (!$learningPath instanceof CLp || !$course instanceof Course) {
            return false;
        }

        $session = $sessionId > 0 ? $this->entityManager->find(Session::class, $sessionId) : null;
        $group = $groupId > 0 ? $this->entityManager->find(CGroup::class, $groupId) : null;

        // The checker reads the context link and its visibility itself; asking VIEW on the path
        // node would only re-enter this voter.
        return null === $this->learningPathAccessChecker->getLearningPathAccessDenialReason(
            $learningPath,
            $course,
            $session,
            $group,
            $user,
            checkResourcePermission: false,
        );
    }

    /**
     * Returns the learning path of the item named in the request when that item really is the
     * one holding this resource, which is what allows a student to open it while it stays hidden
     * in its own tool. The item type to entity mapping mirrors LearningPathRuntimeProvider.
     */
    private function findLearningPathOfItemForResource(ResourceNode $resourceNode, int $lpId, int $lpItemId): ?int
    {
        if ($lpItemId <= 0) {
            return null;
        }

        $resourceNodeId = $resourceNode->getId();

        if (null === $resourceNodeId) {
            return null;
        }

        $item = $this->lpItemRepository->findResourceTargetData($lpItemId);

        if (null === $item) {
            return null;
        }

        if ($lpId > 0 && $item['lpId'] !== $lpId) {
            return null;
        }

        $path = $item['path'];

        if (!ctype_digit($path)) {
            return null;
        }

        $resourceClass = match (strtolower(trim($item['itemType']))) {
            'document', 'video', 'readout_text', 'final_item' => CDocument::class,
            'quiz' => CQuiz::class,
            'link' => CLink::class,
            'student_publication', 'assignments' => CStudentPublication::class,
            'forum' => CForum::class,
            'thread' => CForumThread::class,
            'survey' => CSurvey::class,
            default => null,
        };

        if (null === $resourceClass) {
            return null;
        }

        $repository = $this->entityManager->getRepository($resourceClass);

        // Existence check only, no hydration: the node id is all this needs.
        if (!$repository instanceof ResourceRepository
            || !$repository->isAttachedToResourceNode((int) $path, $resourceNodeId)
        ) {
            return null;
        }

        return $item['lpId'];
    }
}
