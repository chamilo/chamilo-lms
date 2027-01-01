<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\EventListener;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A session id only has a meaning for a course of that session: any other pair is refused.
 */
final class CidReqForeignSessionTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testSessionWithoutTheCourseIsRefused(): void
    {
        $client = self::createClient();
        $course = $this->createCourse('cidreq_foreign_session');
        $session = $this->createSession('cidreq_foreign_session');

        $client->loginUser($this->getAdmin());
        $client->request('GET', '/course/'.$course->getId().'/home.json?cid='.$course->getId().'&sid='.$session->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
