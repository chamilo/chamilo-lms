<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Announcement;

use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\MailHelper;
use Chamilo\CoreBundle\Service\Announcement\TrainingFollowUpPolicy as Policy;
use Chamilo\CoreBundle\Service\Announcement\TrainingFollowUpService;
use Chamilo\CoreBundle\Service\Gradebook\GradebookRootCategoryFactory;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/** The injected mailer is always a test double. No transport is contacted. */
final class TrainingFollowUpServiceTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testPreviewScopeRecurrenceAndCertificateEligibility(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $settings = $container->get(SettingsManager::class);
        $settings->setUrl($portal);
        $suffix = bin2hex(random_bytes(4));
        $course = $this->createCourse('Follow-up '.$suffix);
        $session = $this->createSession('Follow-up '.$suffix);
        $pending = $this->createUser('follow_pending_'.$suffix, email: 'pending-'.$suffix.'@example.invalid');
        $complete = $this->createUser('follow_complete_'.$suffix, email: 'complete-'.$suffix.'@example.invalid');
        $inactive = $this->createUser('follow_inactive_'.$suffix, email: 'inactive-'.$suffix.'@example.invalid');
        $outside = $this->createUser('follow_outside_'.$suffix, email: 'outside-'.$suffix.'@example.invalid');
        $now = Policy::utc('now')->modify('+1 minute');
        $session->setDuration(0)->setAccessStartDate(DateTime::createFromImmutable($now->modify('-20 days')))->setAccessEndDate(DateTime::createFromImmutable($now->modify('+60 days')))->addCourse($course);
        foreach ([$pending, $complete, $inactive, $outside] as $user) {
            $session->addUserInSession(Session::STUDENT, $user);
            $relation = $session->addUserInCourse(Session::STUDENT, $user, $course);
            self::assertNotNull($relation);
            $relation->setSubscriptionDate($now->modify('-15 days'));
        }
        foreach ($session->getStudentSubscriptions() as $subscription) {
            $subscription->setRegisteredAt(DateTime::createFromImmutable($now->modify('-15 days')));
        }
        $inactive->setActive(0);
        $em->flush();
        // A session enrollment alone does not grant membership to the selected portal.
        $db->delete('access_url_rel_user', ['access_url_id' => $portal->getId(), 'user_id' => $outside->getId()]);
        $lp = (new CLp())->setTitle('Follow-up path')->setParent($course)->setCreator($this->getAdmin())->setLpType(CLp::LP_TYPE)->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_PUBLISHED);
        $container->get(CLpRepository::class)->createLp($lp);
        $view = (new CLpView())->setLp($lp)->setCourse($course)->setSession($session)->setUser($complete)->setViewCount(1)->setLastItem(0)->setProgress(100);
        $em->persist($view);
        $category = $container->get(GradebookRootCategoryFactory::class)->create($course, $session, $this->getAdmin())->setGenerateCertificates(true);
        $em->persist($category);
        $em->persist((new GradebookCertificate())->setCategory($category)->setUser($complete)->setScoreCertificate(100)->setCreator($complete));
        $em->flush();

        $changes = [
            'crons.'.Policy::ENABLED => 'false',
            'crons.'.Policy::INTERVAL => '7',
            'crons.'.Policy::CRITERION => 'progress',
            'crons.'.Policy::SUBJECT => 'Reminder: ((course_name))',
            'crons.'.Policy::BODY => 'Remaining: ((remaining_days)); progress: ((lp_progress))',
            'mail.mailer_from_email' => 'qa@example.invalid',
            'mail.mailer_from_name' => 'QA',
        ];
        $original = [];
        foreach ($changes as $key => $value) {
            $original[$key] = $settings->getSetting($key, true);
        }
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('send')->willReturnCallback(function (Email $mail) use ($pending, $course): void {
            self::assertSame($pending->getEmail(), $mail->getTo()[0]->getAddress());
            self::assertSame('Reminder: '.$course->getTitle(), $mail->getSubject());
            self::assertStringContainsString('progress: 0.0%', (string) $mail->getTextBody());
        });
        $service = new TrainingFollowUpService($em, $settings, $mailer, $container->get(MailHelper::class), new NullLogger());
        $portalId = (int) $portal->getId();
        $sessionId = (int) $session->getId();

        try {
            foreach ($changes as $key => $value) {
                $settings->updateSetting($key, $value);
            }
            $preview = $service->dispatch($portalId, $sessionId, 100, false, $now);
            self::assertFalse($preview['enabled']);
            self::assertSame(1, $preview['due']);
            self::assertSame(0, $preview['sent']);
            self::assertSame(0, $service->dispatch($portalId, $sessionId, 100, true, $now)['sent']);
            $settings->updateSetting('crons.'.Policy::ENABLED, 'true');
            self::assertSame(1, $service->dispatch($portalId, $sessionId, 100, true, $now)['sent']);
            self::assertSame(0, $service->dispatch($portalId, $sessionId, 100, true, $now)['sent']);
            self::assertSame(0, $service->dispatch($portalId, $sessionId, 100, true, $now->modify('+6 days'))['sent']);
            $settings->updateSetting('crons.'.Policy::CRITERION, 'certificate');
            self::assertSame(1, $service->dispatch($portalId, $sessionId, 100, true, $now->modify('+7 days'))['sent']);
            $record = $db->fetchAssociative('SELECT d.status, d.attempts FROM training_follow_up_delivery d JOIN session_rel_course_rel_user r ON r.id = d.subscription_id WHERE r.session_id = ? AND r.user_id = ? AND d.access_url_id = ?', [$sessionId, $pending->getId(), $portalId]);
            self::assertIsArray($record);
            self::assertSame('sent', $record['status']);
            self::assertSame(2, (int) $record['attempts']);
            $db->executeStatement("UPDATE training_follow_up_delivery SET status = 'claimed' WHERE subscription_id IN (SELECT id FROM session_rel_course_rel_user WHERE session_id = ?) AND access_url_id = ?", [$sessionId, $portalId]);
            self::assertSame(0, $service->dispatch($portalId, $sessionId, 100, true, $now->modify('+21 days'))['sent']);
        } finally {
            foreach ($original as $key => $value) {
                $settings->updateSetting($key, $value);
            }
        }
    }
}
