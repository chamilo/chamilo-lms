<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * On /admin-dashboard/register, a learner who already has a session for the course gets
 * "Resend invitation" instead of a new session: resending must restart that session as if
 * the invitation were sent now (open from now, for one week), and must not touch a session
 * the learner does not follow for that course.
 */
final class SessionAdminResendInvitationTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTheSearchPointsToTheLearnersExistingSessionForTheCourse(): void
    {
        $client = self::createClient();
        [$session, $course, $learner] = $this->createExpiredInvitation('rsdsearch');
        $otherCourse = $this->createCourse('Resend search other course');
        $client->loginUser($this->getAdmin());

        $client->request('GET', '/admin/sessionadmin/users', ['lastname' => 'rsdsearch', 'courseId' => $course->getId()], [], $this->server());
        self::assertResponseIsSuccessful();
        self::assertSame($session->getId(), $this->findItem($client, $learner->getId())['existingSessionId']);

        // Another course: the learner has no session for it, so the page offers a new invitation.
        $client->request('GET', '/admin/sessionadmin/users', ['lastname' => 'rsdsearch', 'courseId' => $otherCourse->getId()], [], $this->server());
        self::assertNull($this->findItem($client, $learner->getId())['existingSessionId']);
    }

    public function testResendingRestartsTheSessionForOneWeekFromNow(): void
    {
        $client = self::createClient();
        [$session, $course, $learner] = $this->createExpiredInvitation('rsdrestart');
        $client->loginUser($this->getAdmin());

        $before = new DateTime('now', new DateTimeZone('UTC'));
        $this->postResend($client, $session->getId(), $learner->getId(), $course->getId());
        self::assertResponseIsSuccessful();

        $session = $this->reload($session);
        $start = $session->getAccessStartDate();
        self::assertGreaterThanOrEqual($before->getTimestamp() - 1, $start->getTimestamp());
        self::assertLessThanOrEqual(time() + 1, $start->getTimestamp());
        self::assertSame(7 * 86400, $session->getAccessEndDate()->getTimestamp() - $start->getTimestamp());

        // Learners see the session through the display dates and coaches through their own:
        // all of them restart together, as for a new invitation.
        foreach ([
            [$session->getDisplayStartDate(), $session->getDisplayEndDate()],
            [$session->getCoachAccessStartDate(), $session->getCoachAccessEndDate()],
        ] as [$otherStart, $otherEnd]) {
            self::assertSame($start->getTimestamp(), $otherStart->getTimestamp());
            self::assertSame($session->getAccessEndDate()->getTimestamp(), $otherEnd->getTimestamp());
        }
    }

    public function testASessionTheLearnerDoesNotFollowForTheCourseIsLeftAlone(): void
    {
        $client = self::createClient();
        [$session, , $learner] = $this->createExpiredInvitation('rsdforeign');
        $otherCourse = $this->createCourse('Resend foreign other course');
        $client->loginUser($this->getAdmin());

        $this->postResend($client, $session->getId(), $learner->getId(), $otherCourse->getId());
        self::assertResponseStatusCodeSame(404);
        self::assertSame('2020-01-08', $this->reload($session)->getAccessEndDate()->format('Y-m-d'));
    }

    public function testALearnerCannotRestartASession(): void
    {
        $client = self::createClient();
        [$session, $course, $learner] = $this->createExpiredInvitation('rsdlearner');
        $client->loginUser($learner);

        $this->postResend($client, $session->getId(), $learner->getId(), $course->getId());
        self::assertResponseStatusCodeSame(403);
        self::assertSame('2020-01-08', $this->reload($session)->getAccessEndDate()->format('Y-m-d'));
    }

    /**
     * A session sent from the register page a long time ago: one course, one learner,
     * dates that ended in 2020.
     *
     * @return array{0: Session, 1: Course, 2: User}
     */
    private function createExpiredInvitation(string $username): array
    {
        $learner = $this->createUser($username);
        $course = $this->createCourse('Resend course '.$username);
        $session = $this->createSession('Resend session '.$username);
        $start = new DateTime('2020-01-01 00:00:00', new DateTimeZone('UTC'));
        $end = new DateTime('2020-01-08 00:00:00', new DateTimeZone('UTC'));
        $session
            ->setAccessStartDate(clone $start)
            ->setAccessEndDate(clone $end)
            ->setDisplayStartDate(clone $start)
            ->setDisplayEndDate(clone $end)
            ->setCoachAccessStartDate(clone $start)
            ->setCoachAccessEndDate(clone $end)
            ->addCourse($course)
        ;
        $session->addUserInSession(Session::STUDENT, $learner);
        $session->addUserInCourse(Session::STUDENT, $learner, $course);
        $this->getEntityManager()->flush();

        return [$session, $course, $learner];
    }

    private function postResend(KernelBrowser $client, int $sessionId, int $userId, int $courseId): void
    {
        $client->request(
            'POST',
            '/admin/sessionadmin/sessions/'.$sessionId.'/resend-invitation',
            [],
            [],
            $this->server() + ['CONTENT_TYPE' => 'application/json'],
            json_encode(['userId' => $userId, 'courseId' => $courseId], JSON_THROW_ON_ERROR)
        );
    }

    private function findItem(KernelBrowser $client, int $userId): array
    {
        $items = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'];

        foreach ($items as $item) {
            if ($userId === $item['id']) {
                return $item;
            }
        }

        self::fail('The user is missing from the search results.');
    }

    private function reload(Session $session): Session
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->find(Session::class, $session->getId());
    }

    /**
     * Same-origin request on the test portal's host, as the CSRF listener expects.
     */
    private function server(): array
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        $url = $this->getAccessUrl()->getUrl();

        if (parse_url($url, PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($url, PHP_URL_HOST);
            if ('https' === parse_url($url, PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }

        return $server;
    }
}
