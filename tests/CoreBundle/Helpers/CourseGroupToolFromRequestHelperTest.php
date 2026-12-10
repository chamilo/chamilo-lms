<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Helpers\CourseGroupToolFromRequestHelper;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The state of a group tool is only enforced on a request whose tool is known, so every route
 * serving a group tool's data has to resolve to it, and the query string must never choose it.
 */
final class CourseGroupToolFromRequestHelperTest extends KernelTestCase
{
    public function testApiOperationsResolveToTheToolOfTheirResource(): void
    {
        $this->assertSame(CourseGroupTool::DOCUMENTS, $this->toolOf('/api/documents', CDocument::class));
        $this->assertSame(CourseGroupTool::CALENDAR, $this->toolOf('/api/c_calendar_events', CCalendarEvent::class));
        $this->assertSame(CourseGroupTool::WORK, $this->toolOf('/api/c_student_publications/upload', CStudentPublication::class));
    }

    public function testAResourceWithoutAGroupToolResolvesToNone(): void
    {
        $this->assertNull($this->toolOf('/api/resource_nodes/1', ResourceNode::class));
    }

    public function testResourceRoutesResolveToTheirToolParameter(): void
    {
        $request = Request::create('/r/document/files/abc/view');
        $request->attributes->set('_route', 'chamilo_core_resource_view');
        $request->attributes->set('tool', 'document');

        $this->assertSame(CourseGroupTool::DOCUMENTS, $this->helper()->getTool($request));
    }

    public function testPagesResolveByTheirPath(): void
    {
        $this->assertSame(CourseGroupTool::FORUM, $this->helper()->getTool(Request::create('/main/forum/viewforum.php')));
        $this->assertSame(CourseGroupTool::WORK, $this->helper()->getTool(Request::create('/resources/assignment/12/')));
        $this->assertSame(CourseGroupTool::WORK, $this->helper()->getTool(Request::create('/assignments/student')));
    }

    public function testTheQueryStringDoesNotChooseTheTool(): void
    {
        $this->assertSame(
            CourseGroupTool::DOCUMENTS,
            $this->toolOf('/api/documents?x=/resources/forum/', CDocument::class)
        );
        $this->assertNull($this->helper()->getTool(Request::create('/api/course-groups/1/detail?x=/main/forum/')));
    }

    private function toolOf(string $uri, string $resourceClass): ?CourseGroupTool
    {
        $request = Request::create($uri);
        $request->attributes->set('_api_resource_class', $resourceClass);

        return $this->helper()->getTool($request);
    }

    private function helper(): CourseGroupToolFromRequestHelper
    {
        return self::getContainer()->get(CourseGroupToolFromRequestHelper::class);
    }
}
