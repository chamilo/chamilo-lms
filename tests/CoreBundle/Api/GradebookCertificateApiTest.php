<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\GradebookCertificateCredential;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Gradebook\GradebookCertificateGenerator;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DocumentManager;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Certificates are what a learner takes away from a course, and what an employer later checks. These
 * tests pin who can list, delete and re-date them, that a learner only ever acts on their own
 * certificate, and that the credential (publication) endpoints stay behind consent and administrator rights.
 */
final class GradebookCertificateApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    /**
     * @return array{course: Course, otherCourse: Course, teacher: User, s1: User, s2: User, s3: User, outsider: User, client: Client, rootId: int}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Cert '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $otherCourse = $this->createCourse('Gb Cert Other '.$suffix);
        $otherCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('gb_cert_teacher_'.$suffix);
        $s1 = $this->createUser('gb_cert_s1_'.$suffix);
        $s2 = $this->createUser('gb_cert_s2_'.$suffix);
        $s3 = $this->createUser('gb_cert_s3_'.$suffix);
        $outsider = $this->createUser('gb_cert_outsider_'.$suffix);
        $course->addUserAsTeacher($teacher);
        foreach ([$s1, $s2, $s3] as $student) {
            $course->addUserAsStudent($student);
        }
        $otherCourse->addUserAsStudent($outsider);
        $courseRepo->update($course);
        $courseRepo->update($otherCourse);

        $client = $this->client($teacher);
        $rootId = $this->initialize($client, $course);

        $em = $this->getEntityManager();
        $em->getRepository(GradebookCategory::class)->find($rootId)->setGenerateCertificates(true);
        $em->flush();

        return [
            'course' => $course,
            'otherCourse' => $otherCourse,
            'teacher' => $teacher,
            's1' => $s1,
            's2' => $s2,
            's3' => $s3,
            'outsider' => $outsider,
            'client' => $client,
            'rootId' => $rootId,
        ];
    }

    private function client(User $user): Client
    {
        return $this->getClientWithGuiCredentials($user->getUsername(), $user->getUsername());
    }

    private function adminClient(): Client
    {
        return $this->getClientWithGuiCredentials('admin', 'admin');
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function query(Course $course, array $extra = []): string
    {
        return '?'.http_build_query(['cid' => $course->getId(), 'node' => $course->getResourceNode()->getId()] + $extra);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function get(Client $client, string $path, Course $course, array $extra = []): array
    {
        $this->gbSelectClient($client);

        return $client->request('GET', $path.$this->query($course, $extra), [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray(false);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function post(Client $client, string $path, ?Course $course, array $payload): array
    {
        $this->gbSelectClient($client);

        return $client->request('POST', $path.(null === $course ? '' : $this->query($course)), [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'json' => $payload,
        ])->toArray(false);
    }

    private function initialize(Client $client, Course $course): int
    {
        $data = $this->post($client, '/api/gradebook/categories/action', $course, [
            'action' => 'initialize',
            'submittedCsrfToken' => $this->get($client, '/api/gradebook/overview', $course)['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        return (int) $data['categoryId'];
    }

    /**
     * @return array<string, mixed>
     */
    private function myCertificates(User $user): array
    {
        $client = $this->client($user);
        $this->gbSelectClient($client);

        return $client->request('GET', '/api/gradebook/my-certificates', ['headers' => ['Accept' => 'application/json']])->toArray(false);
    }

    private function seedCertificate(array $ctx, User $student, ?DateTime $expiry = null): int
    {
        $em = $this->getEntityManager();
        $certificate = (new GradebookCertificate())
            ->setCategory($em->getRepository(GradebookCategory::class)->find($ctx['rootId']))
            ->setUser($this->getUser($student->getUsername()))
            ->setScoreCertificate(80)
            ->setCreator($this->getUser($student->getUsername()))
            ->setExpiryDate($expiry)
        ;
        $em->persist($certificate);
        $em->flush();

        return (int) $certificate->getId();
    }

    private function certificateExists(int $id): bool
    {
        $em = $this->getEntityManager();
        $em->clear();

        return null !== $em->getRepository(GradebookCertificate::class)->find($id);
    }

    private function freshCertificate(int $id): GradebookCertificate
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(GradebookCertificate::class)->find($id);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function certificateAction(array $ctx, array $payload, ?string $token = null, ?Client $client = null): array
    {
        $client ??= $ctx['client'];
        $token ??= $this->get($client, '/api/gradebook/certificates', $ctx['course'])['csrfToken'];

        return $this->post($client, '/api/gradebook/certificates/action', $ctx['course'], $payload + [
            'categoryId' => $ctx['rootId'],
            'submittedCsrfToken' => $token,
        ]);
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    // ---------------------------------------------------------------- certificates list

    public function testTeacherListsOnlyTheLearnersWhoHoldACertificate(): void
    {
        $ctx = $this->bootstrap('list');
        $this->seedCertificate($ctx, $ctx['s1']);
        $this->seedCertificate($ctx, $ctx['s2']);

        $data = $this->get($ctx['client'], '/api/gradebook/certificates', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['canManage']);
        $this->assertNotSame('', $data['csrfToken']);
        $usernames = array_column(array_column($data['learners'], 'user'), 'username');
        sort($usernames);
        $this->assertSame([$ctx['s1']->getUsername(), $ctx['s2']->getUsername()], $usernames);
    }

    public function testStudentSeesOnlyTheirOwnCertificateAndNoToken(): void
    {
        $ctx = $this->bootstrap('own');
        $this->seedCertificate($ctx, $ctx['s1']);
        $this->seedCertificate($ctx, $ctx['s2']);

        $data = $this->get($this->client($ctx['s1']), '/api/gradebook/certificates', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertFalse($data['canManage']);
        $this->assertSame('', $data['csrfToken'], 'A learner gets no management token.');
        $this->assertSame([$ctx['s1']->getUsername()], array_column(array_column($data['learners'], 'user'), 'username'));
    }

    public function testUserOfAnotherCourseCannotListCertificates(): void
    {
        $ctx = $this->bootstrap('list_outsider');

        $this->get($this->client($ctx['outsider']), '/api/gradebook/certificates', $ctx['course']);

        $this->assertResponseStatusCodeSame(403);
    }

    // ---------------------------------------------------------------- certificates/action

    public function testTeacherDeletesOneCertificateAndTheOthersSurvive(): void
    {
        $ctx = $this->bootstrap('delete');
        $first = $this->seedCertificate($ctx, $ctx['s1']);
        $second = $this->seedCertificate($ctx, $ctx['s2']);

        $this->certificateAction($ctx, ['action' => 'delete', 'userId' => (int) $ctx['s1']->getId()]);

        $this->assertResponseIsSuccessful();
        $this->assertFalse($this->certificateExists($first));
        $this->assertTrue($this->certificateExists($second));
    }

    public function testTeacherDeletesAllCertificatesOfTheCategory(): void
    {
        $ctx = $this->bootstrap('delete_all');
        $ids = [$this->seedCertificate($ctx, $ctx['s1']), $this->seedCertificate($ctx, $ctx['s2'])];

        $data = $this->certificateAction($ctx, ['action' => 'delete_all']);

        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $data['affected']);
        foreach ($ids as $id) {
            $this->assertFalse($this->certificateExists($id));
        }
    }

    public function testDeletingTheCertificateOfALearnerOutsideTheCourseIsRejected(): void
    {
        $ctx = $this->bootstrap('delete_outsider');
        $this->certificateAction($ctx, ['action' => 'delete', 'userId' => (int) $ctx['outsider']->getId()]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDeletingWithoutALearnerIdIsRejected(): void
    {
        $ctx = $this->bootstrap('delete_no_user');

        $this->certificateAction($ctx, ['action' => 'delete']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testTeacherSetsAndClearsTheExpiryDateOfACertificate(): void
    {
        $ctx = $this->bootstrap('expiry');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $userId = (int) $ctx['s1']->getId();

        $this->certificateAction($ctx, ['action' => 'set_expiry_date', 'userId' => $userId, 'expiryDate' => '2031-05-17']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('2031-05-17', $this->freshCertificate($id)->getExpiryDate()->format('Y-m-d'));

        $this->certificateAction($ctx, ['action' => 'set_expiry_date', 'userId' => $userId, 'expiryDate' => '']);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->freshCertificate($id)->getExpiryDate());
    }

    #[DataProvider('invalidExpiryDates')]
    public function testInvalidExpiryDatesAreRejectedAndTheCertificateIsUntouched(string $date): void
    {
        $ctx = $this->bootstrap('badexp'.dechex(crc32($date)));
        $id = $this->seedCertificate($ctx, $ctx['s1'], new DateTime('2030-01-01'));

        $this->certificateAction($ctx, ['action' => 'set_expiry_date', 'userId' => (int) $ctx['s1']->getId(), 'expiryDate' => $date]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame('2030-01-01', $this->freshCertificate($id)->getExpiryDate()->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidExpiryDates(): iterable
    {
        yield 'not a date' => ['tomorrow'];

        yield 'impossible day' => ['2031-02-31'];

        yield 'wrong format' => ['17/05/2031'];
    }

    public function testExpiryDateOfALearnerWithoutCertificateIsNotFound(): void
    {
        $ctx = $this->bootstrap('expiry_none');

        $this->certificateAction($ctx, ['action' => 'set_expiry_date', 'userId' => (int) $ctx['s1']->getId(), 'expiryDate' => '2031-05-17']);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testExpiryDateCannotBeEditedWhenTheCategoryManagesItAutomatically(): void
    {
        $ctx = $this->bootstrap('expiry_auto');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $em = $this->getEntityManager();
        $em->getRepository(GradebookCategory::class)->find($ctx['rootId'])->setCertificateValidityPeriod(12);
        $em->flush();

        $this->certificateAction($ctx, ['action' => 'set_expiry_date', 'userId' => (int) $ctx['s1']->getId(), 'expiryDate' => '2031-05-17']);

        $this->assertResponseStatusCodeSame(409);
        $this->assertNull($this->freshCertificate($id)->getExpiryDate());
    }

    public function testNotifyingAllLearnersNeedsAMessage(): void
    {
        $ctx = $this->bootstrap('notify');

        $this->certificateAction($ctx, ['action' => 'notify_all', 'notificationMessage' => '   ']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testAnEmptyEditorIsNotAMessage(): void
    {
        $ctx = $this->bootstrap('notify_empty');

        $this->certificateAction($ctx, ['action' => 'notify_all', 'notificationMessage' => '<p>&nbsp;</p>']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testTheNotificationKeepsItsFormatAndHasACompleteLink(): void
    {
        $ctx = $this->bootstrap('notify_send');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $this->freshCertificate($id)->setPathCertificate('/abc123.html');
        $this->getEntityManager()->flush();

        $data = $this->certificateAction($ctx, [
            'action' => 'notify_all',
            'notificationMessage' => '<p><strong>((user_first_name))</strong></p><p>((certificate_link))</p>',
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $data['affected']);
        $message = $this->getEntityManager()->getRepository(Message::class)->findOneBy([], ['id' => 'DESC']);
        $this->assertStringContainsString('<strong>'.$ctx['s1']->getFirstname().'</strong>', $message->getContent());
        $this->assertMatchesRegularExpression('~href="https?://[^"/]+/certificates/abc123\.html"~', $message->getContent());
    }

    public function testTheReportListsTheCertificatesForTeachersOnly(): void
    {
        $ctx = $this->bootstrap('report');
        $url = '/api/gradebook/certificates/report.csv'.$this->query($ctx['course']);
        $download = function (Client $client, string $extra = '') use ($url): array {
            $this->gbSelectClient($client);
            $response = $client->request('GET', $url.$extra);

            return [$response->getStatusCode(), $response->getContent(false)];
        };
        $this->assertSame(404, $download($ctx['client'])[0], 'Nobody has a certificate yet.');

        $this->seedCertificate($ctx, $ctx['s1']);
        $this->seedCertificate($ctx, $ctx['s2']);
        $em = $this->getEntityManager();
        $em->find(User::class, $ctx['s2']->getId())->setOfficialCode('B2');
        $em->flush();
        $this->setSetting('display.show_email_addresses', 'false');

        [$status, $csv] = $download($ctx['client']);
        $this->assertSame(200, $status);
        $this->assertCount(3, explode("\n", trim($csv)));
        $this->assertStringContainsString($ctx['s1']->getUsername(), $csv);
        $this->assertStringNotContainsString((string) $ctx['s1']->getEmail(), $csv);

        $this->setSetting('display.show_email_addresses', 'true');
        $this->assertStringContainsString((string) $ctx['s1']->getEmail(), $download($ctx['client'])[1]);

        $csv = $download($ctx['client'], '&officialCode=B2')[1];
        $this->assertStringContainsString($ctx['s2']->getUsername(), $csv);
        $this->assertStringNotContainsString($ctx['s1']->getUsername(), $csv);

        $this->assertSame(403, $download($this->client($ctx['s1']))[0]);
        $this->assertSame(403, $download($this->client($ctx['outsider']))[0]);

        $this->setSetting('certificate.hide_certificate_export_link', 'true');
        $this->assertSame(403, $download($this->client($ctx['teacher']))[0]);
    }

    public function testExpiryReminderNeedsLearnersFromTheCourseAndABoundedBatch(): void
    {
        $ctx = $this->bootstrap('remind');

        $this->certificateAction($ctx, ['action' => 'notify_expiry', 'userIds' => []]);
        $this->assertResponseStatusCodeSame(400);

        $this->certificateAction($ctx, ['action' => 'notify_expiry', 'userIds' => range(1, 501)]);
        $this->assertResponseStatusCodeSame(400);

        $this->certificateAction($ctx, ['action' => 'notify_expiry', 'userIds' => [(int) $ctx['outsider']->getId()]]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testExpiryReminderPreviewRendersBothMessages(): void
    {
        $ctx = $this->bootstrap('preview');

        $data = $this->certificateAction($ctx, ['action' => 'preview_expiry']);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['success']);
        $this->assertNotSame('', $data['previewExpired']);
        $this->assertNotSame('', $data['previewExpiring']);
    }

    public function testGeneratingCertificatesSkipsLearnersWhoAreNotEligible(): void
    {
        $ctx = $this->bootstrap('generate');

        $data = $this->certificateAction($ctx, ['action' => 'generate_all']);

        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $data['affected'], 'Nobody has a score yet, so nobody earns a certificate.');
    }

    public function testTemplateMustBeAValidDocumentOfTheCourse(): void
    {
        $ctx = $this->bootstrap('template');

        $this->certificateAction($ctx, ['action' => 'set_template', 'documentId' => 0]);
        $this->assertResponseStatusCodeSame(400);

        $this->certificateAction($ctx, ['action' => 'set_template', 'documentId' => 2147483000]);
        $this->assertResponseStatusCodeSame(404);
    }

    private function storeTemplate(Course $course, string $filetype, string $html, ?CGroup $group = null): int
    {
        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->getCourse($course->getId());

        $document = (new CDocument())
            ->setFiletype($filetype)
            ->setTitle('Template '.$html)
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course, null, $group)
        ;
        $documentRepo->create($document);
        $documentRepo->addFileFromString($document, 'template.html', 'text/html', '<p>'.$html.'</p>');
        $this->getEntityManager()->flush();

        return (int) $document->getIid();
    }

    /**
     * Attaches a document straight in the database, as the generic update allowed before it was closed.
     */
    private function categoryWithDocument(int $categoryId, int $documentId): GradebookCategory
    {
        $em = $this->getEntityManager();
        $em->clear();

        $category = $em->getRepository(GradebookCategory::class)->find($categoryId);
        $category->setDocument($em->getRepository(CDocument::class)->find($documentId));
        $em->flush();

        return $category;
    }

    /**
     * @return array{id: int, title: string, system: bool, attachedDocumentId: int|null, fallback: bool}|null
     */
    private function templateSummaryWith(int $categoryId, int $documentId): ?array
    {
        $category = $this->categoryWithDocument($categoryId, $documentId);

        return self::getContainer()->get(GradebookCertificateGenerator::class)->getTemplateSummary($category);
    }

    /**
     * The migration from 1.11 keeps the type "file" of a certificate template: the course must still use it.
     */
    public function testATemplateMigratedFromAnOldVersionIsStillUsed(): void
    {
        $ctx = $this->bootstrap('migrated');

        $summary = $this->templateSummaryWith($ctx['rootId'], $documentId = $this->storeTemplate($ctx['course'], 'file', 'migrated'));

        $this->assertSame($documentId, $summary['id'] ?? null);
        $this->assertFalse($summary['fallback']);
    }

    public function testATemplateOfAnotherCourseIsNotRead(): void
    {
        $ctx = $this->bootstrap('foreign');

        $summary = $this->templateSummaryWith($ctx['rootId'], $this->storeTemplate($ctx['otherCourse'], 'certificate', 'foreign'));

        $this->assertSame(0, $summary['id'] ?? null, 'The platform template replaces a document of another course.');
        $this->assertTrue($summary['system']);
    }

    /**
     * The certificate goes to every learner of the course, so a document of one group is not a template.
     */
    public function testATemplateOfAGroupIsNotRead(): void
    {
        $ctx = $this->bootstrap('group');
        $course = $this->getCourse($ctx['course']->getId());
        $group = $this->createGroup('Group', $course);

        $summary = $this->templateSummaryWith($ctx['rootId'], $this->storeTemplate($course, 'certificate', 'group', $group));

        $this->assertSame(0, $summary['id'] ?? null);
    }

    /**
     * Some certificates are still made by the legacy code, which finds the template by itself.
     */
    public function testTheLegacyCodeFollowsTheSameRule(): void
    {
        $ctx = $this->bootstrap('legacy');
        $courseId = (int) $ctx['course']->getId();

        $this->categoryWithDocument($ctx['rootId'], $this->storeTemplate($ctx['otherCourse'], 'certificate', 'foreign'));
        $this->assertNull(DocumentManager::get_default_certificate_id($courseId, -1));

        $this->categoryWithDocument($ctx['rootId'], $ownId = $this->storeTemplate($ctx['course'], 'file', 'own'));
        $this->assertSame($ownId, DocumentManager::get_default_certificate_id($courseId, -1));
    }

    /**
     * The copy belongs to the course, so once it is made nothing can tell that its content came from another one.
     */
    public function testADefaultCertificateDoesNotCopyATemplateOfAnotherCourse(): void
    {
        $ctx = $this->bootstrap('copy');
        $foreignId = $this->storeTemplate($ctx['otherCourse'], 'certificate', 'foreign');
        $category = $this->categoryWithDocument($ctx['rootId'], $foreignId);

        $copy = self::getContainer()->get(GradebookCertificateGenerator::class)->createDefaultCertificateDocument(
            $category,
            $category->getCourse(),
            null,
            $this->getUser('admin'),
            $category,
        );

        $this->assertNotSame($foreignId, $copy->getIid());
        $this->assertStringNotContainsString(
            'foreign',
            self::getContainer()->get(CDocumentRepository::class)->getResourceFileContent($copy),
        );
    }

    public function testTheOverviewDoesNotShowTheTitleOfATemplateOfAnotherCourse(): void
    {
        $ctx = $this->bootstrap('overview');
        $this->categoryWithDocument($ctx['rootId'], $this->storeTemplate($ctx['otherCourse'], 'certificate', 'foreign'));

        $data = $this->get($this->client($ctx['s1']), '/api/gradebook/overview', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('foreign', (string) json_encode($data));
    }

    /**
     * The template and the validity period have their own action, which checks the course and the platform
     * settings. The generic update must not be a way around it.
     */
    public function testTheGenericUpdateCannotChangeTheTemplateOrTheValidityPeriod(): void
    {
        $ctx = $this->bootstrap('generic');
        $documentId = $this->storeTemplate($ctx['otherCourse'], 'certificate', 'private');

        $this->gbSelectClient($ctx['client']);
        $ctx['client']->request('PATCH', '/api/gradebook_categories/'.$ctx['rootId'].$this->query($ctx['course']), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['document' => '/api/documents/'.$documentId, 'certificateValidityPeriod' => 30],
        ]);
        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();
        $category = $em->getRepository(GradebookCategory::class)->find($ctx['rootId']);
        $this->assertNotSame($documentId, $category->getDocument()?->getIid());
        $this->assertNull($category->getCertificateValidityPeriod());
    }

    public function testUnknownCertificateActionIsRejected(): void
    {
        $ctx = $this->bootstrap('unknown');

        $this->certificateAction($ctx, ['action' => 'explode']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testCertificateActionWithAnInvalidCsrfTokenDeletesNothing(): void
    {
        $ctx = $this->bootstrap('csrf');
        $id = $this->seedCertificate($ctx, $ctx['s1']);

        $this->certificateAction($ctx, ['action' => 'delete_all'], 'forged');

        $this->assertResponseStatusCodeSame(403);
        $this->assertTrue($this->certificateExists($id));
    }

    public function testStudentCannotRunCertificateActions(): void
    {
        $ctx = $this->bootstrap('student');
        $id = $this->seedCertificate($ctx, $ctx['s1']);

        $this->certificateAction($ctx, ['action' => 'delete_all'], 'x', $this->client($ctx['s1']));

        $this->assertResponseStatusCodeSame(403);
        $this->assertTrue($this->certificateExists($id));
    }

    // ---------------------------------------------------------------- certificate-expirations

    public function testExpirationsListExpiredAndExpiringCertificatesWithinTheHorizon(): void
    {
        $ctx = $this->bootstrap('expirations');
        $this->seedCertificate($ctx, $ctx['s1'], new DateTime('-5 days'));
        $this->seedCertificate($ctx, $ctx['s2'], new DateTime('+10 days'));
        $this->seedCertificate($ctx, $ctx['s3'], new DateTime('+200 days'));

        $data = $this->get($ctx['client'], '/api/gradebook/certificate-expirations', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $statusByUser = [];
        foreach ($data['rows'] as $row) {
            $statusByUser[$row['user']['username']] = $row['status'];
        }
        $this->assertSame(
            [$ctx['s1']->getUsername() => 'expired', $ctx['s2']->getUsername() => 'expiring'],
            $statusByUser,
            'The certificate expiring in 200 days is beyond the default 30-day horizon.',
        );
        $this->assertSame(['expired' => 1, 'expiring' => 1], $data['summary']);

        $wider = $this->get($ctx['client'], '/api/gradebook/certificate-expirations', $ctx['course'], ['daysAhead' => 365]);
        $this->assertCount(3, $wider['rows']);
        $this->assertSame(365, $wider['daysAhead']);
    }

    public function testExpirationsAreForTeachersOnly(): void
    {
        $ctx = $this->bootstrap('expirations_student');

        $this->get($this->client($ctx['s1']), '/api/gradebook/certificate-expirations', $ctx['course']);

        $this->assertResponseStatusCodeSame(403);
    }

    // ---------------------------------------------------------------- my-certificates and publication consent

    public function testMyCertificatesListsOnlyTheCertificatesOfTheCurrentUser(): void
    {
        $ctx = $this->bootstrap('mine');
        $this->seedCertificate($ctx, $ctx['s1']);
        $this->seedCertificate($ctx, $ctx['s2']);

        $mine = $this->myCertificates($ctx['s1']);

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $mine['courseCertificates']);
        $this->assertSame([], $mine['sessionCertificates']);

        $none = $this->myCertificates($ctx['s3']);
        $this->assertSame([], $none['courseCertificates']);
    }

    public function testCertificateOfACategoryWithoutCertificateGenerationIsNotListed(): void
    {
        $ctx = $this->bootstrap('mine_off');
        $this->seedCertificate($ctx, $ctx['s1']);
        $em = $this->getEntityManager();
        $em->getRepository(GradebookCategory::class)->find($ctx['rootId'])->setGenerateCertificates(false);
        $em->flush();

        $mine = $this->myCertificates($ctx['s1']);

        $this->assertSame([], $mine['courseCertificates']);
    }

    public function testOwnerApprovesAndWithdrawsPublicationOfTheirCertificate(): void
    {
        $ctx = $this->bootstrap('consent');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $owner = $this->client($ctx['s1']);

        $approved = $this->post($owner, '/api/gradebook/certificates/publication-consent', null, ['certificateId' => $id, 'approve' => true]);
        $this->assertResponseIsSuccessful();
        $this->assertNotNull($approved['approvedAt']);
        $this->assertSame('sepolia-hash-only-v1', $this->freshCertificate($id)->getUserPublicationConsentScope());

        $withdrawn = $this->post($owner, '/api/gradebook/certificates/publication-consent', null, ['certificateId' => $id, 'approve' => false]);
        $this->assertResponseIsSuccessful();
        $this->assertArrayNotHasKey('approvedAt', $withdrawn, 'Null fields are omitted: nothing is approved any more.');
        $this->assertNotNull($withdrawn['revokedAt']);
        $this->assertNull($this->freshCertificate($id)->getUserPublicationConsentScope());
    }

    public function testNobodyElseCanGiveConsentForACertificate(): void
    {
        $ctx = $this->bootstrap('consent_other');
        $id = $this->seedCertificate($ctx, $ctx['s1']);

        $this->post($this->client($ctx['s2']), '/api/gradebook/certificates/publication-consent', null, ['certificateId' => $id, 'approve' => true]);
        $this->assertResponseStatusCodeSame(404, 'A fellow learner must not learn that the certificate exists.');

        $this->post($ctx['client'], '/api/gradebook/certificates/publication-consent', null, ['certificateId' => $id, 'approve' => true]);
        $this->assertResponseStatusCodeSame(404, 'Neither can the teacher consent on behalf of the learner.');

        $this->assertNull($this->freshCertificate($id)->getUserPublicationApprovalDate());
    }

    public function testConsentNeedsAValidCertificateOfAPublishableCategory(): void
    {
        $ctx = $this->bootstrap('consent_invalid');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $owner = $this->client($ctx['s1']);

        $this->post($owner, '/api/gradebook/certificates/publication-consent', null, ['certificateId' => 0, 'approve' => true]);
        $this->assertResponseStatusCodeSame(400);

        $em = $this->getEntityManager();
        $em->getRepository(GradebookCategory::class)->find($ctx['rootId'])->setGenerateCertificates(false);
        $em->flush();
        $this->post($owner, '/api/gradebook/certificates/publication-consent', null, ['certificateId' => $id, 'approve' => true]);
        $this->assertResponseStatusCodeSame(404);
    }

    // ---------------------------------------------------------------- public page of a certificate

    /**
     * Refs #9711.
     */
    public function testOwnerPublishesAndUnpublishesTheirCertificate(): void
    {
        $ctx = $this->bootstrap('visibility');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $this->setSetting('certificate.allow_public_certificates', 'true');
        $owner = $this->client($ctx['s1']);

        $this->assertFalse($this->freshCertificate($id)->getPublish(), 'A certificate is private until its owner decides.');
        $row = $this->myCertificates($ctx['s1'])['courseCertificates'][0]['certificate'];
        $this->assertTrue($row['canPublish']);

        $data = $this->post($owner, '/api/gradebook/certificates/visibility', null, ['certificateId' => $id, 'publish' => true]);
        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['publish']);
        $this->assertTrue($this->freshCertificate($id)->getPublish());

        // Turning the setting off must not keep the owner from making it private.
        $this->setSetting('certificate.allow_public_certificates', 'false');
        $data = $this->post($owner, '/api/gradebook/certificates/visibility', null, ['certificateId' => $id, 'publish' => false]);
        $this->assertResponseIsSuccessful();
        $this->assertFalse($data['publish']);
        $this->assertFalse($this->freshCertificate($id)->getPublish());
    }

    public function testNobodyElseCanPublishACertificate(): void
    {
        $ctx = $this->bootstrap('visibility_other');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $this->setSetting('certificate.allow_public_certificates', 'true');

        foreach ([$this->client($ctx['s2']), $ctx['client'], $this->adminClient()] as $client) {
            $this->post($client, '/api/gradebook/certificates/visibility', null, ['certificateId' => $id, 'publish' => true]);
            $this->assertResponseStatusCodeSame(404);
        }

        $this->assertFalse($this->freshCertificate($id)->getPublish());
    }

    public function testCertificateCannotBePublishedWhenPublicCertificatesAreDisabled(): void
    {
        $ctx = $this->bootstrap('visibility_off');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $owner = $this->client($ctx['s1']);
        $payload = ['certificateId' => $id, 'publish' => true];

        $this->setSetting('certificate.allow_public_certificates', 'false');
        $this->post($owner, '/api/gradebook/certificates/visibility', null, $payload);
        $this->assertResponseStatusCodeSame(403, 'Disabled for the platform.');

        $this->setSetting('certificate.allow_public_certificates', 'true');
        $em = $this->getEntityManager();
        $setting = $em->getRepository(CCourseSetting::class)->findOneBy([
            'cId' => $ctx['course']->getId(),
            'variable' => 'allow_public_certificates',
        ]) ?? (new CCourseSetting())->setCId((int) $ctx['course']->getId())->setVariable('allow_public_certificates')->setTitle('allow_public_certificates')->setCategory('certificates');
        $setting->setValue('0');
        $em->persist($setting);
        $em->flush();
        $this->post($owner, '/api/gradebook/certificates/visibility', null, $payload);
        $this->assertResponseStatusCodeSame(403, 'Disabled for the course.');

        $this->assertFalse($this->freshCertificate($id)->getPublish());
    }

    // ---------------------------------------------------------------- credential-action

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function credentialAction(Client $client, array $payload): array
    {
        return $this->post($client, '/api/gradebook/certificates/credential-action', null, $payload);
    }

    public function testOnlyAnAdministratorCanTouchCredentials(): void
    {
        $ctx = $this->bootstrap('cred_roles');
        $id = $this->seedCertificate($ctx, $ctx['s1']);

        $this->credentialAction($ctx['client'], ['certificateId' => $id, 'action' => 'revoke']);
        $this->assertResponseStatusCodeSame(403, 'A teacher is not enough.');

        $this->credentialAction($this->client($ctx['s1']), ['certificateId' => $id, 'action' => 'issue']);
        $this->assertResponseStatusCodeSame(403, 'Neither is the owner of the certificate.');
    }

    public function testCredentialsAreDisabledUnlessThePlatformEnablesThem(): void
    {
        $ctx = $this->bootstrap('cred_off');
        $id = $this->seedCertificate($ctx, $ctx['s1']);

        $this->credentialAction($this->adminClient(), ['certificateId' => $id, 'action' => 'issue']);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCredentialRequestsAreValidatedInOrder(): void
    {
        $ctx = $this->bootstrap('cred_valid');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $this->setSetting('certificate.blockchain_verification_enabled', 'true');
        $admin = $this->adminClient();

        $this->credentialAction($admin, ['certificateId' => 0, 'action' => 'issue']);
        $this->assertResponseStatusCodeSame(400);

        $this->credentialAction($admin, ['certificateId' => 2147483000, 'action' => 'issue']);
        $this->assertResponseStatusCodeSame(404);

        $this->credentialAction($admin, ['certificateId' => $id, 'action' => 'explode']);
        $this->assertResponseStatusCodeSame(400);

        $this->credentialAction($admin, ['certificateId' => $id, 'action' => 'issue']);
        $this->assertResponseStatusCodeSame(409, 'The owner has not approved publication yet.');

        $this->credentialAction($admin, ['certificateId' => $id, 'action' => 'revoke']);
        $this->assertResponseStatusCodeSame(404, 'There is no credential to revoke.');
    }

    public function testAdministratorRevokesAnIssuedCredentialAndWithdrawnConsentRevokesItToo(): void
    {
        $ctx = $this->bootstrap('cred_revoke');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $this->setSetting('certificate.blockchain_verification_enabled', 'true');

        $em = $this->getEntityManager();
        $certificate = $em->getRepository(GradebookCertificate::class)->find($id);
        $credential = new GradebookCertificateCredential($certificate, str_repeat('a', 64), '{}', 'sig', 'key');
        $em->persist($credential);
        $em->flush();
        $credentialId = $credential->getId();

        $data = $this->credentialAction($this->adminClient(), ['certificateId' => $id, 'action' => 'revoke']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('revoked', $data['status']);
        $this->assertSame('/certificates/verify/'.str_repeat('a', 64), $data['verificationUrl']);

        $em->clear();
        $this->assertNotNull($em->getRepository(GradebookCertificateCredential::class)->find($credentialId)->getRevokedAt());
    }

    public function testWithdrawingConsentRevokesTheCredentialsAlreadyIssued(): void
    {
        $ctx = $this->bootstrap('cred_withdraw');
        $id = $this->seedCertificate($ctx, $ctx['s1']);
        $owner = $this->client($ctx['s1']);
        $this->post($owner, '/api/gradebook/certificates/publication-consent', null, ['certificateId' => $id, 'approve' => true]);

        $em = $this->getEntityManager();
        $credential = new GradebookCertificateCredential(
            $em->getRepository(GradebookCertificate::class)->find($id),
            str_repeat('b', 64),
            '{}',
            'sig',
            'key',
        );
        $em->persist($credential);
        $em->flush();
        $credentialId = $credential->getId();

        $this->post($owner, '/api/gradebook/certificates/publication-consent', null, ['certificateId' => $id, 'approve' => false]);

        $this->assertResponseIsSuccessful();
        $em->clear();
        $this->assertNotNull(
            $em->getRepository(GradebookCertificateCredential::class)->find($credentialId)->getRevokedAt(),
            'A public credential must not outlive the owner consent.',
        );
    }
}
