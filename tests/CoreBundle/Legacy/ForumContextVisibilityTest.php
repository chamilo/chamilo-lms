<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CourseBundle\Entity\CForum;
use PHPUnit\Framework\TestCase;

use function isResourcePublishedInContext;

/**
 * The visibility a learner gets is the one of the session when it has its own link, else the base course one.
 */
final class ForumContextVisibilityTest extends TestCase
{
    public function testTheSessionLinkPrevailsOverTheBaseCourseLink(): void
    {
        $course = $this->withId(new Course(), 1);
        $session = $this->withId(new Session(), 2);
        $otherSession = $this->withId(new Session(), 3);
        $published = ResourceLink::VISIBILITY_PUBLISHED;
        $draft = ResourceLink::VISIBILITY_DRAFT;

        $hiddenInSession = $this->forum($course, [[null, $published], [$session, $draft]]);
        $this->assertTrue(isResourcePublishedInContext($hiddenInSession, $course, null));
        $this->assertFalse(isResourcePublishedInContext($hiddenInSession, $course, $session));
        $this->assertTrue(isResourcePublishedInContext($hiddenInSession, $course, $otherSession));

        $shownInSession = $this->forum($course, [[$session, $published], [null, $draft]]);
        $this->assertTrue(isResourcePublishedInContext($shownInSession, $course, $session));
        $this->assertFalse(isResourcePublishedInContext($shownInSession, $course, null));
        $this->assertFalse(isResourcePublishedInContext($shownInSession, $course, $otherSession));

        $this->assertFalse(isResourcePublishedInContext($this->forum($course, []), $course, null));
    }

    /**
     * @param array<int, array{0: ?Session, 1: int}> $links
     */
    private function forum(Course $course, array $links): CForum
    {
        $node = new ResourceNode();
        foreach ($links as [$session, $visibility]) {
            $link = (new ResourceLink())->setCourse($course)->setSession($session)->setVisibility($visibility);
            $node->getResourceLinks()->add($link);
        }

        return (new CForum())->setResourceNode($node);
    }

    private function withId(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);

        return $entity;
    }
}
