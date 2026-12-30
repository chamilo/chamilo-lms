<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\SessionVisibilityHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @todo remove legacy code.
 *
 * @extends Voter<'VIEW'|'EDIT'|'DELETE', Session>
 */
class SessionVoter extends Voter
{
    public const string VIEW = 'VIEW';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly SettingsManager $settingsManager,
        private readonly SessionVisibilityHelper $sessionVisibilityHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScopeHelper,
    ) {}

    protected function supports(string $attribute, $subject): bool
    {
        $options = [
            self::VIEW,
            self::EDIT,
            self::DELETE,
        ];

        return $subject instanceof Session && \in_array($attribute, $options, true);
    }

    /**
     * Check if user has access to a session.
     *
     * {@inheritdoc}
     */
    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        /** @var User $user */
        $user = $token->getUser();

        // Make sure there is a user object (i.e. that the user is logged in)
        if (!$user instanceof UserInterface) {
            return false;
        }

        /** @var Session $session */
        $session = $subject;

        // Before the admin shortcut: an admin of one access URL does not manage the sessions of another.
        if (!$this->isInAccessUrlScope($session, $token)) {
            return false;
        }

        // Admins have access to everything.
        // Use the AccessDecisionManager (not Security::isGranted) so the nested
        // decision runs against the exact token passed to this voter, per the
        // Symfony voter docs ("Checking for Roles inside a Voter").
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        // Checks if the current course was set up
        // $session->getCurrentCourse() is set in the class CidReqListener.
        $currentCourse = $session->getCurrentCourse();

        // Course checks.
        if ($currentCourse && $currentCourse->isHidden()) {
            return false;
        }

        switch ($attribute) {
            case self::VIEW:
                // @todo improve performance.
                $userIsGeneralCoach = $session->hasUserAsGeneralCoach($user);
                if (null === $currentCourse) {
                    $userIsStudent = $session->getSessionRelCourseByUser($user, Session::STUDENT)->count() > 0;
                    $userIsCourseCoach = $session->hasCoachInCourseList($user); // The current course will be checked in CourseVoter.
                } else {
                    $userIsCourseCoach = $session->hasCourseCoachInCourse($user, $currentCourse);
                    $userIsStudent = $session->hasUserInCourse($user, $currentCourse, Session::STUDENT);
                }

                // An HR manager who follows the session reads it as a learner does.
                $userIsStudent = $userIsStudent || $session->hasUserAsHrManager($user);

                $visibilityForUser = $this->sessionVisibilityHelper->getSessionVisibility($session, $user);

                if ($userIsStudent && Session::LIST_ONLY == $visibilityForUser) {
                    return false;
                }

                return ($userIsGeneralCoach || $userIsCourseCoach || $userIsStudent)
                    && Session::INVISIBLE != $visibilityForUser;

            case self::EDIT:
            case self::DELETE:
                // canEditSession() runs the per-session ownership check (allowed())
                // so non-admin session managers/teachers are confined to the
                // sessions they actually own/coach.
                return $this->canEditSession($token, $user, $session);
        }

        return false;
    }

    /**
     * With several access URLs, a session is reached only from the URLs it is assigned to. A global
     * admin reaches the sessions of their own URL and of its children, from any of them.
     */
    private function isInAccessUrlScope(Session $session, TokenInterface $token): bool
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        $user = $token->getUser();
        if ($user instanceof User && $this->accessDecisionManager->decide($token, ['ROLE_GLOBAL_ADMIN'])) {
            return $this->accessUrlScopeHelper->isSessionManaged($user, (int) $session->getId());
        }

        $accessUrl = $this->accessUrlHelper->getCurrent();
        if (null === $accessUrl) {
            return false;
        }

        foreach ($session->getUrls() as $relation) {
            if ($relation->getUrl()?->getId() === $accessUrl->getId()) {
                return true;
            }
        }

        return false;
    }

    // Admins are already granted in voteOnAttribute(), so the methods below only
    // ever run for non-admin users. ROLE_ADMIN is therefore intentionally not
    // re-checked here.
    private function canEditSession(TokenInterface $token, User $user, Session $session): bool
    {
        if (!$this->allowToManageSessions($token)) {
            return false;
        }

        return $this->allowed($token, $user, $session);
    }

    private function allowToManageSessions(TokenInterface $token): bool
    {
        if ($this->accessDecisionManager->decide($token, ['ROLE_SESSION_MANAGER'])) {
            return true;
        }

        return $this->teachersCanCreateSessions() && $this->accessDecisionManager->decide($token, ['ROLE_TEACHER']);
    }

    private function allowed(TokenInterface $token, User $user, Session $session): bool
    {
        if ($this->accessDecisionManager->decide($token, ['ROLE_SESSION_MANAGER'])
            && 'true' !== $this->settingsManager->getSetting('session.allow_session_admins_to_manage_all_sessions', true)
            && !$session->hasUserAsSessionAdmin($user)
        ) {
            return false;
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_TEACHER'])
            && $this->teachersCanCreateSessions()
            && !$session->hasUserAsGeneralCoach($user)
        ) {
            return false;
        }

        return true;
    }

    private function teachersCanCreateSessions(): bool
    {
        return 'true' === $this->settingsManager->getSetting('session.allow_teachers_to_create_sessions', true);
    }
}
