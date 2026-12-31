<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Controller\LegacyToolRedirectController;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Contents migrated from 1.11 link to tool pages that Chamilo 3 removed: each link must still open the
 * tool of its course instead of a 404.
 */
final class LegacyToolRedirectControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testEveryRemovedToolPageOpensTheToolOfItsCourse(): void
    {
        $client = self::createClient();
        $teacher = $this->createUser('legacy_tool_teacher');
        $course = $this->createCourse('Legacy Tool Links');
        $course->addUserAsTeacher($teacher);
        $client->loginUser($teacher);

        foreach (LegacyToolRedirectController::TOOLS as $path => $toolName) {
            $client->request('GET', $path.'?cid='.$course->getId().'&sid=0&gid=&gradebook=0&origin=&gidReq=0');

            $this->assertResponseRedirects(
                '/course/'.$course->getId().'/tool/'.$toolName.'?sid=0&gid=0',
                null,
                $path
            );
        }
    }

    public function testALinkThatKeptTheCourseCodeOfOneElevenIsRedirectedToo(): void
    {
        $client = self::createClient();
        $teacher = $this->createUser('legacy_tool_code_teacher');
        $course = $this->createCourse('Legacy Tool Code');
        $course->addUserAsTeacher($teacher);
        $client->loginUser($teacher);

        $client->request('GET', '/main/glossary/index.php?cidReq='.$course->getCode().'&id_session=0&gidReq=0');

        $this->assertResponseRedirects('/course/'.$course->getId().'/tool/glossary?sid=0&gid=0');
    }

    public function testAnUnknownCourseIsNotFound(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser('legacy_tool_unknown'));

        $client->request('GET', '/main/glossary/index.php?cid=999999999');

        $this->assertResponseStatusCodeSame(404);
    }
}
