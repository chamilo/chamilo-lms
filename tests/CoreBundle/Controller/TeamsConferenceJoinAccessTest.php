<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ConferenceMeeting;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Service\Conference\TeamsPluginConfigurationInterface;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class TeamsConferenceJoinAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    #[DataProvider('directJoinCases')]
    public function testDirectJoinRespectsCourseAndSessionAccess(string $name, bool $protectedCourse, bool $sessionMeeting, bool $allowed): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $portal = self::getContainer()->get(AccessUrlHelper::class)->getCurrent();
        self::assertNotNull($portal, 'The test portal must exist.');

        $config = $this->createStub(TeamsPluginConfigurationInterface::class);
        $config->method('isEnabled')->willReturn(true);
        self::getContainer()->set(TeamsPluginConfigurationInterface::class, $config);

        $visitor = $this->createUser('teams_join_'.$name);
        $course = $this->createCourse('teams_join_'.$name);
        $course->setVisibility(Course::OPEN_WORLD);
        if ($protectedCourse) {
            $course->setRegistrationCode('teams-test-registration-code');
        }
        $em->persist($course);
        $em->flush();

        $db = $em->getConnection();
        if (!$db->fetchOne('SELECT 1 FROM access_url_rel_course WHERE access_url_id = ? AND c_id = ?', [$portal->getId(), $course->getId()])) {
            $course->addAccessUrl($portal);
        }
        if (!$db->fetchOne('SELECT 1 FROM access_url_rel_user WHERE access_url_id = ? AND user_id = ?', [$portal->getId(), $visitor->getId()])) {
            $visitor->setCurrentUrl($portal);
        }

        $meeting = (new ConferenceMeeting())
            ->setServiceProvider('teams')
            ->setTitle('Teams access regression test')
            ->setCourse($course)
            ->setAccessUrl($portal)
            ->setUser($this->getAdmin())
            ->setStatus(1)
            ->setStartAt(new DateTime('-1 hour'))
            ->setEndAt(new DateTime('+1 hour'))
            ->setJoinUrl('https://teams.microsoft.com/l/meetup-join/test')
        ;

        if ($sessionMeeting) {
            $session = $this->createSession('teams_join_'.$name);
            $session->addCourse($course);
            $em->persist($session);
            $meeting->setSession($session);
        }

        $em->persist($meeting);
        $em->flush();

        self::assertFalse($course->hasSubscriptionByUser($visitor));
        $client->loginUser($visitor);
        $client->request('GET', '/conference/teams-auth/join/'.$meeting->getId());

        // No Microsoft request is made: an authorized non-organizer receives a redirect.
        if ($allowed) {
            self::assertResponseRedirects('https://teams.microsoft.com/l/meetup-join/test');
        } else {
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
    }

    public static function directJoinCases(): iterable
    {
        yield 'public base course retains its access policy' => ['public', false, false, true];

        yield 'protected public course requires its password' => ['password', true, false, false];

        yield 'public course does not grant session membership' => ['session', false, true, false];
    }
}
