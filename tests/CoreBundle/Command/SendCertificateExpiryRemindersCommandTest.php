<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\CoreBundle\Command\SendCertificateExpiryRemindersCommand;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use ReflectionProperty;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/**
 * There is no request in the console, so the link of the reminder must take its host from the portal of the course.
 */
final class SendCertificateExpiryRemindersCommandTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string MAIN_PORTAL = 'https://main.example.org/';
    private const string OTHER_PORTAL = 'https://other.example.org/';

    protected function tearDown(): void
    {
        if (null !== self::$kernel) {
            $this->legacyContainer()->setValue(null, self::getContainer());
        }
        parent::tearDown();
    }

    public function testTheLinkOpensTheMainPortalWhenItHasTheCourse(): void
    {
        $certificate = $this->certificate('main');
        $this->addToOtherPortal($certificate->getCategory()->getCourse());

        self::assertSame(self::MAIN_PORTAL, $this->hostOfTheLink($certificate));
    }

    public function testTheLinkOpensTheScannedPortal(): void
    {
        $certificate = $this->certificate('scanned');
        $other = $this->addToOtherPortal($certificate->getCategory()->getCourse());
        $this->certificate('not_scanned');

        self::assertSame(
            self::OTHER_PORTAL,
            $this->hostOfTheLink($certificate, ['--access-url-id' => (string) $other->getId()])
        );
    }

    /**
     * @param array<string, string> $options
     */
    private function hostOfTheLink(GradebookCertificate $certificate, array $options = []): string
    {
        $email = (string) $certificate->getUser()->getEmail();
        $path = $certificate->getPathCertificate();
        $command = self::getContainer()->get(SendCertificateExpiryRemindersCommand::class);
        $this->getEntityManager()->clear();

        // As in bin/console, the legacy code has no container.
        $this->legacyContainer()->setValue(null, null);
        $tester = new CommandTester($command);
        $tester->execute(['--force' => true] + $options);
        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('reminders sent: 1.', $tester->getDisplay());

        foreach (self::getMailerMessages() as $message) {
            self::assertInstanceOf(Email::class, $message);
            if ($email !== $message->getTo()[0]->getAddress()) {
                continue;
            }
            self::assertSame(
                1,
                preg_match('~href="([^"]*)certificates/([^"]+)\.html"~', (string) $message->getHtmlBody(), $link),
                'The reminder has no link to the certificate.'
            );
            self::assertStringContainsString($link[2], (string) $path);

            return $link[1];
        }

        self::fail('No reminder was sent to the learner: '.$tester->getDisplay());
    }

    private function certificate(string $suffix): GradebookCertificate
    {
        $em = $this->getEntityManager();
        $this->getAccessUrl()->setUrl(self::MAIN_PORTAL);
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('crons.cron_certificate_expiry_reminder_activate', 'true');
        $settings->updateSetting('mail.mailer_from_email', 'noreply@example.org');

        $course = $this->createCourse('Certificate reminder '.$suffix);
        $learner = $this->createUser('cert_reminder_'.$suffix, '', 'cert_reminder_'.$suffix.'@example.org');
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $category = (new GradebookCategory())
            ->setTitle('Certificate reminder '.$suffix)
            ->setCourse($course)
            ->setUser($this->getAdmin())
            ->setWeight(100)
            ->setVisible(true)
            ->setGenerateCertificates(true)
        ;
        $em->persist($category);
        $certificate = (new GradebookCertificate())
            ->setCategory($category)
            ->setUser($learner)
            ->setScoreCertificate(100)
            ->setCreatedAt(new DateTime('-1 year'))
            ->setExpiryDate(new DateTime('+5 days'))
            ->setPathCertificate(hash('sha256', $suffix).'.html')
            ->setParent($learner)
            ->setCreator($this->getAdmin())
        ;
        $em->persist($certificate);
        $em->flush();

        return $certificate;
    }

    private function addToOtherPortal(Course $course): AccessUrl
    {
        $em = $this->getEntityManager();
        $other = (new AccessUrl())
            ->setUrl(self::OTHER_PORTAL)
            ->setDescription('')
            ->setActive(1)
            ->setCreatedBy(1)
            ->setCreator($this->getAdmin())
        ;
        $em->persist($other);
        $em->flush();
        $course->addAccessUrl($other);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return $other;
    }

    private function legacyContainer(): ReflectionProperty
    {
        return new ReflectionProperty(Container::class, 'container');
    }
}
