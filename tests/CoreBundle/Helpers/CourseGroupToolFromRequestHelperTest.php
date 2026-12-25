<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Helpers\CourseGroupToolFromRequestHelper;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The state of a group tool is only enforced on a request whose tool is known, so every route
 * serving a group tool's data has to resolve to it, however its URL is written.
 */
final class CourseGroupToolFromRequestHelperTest extends KernelTestCase
{
    public function testApiOperationsResolveToTheToolOfTheirResource(): void
    {
        $this->assertSame(CourseGroupTool::DOCUMENTS, $this->toolOfResource('/api/documents', CDocument::class));
        $this->assertSame(
            CourseGroupTool::WORK,
            $this->toolOfResource('/api/c_student_publications/upload', CStudentPublication::class)
        );
        $this->assertNull($this->toolOfResource('/api/resource_nodes/1?x=/main/forum/', ResourceNode::class));
    }

    public function testResourceRoutesResolveToTheirToolParameter(): void
    {
        $request = Request::create('/r/document/files/abc/view');
        $request->attributes->set('_route', 'chamilo_core_resource_view');
        $request->attributes->set('tool', 'document');

        $this->assertSame(CourseGroupTool::DOCUMENTS, $this->helper()->getTool($request));
    }

    /**
     * @dataProvider provideLegacyScripts
     */
    public function testLegacyScriptsResolveByTheScriptTheServerRuns(string $uri, string $script): void
    {
        $this->assertSame(CourseGroupTool::FORUM, $this->toolOfScript($uri, $script));
    }

    public static function provideLegacyScripts(): iterable
    {
        yield 'normal address' => ['/main/forum/viewforum.php', '/main/forum/viewforum.php'];

        yield 'doubled first slash' => ['//main/forum/viewforum.php', '/main/forum/viewforum.php'];

        yield 'doubled inner slash' => ['/main//forum/viewforum.php', '/main//forum/viewforum.php'];

        yield 'sub-directory' => ['/chamilo/main/forum/viewforum.php', '/chamilo/main/forum/viewforum.php'];

        yield 'extra path of another tool' => [
            '/main/forum/viewforum.php/resources/document/',
            '/main/forum/viewforum.php',
        ];
    }

    /**
     * @dataProvider provideVuePages
     */
    public function testVuePagesResolveByTheirPath(string $uri, string $script): void
    {
        $this->assertSame(CourseGroupTool::WORK, $this->toolOfScript($uri, $script));
    }

    public static function provideVuePages(): iterable
    {
        yield 'normal address' => ['/resources/assignment/12/', '/index.php'];

        yield 'front controller in the address' => ['/index.php/resources/assignment/12/', '/index.php'];

        yield 'sub-directory' => ['/chamilo/resources/assignment/12/', '/chamilo/index.php'];

        yield 'sub-directory named main' => ['/main/resources/assignment/12/', '/main/index.php'];

        yield 'encoded character' => ['/resources/%61ssignment/12/', '/index.php'];

        yield 'doubled slash' => ['/resources//assignment/12/', '/index.php'];
    }

    public function testTheQueryStringDoesNotChooseTheTool(): void
    {
        $this->assertNull($this->toolOfScript('/course/1/home?x=/main/forum/', '/index.php'));
    }

    private function toolOfResource(string $uri, string $resourceClass): ?CourseGroupTool
    {
        $request = Request::create($uri);
        $request->attributes->set('_api_resource_class', $resourceClass);

        return $this->helper()->getTool($request);
    }

    private function toolOfScript(string $uri, string $script): ?CourseGroupTool
    {
        $request = new Request(server: [
            'REQUEST_URI' => $uri,
            'SCRIPT_NAME' => $script,
            'SCRIPT_FILENAME' => '/var/www'.$script,
            'PHP_SELF' => $script,
        ]);

        return $this->helper()->getTool($request);
    }

    private function helper(): CourseGroupToolFromRequestHelper
    {
        return self::getContainer()->get(CourseGroupToolFromRequestHelper::class);
    }
}
