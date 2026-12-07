<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

use const JSON_THROW_ON_ERROR;

final class StudentSuccessLearnerEntryTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCourseEntryDoesNotGrantLearnerAccessToUnenrolledUsers(): void
    {
        $client = self::createClient();
        $em = $this->getEntityManager();
        $portal = self::getContainer()->get(AccessUrlHelper::class)->getCurrent();
        self::assertNotNull($portal, 'The test portal must exist.');

        $admin = $this->getAdmin();
        $visitor = $this->createUser('learner_entry_visitor');
        $course = $this->createCourse('learner_entry_public_course');
        $course->setVisibility(Course::OPEN_WORLD);
        $em->persist($course);
        $em->flush();

        $db = $em->getConnection();
        if (!$db->fetchOne('SELECT 1 FROM access_url_rel_course WHERE access_url_id = ? AND c_id = ?', [$portal->getId(), $course->getId()])) {
            $course->addAccessUrl($portal);
        }
        if (!$db->fetchOne('SELECT 1 FROM access_url_rel_user WHERE access_url_id = ? AND user_id = ?', [$portal->getId(), $visitor->getId()])) {
            $visitor->setCurrentUrl($portal);
        }
        $em->flush();

        self::assertFalse($course->hasUserAsStudent($admin));
        self::assertFalse($course->hasUserAsStudent($visitor));
        self::assertFalse($course->hasUserAsTeacher($visitor));
        $cid = (int) $course->getId();
        $base = '/ai/course/'.$cid.'/student-success';
        $query = '?cid='.$cid.'&sid=0';

        // The administrator can discover the teacher entry without being enrolled as a learner.
        $client->loginUser($admin);
        $client->request('GET', $base.'/entry-status'.$query, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $entry = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsBool($entry['enabled']);
        if ($entry['enabled']) {
            self::assertTrue($entry['teacher']);
        }

        // Preview must not manufacture a learner subscription, even for an administrator.
        $client->request('GET', $base.'/entry-status'.$query.'&studentView=1', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(['enabled' => false], json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));

        $client->request('GET', $base.'/me/status'.$query, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Public course visibility is not equivalent to learner enrollment.
        $client->loginUser($visitor);
        $client->request('GET', $base.'/entry-status'.$query, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(['enabled' => false], json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));

        $client->request('GET', $base.'/me/status'.$query, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Discovery cannot be used to select another user's identity.
        $client->request('GET', $base.'/entry-status'.$query.'&userId='.$admin->getId(), [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }
}
