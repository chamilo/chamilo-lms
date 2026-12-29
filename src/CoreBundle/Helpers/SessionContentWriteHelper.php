<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who may change a resource itself (not only its links) from inside a session.
 *
 * A resource is a single object shared by every place it is linked to. A session coach may therefore change only what
 * belongs to their own session: a base course resource is shared with the base course and all its other sessions.
 */
final readonly class SessionContentWriteHelper
{
    public function __construct(
        private Security $security,
    ) {}

    public function canModify(AbstractResource $resource, Course $course, ?Session $session): bool
    {
        // Outside a session the caller's own course rules apply
        if (null === $session || $this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')) {
            return true;
        }

        $inSession = false;
        foreach ($resource->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            if (!$link instanceof ResourceLink || null !== $link->getDeletedAt()) {
                continue;
            }

            if ($link->getCourse()?->getId() !== $course->getId()
                || $link->getSession()?->getId() !== $session->getId()
            ) {
                return false;
            }

            $inSession = true;
        }

        return $inSession;
    }
}
