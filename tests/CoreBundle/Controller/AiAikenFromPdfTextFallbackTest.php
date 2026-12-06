<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Ai\PdfTextExtractor;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * "Test from document" must also work for an AI provider that has no document_process service (Grok, ...):
 * the server then extracts the text of the course PDF and sends it to the text provider, like a TXT file.
 *
 * The text provider is a local stub that records what it receives, so no real AI service is contacted.
 */
final class AiAikenFromPdfTextFallbackTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string GENERATE_URI = '/ai/generate_aiken_from_document';
    private const string CONFIG_URI = '/api/exercise/ai-aiken-generator';
    private const string AIKEN_REPLY = "Which planet is the hottest?\nA. Mars\nB. Venus\nC. Jupiter\nD. Saturn\nANSWER: B";

    /**
     * @var resource|null
     */
    private $stubProcess;
    private string $stubDir = '';
    private int $stubPort = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (!(new PdfTextExtractor())->isAvailable()) {
            self::markTestSkipped('The pdftotext binary (poppler-utils) is not installed.');
        }

        $this->startTextProviderStub();

        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('ai_helpers.enable_ai_helpers', 'true');
        $settings->updateSetting('ai_helpers.exercise_generator', 'true');
        $settings->updateSetting('ai_helpers.ai_providers', json_encode([
            'grok' => [
                'api_key' => 'test-key',
                'text' => ['url' => 'http://127.0.0.1:'.$this->stubPort.'/v1/chat/completions', 'model' => 'stub-model'],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->stubProcess)) {
            proc_terminate($this->stubProcess);
            proc_close($this->stubProcess);
        }

        parent::tearDown();
    }

    public function testPdfTextIsSentToTheTextProvider(): void
    {
        $course = $this->createCourse('AI pdf text course');
        $teacher = $this->createTeacherOf($course, 'ai_pdf_text_teacher');
        $fileId = $this->createPdfDocument($course, $teacher, 'solar.pdf', 'text.pdf');

        $response = $this->generate($teacher, $course, $fileId);

        $this->assertResponseIsSuccessful($response->getContent(false));
        $body = $response->toArray();
        self::assertTrue($body['success']);
        self::assertStringContainsString('ANSWER: B', $body['text']);
        self::assertStringContainsString('Venus is the hottest planet', $this->stubRequests());
    }

    public function testScannedPdfIsRefusedWithAClearMessage(): void
    {
        $course = $this->createCourse('AI pdf scanned course');
        $teacher = $this->createTeacherOf($course, 'ai_pdf_scanned_teacher');
        $fileId = $this->createPdfDocument($course, $teacher, 'scan.pdf', 'scanned.pdf');

        $response = $this->generate($teacher, $course, $fileId);

        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('No text could be found in this PDF', $response->getContent(false));
        self::assertSame('', $this->stubRequests(), 'Nothing must be sent to the provider.');
    }

    public function testEncryptedPdfIsRefusedWithAClearMessage(): void
    {
        $course = $this->createCourse('AI pdf encrypted course');
        $teacher = $this->createTeacherOf($course, 'ai_pdf_encrypted_teacher');
        $fileId = $this->createPdfDocument($course, $teacher, 'locked.pdf', 'encrypted.pdf');

        $response = $this->generate($teacher, $course, $fileId);

        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('encrypted or protected', $response->getContent(false));
        self::assertSame('', $this->stubRequests());
    }

    public function testTeacherOfAnotherCourseCannotReadThePdf(): void
    {
        $victimCourse = $this->createCourse('AI pdf victim course');
        $victimTeacher = $this->createTeacherOf($victimCourse, 'ai_pdf_victim_teacher');
        $fileId = $this->createPdfDocument($victimCourse, $victimTeacher, 'victim.pdf', 'text.pdf');

        $attackerCourse = $this->createCourse('AI pdf attacker course');
        $attacker = $this->createTeacherOf($attackerCourse, 'ai_pdf_attacker_teacher');

        // Own course as context, someone else's file: the document must belong to the course.
        $this->generate($attacker, $attackerCourse, $fileId);
        $this->assertResponseStatusCodeSame(403);

        // Someone else's course as context: the caller must be able to edit it.
        $this->generate($attacker, $victimCourse, $fileId);
        $this->assertResponseStatusCodeSame(403);

        self::assertSame('', $this->stubRequests(), 'Nothing must be sent to the provider.');
    }

    public function testDocumentOfAnotherSessionIsRefused(): void
    {
        $course = $this->createCourse('AI pdf session course');
        $teacher = $this->createTeacherOf($course, 'ai_pdf_session_teacher');
        $session = $this->createSession('AI pdf session');
        $fileId = $this->createPdfDocument($course, $teacher, 'session.pdf', 'text.pdf', $session);

        $this->generate($teacher, $course, $fileId);

        $this->assertResponseStatusCodeSame(403);
        self::assertSame('', $this->stubRequests());
    }

    public function testDocumentTabIsOfferedWhenPdfCanBeReadAsText(): void
    {
        $course = $this->createCourse('AI pdf tab course');
        $teacher = $this->createTeacherOf($course, 'ai_pdf_tab_teacher');
        $this->createPdfDocument($course, $teacher, 'tab.pdf', 'text.pdf');

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request('GET', self::CONFIG_URI, [
            'headers' => ['Accept' => 'application/json'],
            'query' => ['cid' => $course->getId()],
        ]);

        $this->assertResponseIsSuccessful($response->getContent(false));
        $config = $response->toArray();
        self::assertSame([['value' => 'grok', 'label' => 'grok (stub-model)']], $config['documentProviders']);
        self::assertTrue($config['documentTextExtraction']);
        self::assertSame(['tab.pdf'], array_column($config['documents'], 'filename'));
    }

    private function generate(User $user, Course $course, int $resourceFileId): ResponseInterface
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('POST', self::GENERATE_URI, [
            'headers' => ['Accept' => 'application/json'],
            'json' => [
                'cid' => $course->getId(),
                'sid' => 0,
                'resource_file_id' => $resourceFileId,
                'nro_questions' => 1,
                'quiz_name' => 'Solar system',
                'language' => 'en',
                'question_type' => 'multiple_choice',
                'ai_provider' => 'grok',
            ],
        ]);
    }

    private function createTeacherOf(Course $course, string $username): User
    {
        $teacher = $this->createUser($username, '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $em = $this->getEntityManager();
        $em->persist(
            (new CCourseSetting())
                ->setCId((int) $course->getId())
                ->setVariable('exercise_generator')
                ->setValue('true')
                ->setTitle('exercise_generator')
                ->setCategory('ai_helpers')
        );
        $em->flush();

        return $teacher;
    }

    private function createPdfDocument(Course $course, User $creator, string $title, string $fixture, ?Session $session = null): int
    {
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle($title)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($creator)
            ->addCourseLink($course, $session)
        ;

        /** @var CDocumentRepository $repository */
        $repository = self::getContainer()->get(CDocumentRepository::class);
        $repository->create($document);
        $repository->addFileFromString(
            $document,
            $title,
            'application/pdf',
            (string) file_get_contents(__DIR__.'/../Service/Ai/Fixtures/pdf/'.$fixture),
            true
        );

        return (int) $document->getResourceNode()->getFirstResourceFile()->getId();
    }

    private function stubRequests(): string
    {
        $file = $this->stubDir.'/requests.log';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    private function startTextProviderStub(): void
    {
        $this->stubDir = sys_get_temp_dir().'/chamilo_ai_stub_'.bin2hex(random_bytes(6));
        mkdir($this->stubDir, 0700);

        file_put_contents($this->stubDir.'/router.php', '<?php
file_put_contents(__DIR__."/requests.log", file_get_contents("php://input")."\n", FILE_APPEND);
header("Content-Type: application/json");
echo json_encode(["choices" => [["message" => ["content" => '.var_export(self::AIKEN_REPLY, true).'], "finish_reason" => "stop"]], "usage" => ["prompt_tokens" => 1, "completion_tokens" => 1, "total_tokens" => 2]]);
');

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->stubPort = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $this->stubProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$this->stubPort, $this->stubDir.'/router.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );

        for ($i = 0; $i < 50; ++$i) {
            if (@fsockopen('127.0.0.1', $this->stubPort)) {
                return;
            }
            usleep(100000);
        }

        self::fail('The text provider stub did not start.');
    }
}
