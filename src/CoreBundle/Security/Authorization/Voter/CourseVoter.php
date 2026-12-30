<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Exception\NotAllowedException;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\CourseFromRequestHelper;
use Chamilo\CoreBundle\Security\CourseStudentAccessChecker;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use const FILTER_VALIDATE_BOOLEAN;

/**
 * @extends Voter<'VIEW'|'EDIT'|'DELETE'|'COPY_CONTENT'|'USE_AS_TEMPLATE', Course>
 */
class CourseVoter extends Voter
{
    public const string VIEW = 'VIEW';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';

    /**
     * Copy the whole content of the course, unpublished items included, into another course.
     */
    public const string COPY_CONTENT = 'COPY_CONTENT';

    /**
     * Pick the course as the template of a new course (COPY_CONTENT, or a course of the model category).
     */
    public const string USE_AS_TEMPLATE = 'USE_AS_TEMPLATE';

    private RequestStack $requestStack;
    private EntityManagerInterface $entityManager;

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly TranslatorInterface $translator,
        private readonly SettingsManager $settingsManager,
        private readonly CourseStudentAccessChecker $studentAccessChecker,
        private readonly CourseFromRequestHelper $courseFromRequestHelper,
        RequestStack $requestStack,
        EntityManagerInterface $entityManager,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScopeHelper,
    ) {
        $this->requestStack = $requestStack;
        $this->entityManager = $entityManager;
    }

    protected function supports(string $attribute, $subject): bool
    {
        $options = [
            self::VIEW,
            self::EDIT,
            self::DELETE,
            self::COPY_CONTENT,
            self::USE_AS_TEMPLATE,
        ];

        // if the attribute isn't one we support, return false
        if (!\in_array($attribute, $options, true)) {
            return false;
        }

        // only vote on Post objects inside this voter
        return $subject instanceof Course;
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        // Before the admin shortcut: only a global admin copies content from another access URL.
        if (self::COPY_CONTENT === $attribute || self::USE_AS_TEMPLATE === $attribute) {
            return $this->canCopyContent($attribute, $subject, $token);
        }

        /** @var Course $course */
        $course = $subject;

        // Before the admin shortcut: an admin of one access URL does not manage the courses of another.
        if (!$this->isInAccessUrlScope($course, $token)) {
            return false;
        }

        // Admins have access to everything.
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        $request = $this->requestStack->getCurrentRequest();

        // Read like CidReqListener does: the SCORM content route carries the session in its path
        // (/learning-path/scorm/{cid}/{sid}/...), and a learner enrolled only through the session
        // was refused the course when only the query string was read.
        $sessionId = null !== $request ? $this->courseFromRequestHelper->getSessionId($request) : null;
        $session = null;

        if (!empty($sessionId)) {
            /** @var Session|null $session */
            $session = $this->entityManager->getRepository(Session::class)->find($sessionId);
        }

        switch ($attribute) {
            case self::VIEW:
                if ($user instanceof User && $this->studentAccessChecker->isDisabled($user, $course, $session)) {
                    return false;
                }

                // Course is hidden, so it is not visible for anyone except admins.
                if ($course->isHidden()) {
                    return false;
                }

                // Course::CLOSED is only accessible to the teachers.
                if (Course::CLOSED === $course->getVisibility()) {
                    if (!$user instanceof User) {
                        return false;
                    }

                    return $course->hasUserAsTeacher($user)
                        || (null !== $session && (
                            ($session->hasUserAsGeneralCoach($user) && $session->hasCourse($course))
                            || $session->hasCourseCoachInCourse($user, $course)
                        ));
                }

                // Course::OPEN_WORLD
                if ($course->isPublic()) {
                    if ($user instanceof User
                        && $this->isStudent($user, $course, $session)
                        && $this->isCourseLockedForUser($user, $course, $session?->getId() ?? 0)
                    ) {
                        throw new NotAllowedException($this->translator->trans('This course is locked. You must complete the prerequisite(s) first.'), 'warning', 403);
                    }

                    return true;
                }

                if (!$user instanceof UserInterface) {
                    return false;
                }

                // Course::OPEN_PLATFORM
                if (Course::OPEN_PLATFORM === $course->getVisibility()
                    && false === $this->isOpenCourseAccessBlockedForRegisteredUsers()
                ) {
                    if ($user instanceof User
                        && $this->isStudent($user, $course, $session)
                        && $this->isCourseLockedForUser($user, $course, $session?->getId() ?? 0)
                    ) {
                        throw new NotAllowedException($this->translator->trans('This course is locked. You must complete the prerequisite(s) first.'), 'warning', 403);
                    }

                    return true;
                }

                // Session-based access.
                if (null !== $session && $user instanceof User) {
                    if ((($session->hasUserAsGeneralCoach($user) || $session->hasUserAsHrManager($user)) && $session->hasCourse($course))
                        || $session->hasCourseCoachInCourse($user, $course)
                    ) {
                        return true;
                    }

                    if ($session->hasUserInCourse($user, $course, Session::STUDENT)) {
                        if ($this->isCourseLockedForUser($user, $course, $session->getId())) {
                            throw new NotAllowedException($this->translator->trans('This course is locked. You must complete the prerequisite(s) first.'), 'warning', 403);
                        }

                        return true;
                    }
                }

                // Course::REGISTERED
                if ($user instanceof User && $course->hasSubscriptionByUser($user)) {
                    if ($this->isCourseLockedForUser($user, $course)) {
                        throw new NotAllowedException($this->translator->trans('This course is locked. You must complete the prerequisite(s) first.'), 'warning', 403);
                    }

                    return true;
                }

                return false;

            case self::EDIT:
            case self::DELETE:
                return $user instanceof User && $course->hasUserAsTeacher($user);
        }

        return false;
    }

    private function canCopyContent(string $attribute, Course $course, TokenInterface $token): bool
    {
        if ($this->accessDecisionManager->decide($token, ['ROLE_GLOBAL_ADMIN'])) {
            return true;
        }

        $accessUrl = $this->accessUrlHelper->getCurrent();
        if (null === $accessUrl || !$this->belongsToAccessUrl($course, $accessUrl)) {
            return false;
        }

        $user = $token->getUser();
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])
            || ($user instanceof User && $course->hasUserAsTeacher($user))
        ) {
            return true;
        }

        return self::USE_AS_TEMPLATE === $attribute
            && $user instanceof User
            && $this->isModelCourse($course);
    }

    /**
     * The courses of the category set in course.course_category_code_to_use_as_model are templates for
     * everybody who creates a course, unless they are closed or hidden (as in the legacy course picker).
     */
    private function isModelCourse(Course $course): bool
    {
        $modelCategoryCode = trim((string) $this->settingsManager->getSetting('course.course_category_code_to_use_as_model', true));
        if ('' === $modelCategoryCode
            || \in_array($course->getVisibility(), [Course::CLOSED, Course::HIDDEN], true)
        ) {
            return false;
        }

        return $course->getCategories()->exists(
            static fn (int|string $key, CourseCategory $category): bool => $modelCategoryCode === $category->getCode()
        );
    }

    /**
     * With several access URLs, a course is reached only from the URLs it is assigned to. A global
     * admin reaches the courses of their own URL and of its children, from any of them.
     */
    private function isInAccessUrlScope(Course $course, TokenInterface $token): bool
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        $user = $token->getUser();
        if ($user instanceof User && $this->accessDecisionManager->decide($token, ['ROLE_GLOBAL_ADMIN'])) {
            return $this->accessUrlScopeHelper->isCourseManaged($user, (int) $course->getId());
        }

        $accessUrl = $this->accessUrlHelper->getCurrent();

        return null !== $accessUrl && $this->belongsToAccessUrl($course, $accessUrl);
    }

    private function belongsToAccessUrl(Course $course, AccessUrl $accessUrl): bool
    {
        foreach ($course->getUrls() as $relation) {
            if ($relation->getUrl()?->getId() === $accessUrl->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether registered users must be subscribed before accessing
     * OPEN_PLATFORM course contents.
     */
    private function isOpenCourseAccessBlockedForRegisteredUsers(): bool
    {
        return filter_var(
            $this->settingsManager->getSetting('course.block_registered_users_access_to_open_course_contents', true),
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    /**
     * Checks whether the given course is locked for the user
     * due to unmet prerequisite sequences.
     */
    private function isCourseLockedForUser(User $user, Course $course, int $sessionId = 0): bool
    {
        $sequenceRepo = $this->entityManager->getRepository(SequenceResource::class);

        $sequences = $sequenceRepo->getRequirements(
            $course->getId(),
            SequenceResource::COURSE_TYPE
        );

        if (empty($sequences)) {
            return false;
        }

        $statusList = $sequenceRepo->checkRequirementsForUser(
            $sequences,
            SequenceResource::COURSE_TYPE,
            $user->getId()
        );

        return !$sequenceRepo->checkSequenceAreCompleted($statusList);
    }

    private function isStudent(User $user, Course $course, ?Session $session): bool
    {
        if ($session) {
            return $session->hasUserInCourse($user, $course, Session::STUDENT);
        }

        return $course->hasUserAsStudent($user);
    }
}
