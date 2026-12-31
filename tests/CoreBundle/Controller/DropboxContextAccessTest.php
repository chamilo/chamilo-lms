<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Course access is only checked when the request names the course with ?cid, so the
 * Dropbox endpoints must not take the course from anywhere else.
 */
class DropboxContextAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testRecipientsRequireTheCourseInTheQuery(): void
    {
        $client = self::createClient();
        $course = $this->createCourse('Dropbox context');
        $outsider = $this->createUser('dropbox_outsider');

        $client->loginUser($outsider);
        $client->request('GET', '/dropbox/recipients', [], [], [
            'HTTP_REFERER' => 'http://localhost/resources/dropbox/'.$course->getId().'/',
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }
}
