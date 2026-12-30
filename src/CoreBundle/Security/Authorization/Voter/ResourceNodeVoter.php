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
use Chamilo\CoreBundle\Helpers\AssignmentCommentVisibilityHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseFromRequestHelper;
use Chamilo\CoreBundle\Helpers\CourseGroupToolAccessHelper;
use Chamilo\CoreBundle\Helpers\PageHelper;
use Chamilo\CoreBundle\Helpers\ResourceAclHelper;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CoreBundle\Security\CourseStudentAccessChecker;
use Chamilo\CoreBundle\Security\CourseToolAccess\CourseToolAccessPolicy;
use Chamilo\CoreBundle\Security\ResourceAccessResolver;
use Chamilo\CoreBundle\Service\Assignment\AssignmentGroupCategoryResolver;
use Chamilo\CoreBundle\Service\Assignment\MobileAssignmentSubmissionAccess;
use Chamilo\CoreBundle\Service\Document\DocumentRecycleAccess;
use Chamilo\CoreBundle\Service\Forum\ForumGroupAccess;
use Chamilo\CoreBundle\Service\Forum\ForumPostVisibility;
use Chamilo\CoreBundle\Service\Forum\ForumReplyVisibility;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathAccessChecker;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentComment;
use Chamilo\CourseBundle\Entity\CAssignmentRelDocument;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use ChamiloSession;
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
        private readonly AssignmentGroupCategoryResolver $assignmentGroupCategoryResolver,
        private readonly CourseStudentAccessChecker $studentAccessChecker,
        private readonly ResourceAccessResolver $resourceAccessResolver,
        private readonly ForumReplyVisibility $forumReplyVisibility,
        private readonly ForumGroupAccess $forumGroupAccess,
        private readonly ForumPostVisibility $forumPostVisibility,
        private readonly CourseToolAccessPolicy $toolAccessPolicy,
        private readonly LearningPathAccessChecker $learningPathAccessChecker,
        private readonly CourseGroupToolAccessHelper $groupToolAccess,
        private readonly CidReqHelper $cidReqHelper,
        private readonly MobileAssignmentSubmissionAccess $mobileAssignmentSubmissionAccess,
        private readonly DocumentRecycleAccess $documentRecycleAccess,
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

        $isAdmin = $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']);

        $deletedDocument = $this->documentRecycleAccess->decide($resourceNode, $token->getUser());
        if (DocumentRecycleAccess::DENY === $deletedDocument) {
            return false;
        }
        if (DocumentRecycleAccess::ALLOW === $deletedDocument) {
            return true;
        }

        if (!$isAdmin && !$this->toolAccessPolicy->canAccessNode($resourceNode, $token->getUser() instanceof User ? $token->getUser() : null)) {
            return false;
        }

        if (!$isAdmin && !$this->forumGroupAccess->canAccessNode($resourceNode, $token->getUser() instanceof User ? $token->getUser() : null)) {
            return false;
        }

        if (!$isAdmin && !$this->forumPostVisibility->canAccessNode($resourceNode, $token->getUser() instanceof User ? $token->getUser() : null)) {
            return false;
        }

        // Do not let the generic resource routes expose answers hidden by the forum setting.
        // Run before the public-file shortcuts, and keep every existing ACL check afterwards.
        if (\in_array($attribute, [self::VIEW, self::EXPORT], true)
            && !$isAdmin
            && !$this->forumReplyVisibility->canReadNode($resourceNode, $token->getUser() instanceof User ? $token->getUser() : null)
        ) {
            return false;
        }

        if (\in_array($attribute, [self::EDIT, self::DELETE, self::CREATE], true)
            && !$isAdmin
            && !$this->forumReplyVisibility->canMutateQuestionAnswerNode($resourceNode, $token->getUser() instanceof User ? $token->getUser() : null)
        ) {
            return false;
        }

        // Illustrations are always visible, nothing to check. Changing them follows the rules below.
        if (self::VIEW === $attribute && 'illustrations' === $resourceTypeName) {
            return true;
        }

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

        if ($token->getUser() instanceof User
            && $this->isSuspendedCourseResource($resourceNode, $token->getUser())
        ) {
            return false;
        }

        // A teacher-only comment (and its attached file) is out of reach of everyone but the
        // teachers, tutors and coaches of its submission, whatever the links below would grant.
        if ('assignments_comments' === $resourceTypeName && !$this->canSeeAssignmentComment($resourceNode, $token)) {
            return false;
        }

        if (self::VIEW === $attribute && $this->canViewOwnAssignmentRelatedResource($resourceNode, $token)) {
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
        // reviewed, locked session) -- the same rule CAssignmentDeleteProcessor applies on the
        // CAssignment entity's own Delete operation. Must run before the creator shortcut, and
        // only for an actual submission file: a student is never the creator of the assignment
        // folder itself.
        if (\in_array($attribute, [self::EDIT, self::DELETE], true)
            && 'assignments' === $resourceTypeName
            && $user instanceof User
        ) {
            $submission = $this->entityManager->getRepository(CAssignment::class)->findOneBy(['resourceNode' => $resourceNode]);

            if ($submission instanceof CAssignment
                && 'file' === $submission->getFiletype()
                && !$this->resourceAccessResolver->teachesResourceCourse($resourceNode, $user)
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

        if (self::VIEW === $attribute && 'assignments' === $resourceTypeTitle && $user instanceof User) {
            $publication = $this->entityManager
                ->getRepository(CAssignment::class)
                ->findOneBy(['resourceNode' => $resourceNode])
            ;

            if ($publication instanceof CAssignment && 'folder' === $publication->getFiletype()) {
                return $this->canViewAssignment($publication, $resourceNode, $user);
            }
        }

        if (
            \in_array($resourceTypeTitle, [
                'assignments',
                'assignments_corrections',
                'assignments_comments',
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

                return $this->resourceAccessResolver->teachesResourceCourse($resourceNode, $user)
                    || $this->belongsToResourceCourseAndGroup($resourceNode, $user);
            }

            // Everything else changes the submission, which its author (cleared above) and
            // the teachers of its course may do — never a fellow student of that course.
            return $this->resourceAccessResolver->teachesResourceCourse($resourceNode, $user);
        }

        // A document attached to an assignment is readable by whoever can view that assignment.
        if (self::VIEW === $attribute && 'files' === $resourceNode->getResourceType()->getTitle()) {
            $document = $this->entityManager
                ->getRepository(CDocument::class)
                ->findOneBy(['resourceNode' => $resourceNode])
            ;

            if ($document) {
                $relations = $this->entityManager
                    ->getRepository(CAssignmentRelDocument::class)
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
            // A request without a course opens the file in the session of its link. With a course and
            // no session, the request is in the base course, which never reaches a session's files.
            if (0 === $courseId && $firstLink->getCourse() instanceof Course) {
                $courseId = (int) $firstLink->getCourse()->getId();

                if (0 === $sessionId && $firstLink->getSession() instanceof Session) {
                    $sessionId = (int) $firstLink->getSession()->getId();
                }
            }
            if (0 === $groupId && $firstLink->getGroup() instanceof CGroup) {
                $groupId = (int) $firstLink->getGroup()->getIid();
            }
            if (self::VIEW === $attribute && $this->resourceAccessResolver->isOpenToVisitors($firstLink)) {
                return true;
            }
        }

        $linkFound = 0;
        $link = null;

        foreach ($links as $link) {
            // A link to a class only records a subscription: it never grants access by itself.
            if (null !== $link->getUserGroup()) {
                continue;
            }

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
            && $this->resourceAccessResolver->mayReadPublishedLink($link, $user instanceof User ? $user : null)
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
     * Avoid public-resource fallbacks bypassing a direct-course suspension.
     * A resource shared with another accessible course or a valid session stays available.
     */
    private function isSuspendedCourseResource(ResourceNode $resourceNode, User $user): bool
    {
        if (!$this->studentAccessChecker->isEnabled()) {
            return false;
        }

        $foundCourseLink = false;
        $sessionId = $this->requestStack->getCurrentRequest()?->query->getInt('sid', 0) ?? 0;
        $session = $sessionId > 0
            ? $this->entityManager->getRepository(Session::class)->find($sessionId)
            : null;

        foreach ($resourceNode->getResourceLinks() as $link) {
            $course = $link->getCourse();
            if (!$course instanceof Course) {
                return false;
            }

            // Only the admins enter a hidden course.
            if ($course->isHidden()) {
                continue;
            }

            $foundCourseLink = true;
            if (!$this->studentAccessChecker->isDisabled($user, $course, $session)) {
                return false;
            }
        }

        return $foundCourseLink;
    }

    /**
     * Whether the user takes part in one of the courses the resource is linked to,
     * as a real subscription rather than as a visitor of an open course.
     */
    private function canViewSharedGroupAssignment(CAssignment $publication, User $user): bool
    {
        $resourceNode = $publication->getResourceNode();
        if (null === $resourceNode) {
            return false;
        }

        // Course/session teachers keep managing the single shared assignment from
        // the normal Assignment tool (gid=0).
        if ($this->resourceAccessResolver->teachesResourceCourse($resourceNode, $user)) {
            return true;
        }

        if (!$this->resourceAccessResolver->belongsToResourceCourse($resourceNode, $user)) {
            return false;
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || !$request->hasSession()) {
            return false;
        }

        $requestSession = $request->getSession();
        $groupId = (int) $requestSession->get('gid', 0);
        $group = $requestSession->get('group');
        if (!$group instanceof CGroup || $groupId <= 0 || (int) $group->getIid() !== $groupId) {
            return false;
        }

        $course = $requestSession->get('course');
        if (!$course instanceof Course) {
            return false;
        }

        $session = $requestSession->get('session');
        $session = $session instanceof Session ? $session : null;
        if (!$this->assignmentGroupCategoryResolver->assignmentAppliesToGroup(
            $publication->getGroupCategoryWorkId(),
            $group,
            $course,
            $session,
        )) {
            return false;
        }

        if (!$group->hasMember($user) && !$group->hasTutor($user)) {
            return false;
        }

        foreach ($resourceNode->getResourceLinks() as $link) {
            if ($link->getCourse()?->getId() !== $course->getId()) {
                continue;
            }

            if ($session instanceof Session) {
                if ($link->getSession()?->getId() === $session->getId()) {
                    return true;
                }

                continue;
            }

            if (null === $link->getSession()) {
                return true;
            }
        }

        return false;
    }

    private function canSeeAssignmentComment(ResourceNode $resourceNode, TokenInterface $token): bool
    {
        $comment = $this->entityManager
            ->getRepository(CAssignmentComment::class)
            ->findOneBy(['resourceNode' => $resourceNode])
        ;

        if (!$comment instanceof CAssignmentComment || !$comment->isTeacherOnly()) {
            return true;
        }

        $user = $token->getUser();

        return AssignmentCommentVisibilityHelper::canSeeComment($comment, $user instanceof User ? $user : null);
    }

    /**
     * The learner submission an assignment node, its correction or its comment belongs
     * to; null for an assignment.
     */
    private function findStudentSubmission(ResourceNode $resourceNode, string $resourceTypeTitle): ?CAssignment
    {
        $publicationRepo = $this->entityManager->getRepository(CAssignment::class);
        $publication = match ($resourceTypeTitle) {
            'assignments' => $publicationRepo->findOneBy(['resourceNode' => $resourceNode]),
            'assignments_corrections' => null !== $resourceNode->getParent()
                ? $publicationRepo->findOneBy(['resourceNode' => $resourceNode->getParent()])
                : null,
            'assignments_comments' => $this->entityManager
                ->getRepository(CAssignmentComment::class)
                ->findOneBy(['resourceNode' => $resourceNode])
                ?->getPublication(),
            default => null,
        };

        if ($publication instanceof CAssignment && 'file' === $publication->getFiletype()) {
            return $publication;
        }

        return null;
    }

    /**
     * A link inside a group opens its resource to learners only when they may use that group's tool,
     * and to the coaches of its course in the session of the request, as GroupVoter does.
     */
    private function isGroupToolOfLinkOpenTo(ResourceLink $link, ResourceNode $resourceNode, ?User $user): bool
    {
        $group = $link->getGroup();
        if (!$group instanceof CGroup || null !== $link->getUser()) {
            return true;
        }

        $tool = CourseGroupTool::tryFrom($resourceNode->getResourceType()->getTool()->getTitle());
        if ($this->groupToolAccess->isToolOpenTo($user, $group, $tool)) {
            return true;
        }

        return $user instanceof User
            && $this->isCoachOfLinkInRequestSession($link, $user);
    }

    /**
     * The link has to be in the base course or in the session of the request.
     */
    private function isCoachOfLinkInRequestSession(ResourceLink $link, User $user): bool
    {
        $course = $link->getCourse();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        if (!$course instanceof Course || !$session instanceof Session) {
            return false;
        }

        $linkSession = $link->getSession();
        if (null !== $linkSession && $linkSession->getId() !== $session->getId()) {
            return false;
        }

        return $this->groupToolAccess->isCoachInSession($user, $course, $session);
    }

    /**
     * A hidden assignment is only for the teachers of its course and the coaches of the session of the request.
     */
    private function canViewAssignment(CAssignment $assignment, ResourceNode $resourceNode, User $user): bool
    {
        if ($this->resourceAccessResolver->teachesResourceCourse($resourceNode, $user)) {
            return true;
        }

        $isPublished = false;
        foreach ($resourceNode->getResourceLinks() as $link) {
            if ($this->isCoachOfLinkInRequestSession($link, $user)) {
                return true;
            }

            $isPublished = $isPublished || $link->isPublished();
        }

        if (!$isPublished) {
            return false;
        }

        // A shared group assignment keeps one course/session link without a group, and is exposed to a learner only
        // inside one of the groups of its category. The rule below would open it to every learner of the course.
        if (0 !== $assignment->getGroupCategoryWorkId()) {
            return $this->canViewSharedGroupAssignment($assignment, $user);
        }

        return $this->belongsToResourceCourseAndGroup($resourceNode, $user, true);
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
    private function canViewOthersSubmission(CAssignment $submission, User $user): bool
    {
        if (AssignmentCommentVisibilityHelper::canSeeTeacherOnlyComments($submission, $user)) {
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

    private function canViewOwnAssignmentRelatedResource(ResourceNode $resourceNode, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof UserInterface) {
            return false;
        }

        $resourceTypeTitle = $resourceNode->getResourceType()->getTitle();

        if ('assignments' === $resourceTypeTitle) {
            $publication = $this->entityManager
                ->getRepository(CAssignment::class)
                ->findOneBy(['resourceNode' => $resourceNode])
            ;

            if ($publication instanceof CAssignment) {
                return $publication->getUser()->getUserIdentifier() === $user->getUserIdentifier();
            }

            return false;
        }

        if ('assignments_comments' === $resourceTypeTitle) {
            $comment = $this->entityManager
                ->getRepository(CAssignmentComment::class)
                ->findOneBy(['resourceNode' => $resourceNode])
            ;

            if ($comment instanceof CAssignmentComment) {
                return $comment->getPublication()->getUser()->getUserIdentifier() === $user->getUserIdentifier();
            }

            return false;
        }

        if ('assignments_corrections' === $resourceTypeTitle) {
            $parentNode = $resourceNode->getParent();
            if (!$parentNode instanceof ResourceNode) {
                return false;
            }

            $publication = $this->entityManager
                ->getRepository(CAssignment::class)
                ->findOneBy(['resourceNode' => $parentNode])
            ;

            if ($publication instanceof CAssignment) {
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
            'document', 'video', 'readout_text', 'final_item', CLpItem::TYPE_MANUAL_VALIDATION => CDocument::class,
            'quiz' => CQuiz::class,
            'link' => CLink::class,
            'assignment', 'assignments' => CAssignment::class,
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
