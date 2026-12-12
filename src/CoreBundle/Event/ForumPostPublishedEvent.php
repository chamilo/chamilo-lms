<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Event;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CGroup;

/**
 * Dispatched when a forum post becomes visible to the forum's readers: a new thread or reply
 * that needs no moderation, or a moderated post once it is approved.
 */
class ForumPostPublishedEvent extends AbstractEvent
{
    public function getPost(): ?CForumPost
    {
        return $this->data['post'] ?? null;
    }

    public function getCourse(): ?Course
    {
        return $this->data['course'] ?? null;
    }

    public function getSession(): ?Session
    {
        return $this->data['session'] ?? null;
    }

    public function getGroup(): ?CGroup
    {
        return $this->data['group'] ?? null;
    }

    /**
     * Whether the post is the first post of a new thread.
     */
    public function isNewThread(): bool
    {
        return (bool) ($this->data['new_thread'] ?? false);
    }
}
