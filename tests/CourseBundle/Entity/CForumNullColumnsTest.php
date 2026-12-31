<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CourseBundle\Entity;

use Chamilo\CourseBundle\Entity\CForum;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Forums migrated from 1.11 can have a NULL description or group visibility: their columns are nullable. The
 * course backup and the Moodle export read every forum of the course, and a TypeError on one of them made the whole
 * export fail with "Request failed".
 */
final class CForumNullColumnsTest extends TestCase
{
    public function testMigratedForumWithNullColumnsIsReadAsEmptyStrings(): void
    {
        $forum = new CForum();
        (new ReflectionProperty(CForum::class, 'forumComment'))->setValue($forum, null);
        (new ReflectionProperty(CForum::class, 'forumGroupPublicPrivate'))->setValue($forum, null);

        self::assertSame('', $forum->getForumComment());
        // Same value as a new forum: not public, so group access rules still apply.
        self::assertSame('', $forum->getForumGroupPublicPrivate());
    }
}
