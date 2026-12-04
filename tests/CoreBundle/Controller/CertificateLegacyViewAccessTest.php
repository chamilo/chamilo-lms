<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The numeric /certificates/index.php?id=N URL kept for links issued by 1.11.x
 * must apply the same access rules as the hash-based certificate URLs: the ids
 * are sequential, so without them any visitor could read every learner's
 * certificate (name, course, score) that the legacy history repair archived.
 */
final class CertificateLegacyViewAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string SECRET = 'legacy-cert-owner-content';
    private const string URL = '/certificates/index.php';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAnonymousCannotReadAnUnpublishedCertificate(): void
    {
        $certificate = $this->createCertificate($this->createUser('legacy_cert_owner_a'));

        $this->client->request('GET', self::URL, ['id' => $certificate->getId()]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringNotContainsString(self::SECRET, (string) $this->client->getResponse()->getContent());

        // The PDF export must not be a way around the check.
        $this->client->request('GET', self::URL, ['id' => $certificate->getId(), 'action' => 'export']);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnotherLearnerCannotReadTheCertificate(): void
    {
        $certificate = $this->createCertificate($this->createUser('legacy_cert_owner_b'));
        $this->client->loginUser($this->createUser('legacy_cert_other_b'));

        $this->client->request('GET', self::URL, ['id' => $certificate->getId()]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testOwnerCanStillReadTheCertificate(): void
    {
        $owner = $this->createUser('legacy_cert_owner_c');
        $certificate = $this->createCertificate($owner);
        $this->client->loginUser($owner);

        $this->client->request('GET', self::URL, ['id' => $certificate->getId()]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(self::SECRET, (string) $this->client->getResponse()->getContent());
    }

    public function testPublishedPublicCertificateStaysReachableAnonymously(): void
    {
        // Links printed on certificates issued by 1.11.x keep working when the
        // certificate is meant to be public.
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('certificate.allow_public_certificates', 'true')
        ;
        $certificate = $this->createCertificate($this->createUser('legacy_cert_owner_e'));
        $certificate->setPublish(true);
        $this->getEntityManager()->flush();

        $this->client->request('GET', self::URL, ['id' => $certificate->getId()]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(self::SECRET, (string) $this->client->getResponse()->getContent());
    }

    public function testArchivedCertificateIsOnlyShownToItsOwnerAndAdmins(): void
    {
        $owner = $this->createUser('legacy_cert_owner_d');
        // An id without a current certificate: only the archived HTML remains.
        $certificateId = $this->insertArchivedCertificate($owner, null);

        $this->client->request('GET', self::URL, ['id' => $certificateId]);
        $this->assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->createUser('legacy_cert_other_d'));
        $this->client->request('GET', self::URL, ['id' => $certificateId]);
        $this->assertResponseStatusCodeSame(403);

        $this->client->loginUser($owner);
        $this->client->request('GET', self::URL, ['id' => $certificateId]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(self::SECRET, (string) $this->client->getResponse()->getContent());

        $this->client->loginUser($this->createUser('legacy_cert_admin_d', '', '', 'ROLE_ADMIN'));
        $this->client->request('GET', self::URL, ['id' => $certificateId]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(self::SECRET, (string) $this->client->getResponse()->getContent());
    }

    public function testArchivedCertificateFollowsTheCourseRulesOf111(): void
    {
        // As in 1.11.x, an archived certificate has no publish flag: public certificates
        // of the course are open to anonymous visitors, but a logged-in learner who is
        // not the owner still needs to manage the course.
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('certificate.allow_public_certificates', 'true')
        ;
        $category = $this->createCategory();
        // Subscribe before the first request: the client then reboots the kernel and the
        // course no longer belongs to the current entity manager.
        $teacher = $this->createUser('legacy_cert_teacher_f');
        $category->getCourse()->addUserAsTeacher($teacher);
        $this->getEntityManager()->flush();
        $certificateId = $this->insertArchivedCertificate($this->createUser('legacy_cert_owner_f'), $category);

        $this->client->request('GET', self::URL, ['id' => $certificateId]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(self::SECRET, (string) $this->client->getResponse()->getContent());

        $this->client->loginUser($this->createUser('legacy_cert_other_f'));
        $this->client->request('GET', self::URL, ['id' => $certificateId]);
        $this->assertResponseStatusCodeSame(403);

        $this->client->loginUser($teacher);
        $this->client->request('GET', self::URL, ['id' => $certificateId]);
        $this->assertResponseIsSuccessful();
    }

    private function createCategory(): GradebookCategory
    {
        $category = (new GradebookCategory())
            ->setTitle('Legacy certificate')
            ->setCourse($this->createCourse('Legacy certificate '.uniqid()))
            ->setWeight(100)
            ->setVisible(true)
            ->setLocked(0)
            ->setGenerateCertificates(true)
        ;
        $this->getEntityManager()->persist($category);
        $this->getEntityManager()->flush();

        return $category;
    }

    private function insertArchivedCertificate(User $owner, ?GradebookCategory $category): int
    {
        $certificateId = 2000000000 + random_int(0, 100000000);
        $this->insertLegacyReference(
            $certificateId,
            (int) $owner->getId(),
            '<html><body>'.self::SECRET.'</body></html>',
            $category?->getId(),
        );

        return $certificateId;
    }

    private function createCertificate(User $owner): GradebookCertificate
    {
        $category = $this->createCategory();

        // The resource listener takes the creator of the certificate file from the token.
        $tokenStorage = self::getContainer()->get('security.token_storage');
        $tokenStorage->setToken(new UsernamePasswordToken($owner, 'main', $owner->getRoles()));
        $certificate = self::getContainer()->get(GradebookCertificateRepository::class)->upsertCertificateResource(
            (int) $category->getId(),
            (int) $owner->getId(),
            100,
            '<html><body>'.self::SECRET.'</body></html>',
        );
        $tokenStorage->setToken(null);
        $this->assertFalse($certificate->getPublish());

        $this->insertLegacyReference((int) $certificate->getId(), (int) $owner->getId(), null);

        return $certificate;
    }

    private function insertLegacyReference(int $certificateId, int $userId, ?string $html, ?int $categoryId = null): void
    {
        $this->getEntityManager()->getConnection()->insert('gradebook_certificate_legacy_reference', [
            'certificate_id' => $certificateId,
            'legacy_user_id' => $userId,
            'cat_id' => $categoryId,
            'score_certificate' => 100,
            'created_at' => (new DateTime())->format('Y-m-d H:i:s'),
            'path_certificate' => null,
            'html_content' => $html,
            'imported_at' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);
    }
}
