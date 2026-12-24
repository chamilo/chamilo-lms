<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\User\UserInterface;

readonly class UserHelper
{
    public function __construct(
        private Security $security,
    ) {}

    public function getCurrent(): ?User
    {
        /** @var User|null $user */
        $user = $this->security->getUser();

        return $user instanceof UserInterface ? $user : null;
    }

    /**
     * Id of the current user, 0 for an anonymous visitor.
     */
    public function getCurrentId(): int
    {
        return (int) $this->getCurrent()?->getId();
    }

    public function isAnonymous(): bool
    {
        return !$this->security->isGranted('IS_AUTHENTICATED');
    }

    /**
     * Whether the current user is a platform or global administrator.
     *
     * Mirrors the legacy api_is_platform_admin(): it reads the roles stored in the account, so it does not
     * follow the role hierarchy as isGranted('ROLE_ADMIN') does.
     */
    public function isPlatformAdmin(bool $allowSessionAdmins = false, bool $allowHrm = false): bool
    {
        $user = $this->getLoggedIn();

        return null !== $user && (
            $user->isAdmin()
            || $user->isSuperAdmin()
            || ($allowSessionAdmins && $user->isSessionAdmin())
            || ($allowHrm && $user->isHRM())
        );
    }

    public function isGlobalAdmin(): bool
    {
        return true === $this->getLoggedIn()?->isSuperAdmin();
    }

    /**
     * Whether the account of the current user holds this role, without following the role hierarchy: an
     * administrator is not a teacher here unless the account also has that role.
     */
    public function hasRole(string $role): bool
    {
        return true === $this->getLoggedIn()?->hasRole($role);
    }

    /**
     * The current user once fully authenticated or remembered, never one half way through the login.
     */
    private function getLoggedIn(): ?User
    {
        return $this->security->isGranted('IS_AUTHENTICATED_REMEMBERED') ? $this->getCurrent() : null;
    }

    /**
     * Whether the current user teaches the current course context, base course or session.
     *
     * Mirrors the legacy api_is_course_admin(). This is the role on its own: it says nothing
     * about whether the user may edit anything right now, since the student view and the
     * session rules do not enter into it. Use IsAllowedToEditHelper::check() for that, and
     * this one for read gates, which must keep letting a teacher see a tool they cannot
     * currently change.
     */
    public function isTeacherOfCurrentCourse(): bool
    {
        return $this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER');
    }

    /**
     * Whether the current user belongs to the current course context, base course or session.
     *
     * Only the student roles are named because the role hierarchy has each teacher role imply
     * its student one, and ROLE_ADMIN imply all of them.
     */
    public function isMemberOfCurrentCourse(): bool
    {
        return $this->security->isGranted('ROLE_CURRENT_COURSE_STUDENT')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_STUDENT');
    }
}
