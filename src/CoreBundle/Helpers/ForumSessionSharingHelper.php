<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Settings\SettingsManager;

/**
 * forum.share_forums_in_sessions: inside a session, the threads of the base course and the posts
 * made in them from the base course are shown too, as Chamilo 1.11 did with its course setting of
 * the same name. Posts made from a session stay in that session.
 */
final readonly class ForumSessionSharingHelper
{
    public function __construct(
        private SettingsManager $settingsManager,
    ) {}

    /**
     * Whether the base course threads and posts are shown in the current context.
     */
    public function includesBaseCourse(?Session $session): bool
    {
        return null !== $session && $this->isEnabled();
    }

    public function isEnabled(): bool
    {
        return 'true' === $this->settingsManager->getSetting('forum.share_forums_in_sessions', true);
    }
}
