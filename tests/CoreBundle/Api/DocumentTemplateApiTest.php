<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Templates;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class DocumentTemplateApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string ENDPOINT = '/api/document-templates';
    private const string CONTENT = '<h1>Document template regression</h1>';

    public function testTeacherCanCreateReadUseAndDeleteTemplateWithoutDeletingDocument(): void
    {
        $context = $this->prepare();
        $query = $context['query'];
        $documentId = $context['documentId'];
        $teacher = $context['teacher'];
        $statusUrl = self::ENDPOINT.'/'.$documentId.'/is-template'.$query;
        $this->assertFalse($this->getDocumentTemplateStatus($teacher, $statusUrl));

        $this->createTemplate($teacher, $query, $documentId, 'B28 template');
        $this->assertResponseStatusCodeSame(204);
        $this->assertTrue($this->getDocumentTemplateStatus($teacher, $statusUrl));
        $this->assertTemplateState($documentId, 1, true);

        $catalog = $this->catalog($teacher, $query);
        $created = array_values(array_filter($catalog, static fn (array $row): bool => 'B28 template' === $row['title']));
        self::assertCount(1, $created);
        self::assertStringContainsString(self::CONTENT, $created[0]['content']);
        self::assertNotEmpty($created[0]['image']);

        // Duplicate requests cannot silently create duplicate template records.
        $this->createTemplate($teacher, $query, $documentId, 'Duplicate template');
        $this->assertResponseStatusCodeSame(409);
        $this->assertTemplateState($documentId, 1, true);

        $this->createClientWithCredentials($teacher)->request('DELETE', self::ENDPOINT.'/'.$documentId.$query);
        $this->assertResponseStatusCodeSame(204);
        $this->assertFalse($this->getDocumentTemplateStatus($teacher, $statusUrl));
        $this->assertTemplateState($documentId, 0, false);
        self::assertNotContains('B28 template', array_column($this->catalog($teacher, $query), 'title'));
    }

    public function testCourseContextCannotBeUsedToReadOrMutateForeignDocumentEvenForTeacherOfBothCourses(): void
    {
        $context = $this->prepare();
        $teacher = $context['teacher'];
        $query = $context['query'];
        $foreignId = $context['foreignDocumentId'];
        $foreignQuery = $context['foreignQuery'];

        // The same teacher legitimately teaches both courses. The current course still has
        // to match the document, independently of the teacher's rights in the other course.
        $this->createTemplate($teacher, $query, $foreignId, 'Wrong course', ['cid' => $context['foreignCourseId']]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertTemplateState($foreignId, 0, false);

        $this->createTemplate($teacher, $foreignQuery, $foreignId, 'Foreign template');
        $this->assertResponseStatusCodeSame(204);
        $this->assertTemplateState($foreignId, 1, true);

        $this->createClientWithCredentials($teacher)->request('GET', self::ENDPOINT.'/'.$foreignId.'/is-template'.$query);
        $this->assertResponseStatusCodeSame(403);
        $this->createClientWithCredentials($teacher)->request('DELETE', self::ENDPOINT.'/'.$foreignId.$query);
        $this->assertResponseStatusCodeSame(403);
        $this->assertTemplateState($foreignId, 1, true);
        self::assertNotContains('Foreign template', array_column($this->catalog($teacher, $query), 'title'));
        self::assertContains('Foreign template', array_column($this->catalog($teacher, $foreignQuery), 'title'));

        // A historical inconsistent template row must not leak foreign document contents either.
        $em = $this->getEntityManager();
        $inconsistent = (new Templates())
            ->setTitle('Inconsistent foreign template')
            ->setDescription('')
            ->setRefDoc($foreignId)
            ->setCourse($em->find(Course::class, $context['courseId']))
            ->setUser($em->find(User::class, $context['teacherId']))
        ;
        $em->persist($inconsistent);
        $em->flush();
        self::assertNotContains('Inconsistent foreign template', array_column($this->catalog($teacher, $query), 'title'));
    }

    public function testLearnerAndUnauthenticatedRequestsCannotManageTemplatesAndInvalidImagesAreRejected(): void
    {
        $context = $this->prepare();
        $teacher = $context['teacher'];
        $learner = $context['learner'];
        $query = $context['query'];
        $documentId = $context['documentId'];
        $statusUrl = self::ENDPOINT.'/'.$documentId.'/is-template'.$query;

        $this->createTemplate($teacher, $query, $documentId, 'Invalid thumbnail', [], false);
        $this->assertResponseStatusCodeSame(400);
        $this->assertTemplateState($documentId, 0, false);

        $this->createTemplate($learner, $query, $documentId, 'Unauthorized template');
        $this->assertResponseStatusCodeSame(403);
        $this->assertTemplateState($documentId, 0, false);

        $this->createTemplate($teacher, $query, $documentId, 'Readable template');
        $this->assertResponseStatusCodeSame(204);
        self::assertContains('Readable template', array_column($this->catalog($learner, $query), 'title'));
        $this->createClientWithCredentials($learner)->request('GET', $statusUrl);
        $this->assertResponseStatusCodeSame(403);
        $this->createClientWithCredentials($learner)->request('DELETE', self::ENDPOINT.'/'.$documentId.$query);
        $this->assertResponseStatusCodeSame(403);

        foreach ([['GET', self::ENDPOINT.$query], ['GET', $statusUrl], ['DELETE', self::ENDPOINT.'/'.$documentId.$query]] as [$method, $url]) {
            $response = self::createClient()->request($method, $url, ['headers' => ['Accept' => 'application/json']]);
            self::assertContains($response->getStatusCode(), [401, 403]);
        }
        $response = self::createClient()->request('POST', self::ENDPOINT.$query, $this->uploadOptions($documentId, 'Anonymous template'));
        self::assertContains($response->getStatusCode(), [401, 403]);
        $this->assertTemplateState($documentId, 1, true);
    }

    public function testSessionTemplateDoesNotLeakIntoBaseCourseAndBaseDocumentIsNotEditedFromSession(): void
    {
        $context = $this->prepare();
        $teacher = $context['teacher'];
        $baseQuery = $context['query'];
        $sessionQuery = $context['sessionQuery'];
        $baseDocument = $context['documentId'];
        $sessionDocument = $context['sessionDocumentId'];

        $this->createTemplate($context['coach'], $sessionQuery, $sessionDocument, 'Session-only coach');
        $this->assertResponseStatusCodeSame(403);
        $this->assertTemplateState($sessionDocument, 0, false);
        $this->createTemplate($teacher, $sessionQuery, $baseDocument, 'Wrong session');
        $this->assertResponseStatusCodeSame(403);
        $this->assertTemplateState($baseDocument, 0, false);
        $this->createTemplate($teacher, $baseQuery, $sessionDocument, 'Wrong base course');
        $this->assertResponseStatusCodeSame(403);
        $this->assertTemplateState($sessionDocument, 0, false);

        $this->createTemplate($teacher, $sessionQuery, $sessionDocument, 'Session template');
        $this->assertResponseStatusCodeSame(204);
        $this->assertTemplateState($sessionDocument, 1, true);
        self::assertContains('Session template', array_column($this->catalog($teacher, $sessionQuery), 'title'));
        self::assertNotContains('Session template', array_column($this->catalog($teacher, $baseQuery), 'title'));

        $this->createClientWithCredentials($teacher)->request('DELETE', self::ENDPOINT.'/'.$sessionDocument.$baseQuery);
        $this->assertResponseStatusCodeSame(403);
        $this->assertTemplateState($sessionDocument, 1, true);
        $this->createClientWithCredentials($teacher)->request('DELETE', self::ENDPOINT.'/'.$sessionDocument.$sessionQuery);
        $this->assertResponseStatusCodeSame(204);
        $this->assertTemplateState($sessionDocument, 0, false);
    }

    /**
     * @var list<string>
     */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function prepare(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $teacher = $this->createUser('template_teacher_'.$suffix);
        $learner = $this->createUser('template_learner_'.$suffix);
        $coach = $this->createUser('template_coach_'.$suffix);
        $course = $this->createCourse('Template A '.$suffix);
        $foreignCourse = $this->createCourse('Template B '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $foreignCourse->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $foreignCourse->addUserAsTeacher($teacher);
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $courseRepo->update($course);
        $courseRepo->update($foreignCourse);
        $session = (new Session())
            ->setTitle('Template session '.$suffix)
            ->addAccessUrl($this->getAccessUrl())
            ->addGeneralCoach($teacher)
            ->addGeneralCoach($coach)
            ->addCourse($course)
        ;
        $session->addUserInCourse(Session::STUDENT, $learner, $course);
        self::getContainer()->get(SessionRepository::class)->update($session);

        $document = $this->createDocument($course, $teacher, 'base.html');
        $foreign = $this->createDocument($foreignCourse, $teacher, 'foreign.html');
        $sessionDocument = $this->createDocument($course, $teacher, 'session.html', $session);
        $query = '?cid='.$course->getId().'&sid=0&gid=0';
        $foreignQuery = '?cid='.$foreignCourse->getId().'&sid=0&gid=0';
        $sessionQuery = '?cid='.$course->getId().'&sid='.$session->getId().'&gid=0';
        $context = [
            'documentId' => (int) $document->getIid(),
            'foreignDocumentId' => (int) $foreign->getIid(),
            'sessionDocumentId' => (int) $sessionDocument->getIid(),
            'foreignCourseId' => (int) $foreignCourse->getId(),
            'courseId' => (int) $course->getId(),
            'teacherId' => (int) $teacher->getId(),
            'query' => $query,
            'foreignQuery' => $foreignQuery,
            'sessionQuery' => $sessionQuery,
        ];
        $context['teacher'] = $this->getUserTokenFromUser($teacher);
        $context['learner'] = $this->getUserTokenFromUser($learner);
        $context['coach'] = $this->getUserTokenFromUser($coach);

        return $context;
    }

    private function createDocument(Course $course, User $teacher, string $name, ?Session $session = null): CDocument
    {
        $path = $this->temporaryFile();
        file_put_contents($path, '<!doctype html><html><body>'.self::CONTENT.'</body></html>');
        $document = (new CDocument())
            ->setTitle($name)
            ->setFiletype('file')
            ->setParent($course)
            ->setCreator($teacher)
            ->setUploadFile(new UploadedFile($path, $name, 'text/html', null, true))
            ->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CDocumentRepository::class)->create($document);

        return $document;
    }

    private function temporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'document-template-');
        self::assertNotFalse($path);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function createTemplate(string $token, string $query, int $documentId, string $title, array $parameters = [], bool $validImage = true): void
    {
        $this->createClientWithCredentials($token)->request('POST', self::ENDPOINT.$query, $this->uploadOptions($documentId, $title, $parameters, $validImage));
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function uploadOptions(int $documentId, string $title, array $parameters = [], bool $validImage = true): array
    {
        $path = $this->temporaryFile();
        if ($validImage) {
            self::assertTrue(copy(\dirname(__DIR__).'/fixtures/logo.png', $path));
        } else {
            file_put_contents($path, '<html>Not an image</html>');
        }

        return [
            'headers' => ['Content-Type' => 'multipart/form-data', 'Accept' => 'application/json'],
            'extra' => [
                'parameters' => array_merge(['title' => $title, 'refDoc' => (string) $documentId], $parameters),
                'files' => ['thumbnail' => new UploadedFile($path, 'thumbnail.png', 'image/png', null, true)],
            ],
        ];
    }

    private function getDocumentTemplateStatus(string $token, string $url): bool
    {
        $response = $this->createClientWithCredentials($token)->request('GET', $url);
        $this->assertResponseStatusCodeSame(200);

        return $response->toArray()['isTemplate'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function catalog(string $token, string $query): array
    {
        $response = $this->createClientWithCredentials($token)->request('GET', self::ENDPOINT.$query);
        $this->assertResponseStatusCodeSame(200);

        return $response->toArray()['templates'];
    }

    private function assertTemplateState(int $documentId, int $count, bool $flag): void
    {
        $em = $this->getEntityManager();
        $em->clear();
        self::assertSame($count, $em->getRepository(Templates::class)->count(['refDoc' => $documentId]));
        $document = $em->find(CDocument::class, $documentId);
        self::assertInstanceOf(CDocument::class, $document);
        self::assertSame($flag, $document->isTemplate());
    }
}
