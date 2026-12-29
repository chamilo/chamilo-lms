<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TicketCategory;
use Chamilo\CoreBundle\Entity\TicketProject;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

use const JSON_THROW_ON_ERROR;

/**
 * A learner can send a ticket about the sessions and courses that the form offers, and about no other.
 */
final class TicketSelectionTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $learner;
    private Course $course;
    private Session $session;
    private int $projectId;
    private int $categoryId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::getContainer()->get(SettingsManager::class)->updateSetting('ticket.ticket_allow_student_add', 'true');
        $this->learner = $this->createUser('ticket_learner');
        $this->course = $this->createCourse('Ticket course');
        $this->session = $this->createSession('Ticket session');
        $this->session
            ->setAccessStartDate(new DateTime('2020-01-01'))
            ->setAccessEndDate(new DateTime('2020-02-01'))
            ->addCourse($this->course)
        ;

        $em = $this->getEntityManager();
        $project = (new TicketProject())->setTitle('Ticket project')->setAccessUrl($this->getAccessUrl())->setInsertUserId(1);
        $em->persist($project);
        $category = (new TicketCategory())
            ->setTitle('Ticket category')
            ->setProject($project)
            ->setTotalTickets(0)
            ->setCourseRequired(false)
            ->setInsertUserId(1)
        ;
        $em->persist($category);
        $em->flush();
        $this->projectId = (int) $project->getId();
        $this->categoryId = (int) $category->getId();
        $this->client->loginUser($this->learner);
    }

    public function testASessionThatIsOverIsOfferedAndAccepted(): void
    {
        $this->session->addUserInSession(Session::STUDENT, $this->learner);
        $this->session->addUserInCourse(Session::STUDENT, $this->learner, $this->course);
        $this->getEntityManager()->flush();

        self::assertContains((int) $this->session->getId(), array_column($this->getForm()['sessions'], 'id'));
        self::assertSame(201, $this->send((int) $this->course->getId(), (int) $this->session->getId()));
        // The course is known through the session too.
        self::assertSame(201, $this->send((int) $this->course->getId(), 0));
    }

    public function testTheSessionsAndCoursesOfOthersAreRefused(): void
    {
        self::assertNotContains((int) $this->session->getId(), array_column($this->getForm()['sessions'], 'id'));
        self::assertSame(403, $this->send(0, (int) $this->session->getId()));
        self::assertSame(403, $this->send((int) $this->course->getId(), 0));
        self::assertSame(201, $this->send(0, 0));
    }

    public function testTheCoursesOfTheLearnerAndTheStickyOnesAreAccepted(): void
    {
        $courseId = (int) $this->course->getId();
        $this->course->setSticky(true);
        $this->getEntityManager()->flush();
        self::assertSame(201, $this->send($courseId, 0));

        $own = $this->createCourse('Ticket own course');
        $own->addUserAsStudent($this->learner);
        $this->getEntityManager()->flush();
        self::assertSame(201, $this->send((int) $own->getId(), 0));
    }

    public function testTheCopyIsOnlySentToTheAddressOfTheAccount(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('mail.mailer_from_email', 'platform@example.org');

        self::assertSame(201, $this->send(0, 0, ['personalEmail' => 'somebody.else@example.org']));
        self::assertNotContains('somebody.else@example.org', $this->mailedAddresses());

        self::assertSame(201, $this->send(0, 0, ['personalEmail' => $this->learner->getEmail()]));
        self::assertContains($this->learner->getEmail(), $this->mailedAddresses());
    }

    public function testTheContentOfALearnerIsFiltered(): void
    {
        self::assertSame(201, $this->send(0, 0, ['content' => '<p>Please</p><script>alert(1)</script>']));

        $message = (string) $this->getEntityManager()->getConnection()->fetchOne('SELECT message FROM ticket_ticket ORDER BY id DESC LIMIT 1');
        self::assertStringContainsString('Please', $message);
        self::assertStringNotContainsString('<script', $message);
    }

    /**
     * @return array<int, string>
     */
    private function mailedAddresses(): array
    {
        $addresses = [];
        foreach (self::getMailerMessages() as $message) {
            foreach ($message instanceof Email ? $message->getTo() : [] as $address) {
                $addresses[] = $address->getAddress();
            }
        }

        return $addresses;
    }

    /**
     * @return array<string, mixed>
     */
    private function getForm(): array
    {
        $this->client->request('GET', '/api/ticket/form?projectId='.$this->projectId, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $extra
     */
    private function send(int $courseId, int $sessionId, array $extra = []): int
    {
        $this->client->jsonRequest('POST', '/api/ticket/create', $extra + [
            'projectId' => $this->projectId,
            'categoryId' => $this->categoryId,
            'subject' => 'Help',
            'content' => '<p>Please</p>',
            'courseId' => $courseId,
            'sessionId' => $sessionId,
        ], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        return $this->client->getResponse()->getStatusCode();
    }
}
