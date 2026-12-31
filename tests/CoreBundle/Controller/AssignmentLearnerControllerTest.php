<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CAssignmentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * What main/work/student_work.php did: the submissions of one learner in the whole course.
 */
final class AssignmentLearnerControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private Course $course;
    private User $teacher;
    private User $learner;
    private User $classmate;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $suffix = bin2hex(random_bytes(4));
        $this->teacher = $this->createUser('alcteacher'.$suffix, '', '', 'ROLE_TEACHER');
        $this->learner = $this->createUser('alclearner'.$suffix, '', '', 'ROLE_STUDENT');
        $this->classmate = $this->createUser('alcclassmate'.$suffix, '', '', 'ROLE_STUDENT');
        $this->course = $this->createCourse('ALC '.$suffix);
        $this->course->addUserAsTeacher($this->teacher)->addUserAsStudent($this->learner)->addUserAsStudent($this->classmate);
        $this->getEntityManager()->flush();
    }

    public function testTheTeacherSeesDownloadsAndDeletesTheSubmissionsOfOneLearner(): void
    {
        $essay = $this->work('Essay', $this->teacher);
        $report = $this->work('Report', $this->teacher);
        $files = self::getContainer()->get(CAssignmentRepository::class);
        foreach ([[$essay, $this->learner, 'one.txt'], [$report, $this->learner, 'one.txt'], [$essay, $this->classmate, 'other.txt']] as [$assignment, $user, $name]) {
            $files->addFileFromString($this->work($name, $user, $assignment), $name, 'text/plain', 'by '.$user->getUsername(), true);
        }

        $this->client->loginUser($this->teacher);
        $data = $this->list($this->learner);
        $this->assertEqualsCanonicalizing(['Essay', 'Report'], array_column($data['items'], 'assignmentTitle'));
        $this->assertSame([null, null], array_column($data['items'], 'score'));
        $this->assertSame([true, true], array_column($data['items'], 'hasFile'));

        $this->client->request('GET', $this->url($this->learner, '/export.pdf'));
        self::assertResponseIsSuccessful();
        $this->assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', $this->url($this->learner, '/files.zip'));
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $path = tempnam(sys_get_temp_dir(), 'alc');
        file_put_contents($path, (string) $this->client->getInternalResponse()->getContent());
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        $this->assertSame(2, $zip->numFiles, 'both files, although they have the same name');
        $this->assertSame('by '.$this->learner->getUsername(), $zip->getFromIndex(0));
        $zip->close();
        unlink($path);

        $this->client->request('DELETE', $this->url($this->learner, '/submissions'), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        $this->assertSame(['deleted' => 2, 'locked' => 0], json_decode((string) $this->client->getResponse()->getContent(), true));
        $this->assertSame([], $this->list($this->learner)['items']);
        $this->assertCount(1, $this->list($this->classmate)['items'], 'the classmate keeps theirs');
    }

    public function testOnlyTheTeachersOfTheCourse(): void
    {
        $this->work('one.txt', $this->learner, $this->work('Essay', $this->teacher));
        $stranger = $this->createUser('alcstranger'.bin2hex(random_bytes(4)), '', '', 'ROLE_TEACHER');
        foreach ([$this->learner, $this->classmate, $stranger] as $user) {
            $this->client->loginUser($user);
            foreach ([['GET', ''], ['GET', '/export.pdf'], ['GET', '/files.zip'], ['DELETE', '/submissions']] as [$method, $page]) {
                $this->client->request($method, $this->url($this->learner, $page), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
                self::assertResponseStatusCodeSame(403, $user->getUsername().' '.$page);
            }
        }

        $this->client->loginUser($this->teacher);
        $this->client->request('GET', $this->url($stranger));
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheSettingsBlockTheEditionOfTheAssignmentsAndTheirDocuments(): void
    {
        $assignment = $this->work('Essay', $this->teacher);
        $document = (new CDocument())->setTitle('Guide')->setFiletype('file')->setParent($this->course)->setCreator($this->teacher)->addCourseLink($this->course);
        $this->getEntityManager()->persist($document);
        $this->getEntityManager()->flush();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('work.block_assignment_edition', 'true');
        $settings->updateSetting('work.block_assignment_add_documents', 'true');
        $edit = fn (): int => $this->send('PATCH', '/api/c_assignments/'.$assignment->getIid(), 'application/merge-patch+json', '{"title": "New title"}');
        $add = fn (): int => $this->send('POST', '/api/c_assignment_rel_documents', 'application/ld+json', '{"publication": "/api/c_assignments/'.$assignment->getIid().'", "document": "/api/documents/'.$document->getIid().'"}');

        $this->client->loginUser($this->teacher);
        $this->assertSame(403, $edit());
        $this->assertSame(403, $add());
        $this->client->loginUser($this->getAdmin());
        $this->assertSame(200, $edit(), 'an administrator still edits them');

        $settings->updateSetting('work.block_assignment_edition', 'false');
        $settings->updateSetting('work.block_assignment_add_documents', 'false');
        $this->client->loginUser($this->teacher);
        $this->assertSame(200, $edit());
        $this->assertSame(201, $add());
    }

    private function work(string $title, User $user, ?CAssignment $assignment = null): CAssignment
    {
        $work = (new CAssignment())
            ->setTitle($title)
            ->setParent($assignment ?? $this->course)
            ->setFiletype(null === $assignment ? 'folder' : 'file')
            ->setCreator($user)
            ->setUser($user)
            ->setActive(1)
            ->setAccepted(true)
            ->setSentDate(new DateTime())
            ->addCourseLink($this->course)
        ;
        if (null !== $assignment) {
            $work->setPublicationParent($assignment);
        }
        $em = $this->getEntityManager();
        $em->persist($work);
        $em->flush();

        return $work;
    }

    private function url(User $user, string $page = ''): string
    {
        return '/assignments/learners/'.$user->getId().$page.'?cid='.$this->course->getId();
    }

    /**
     * @return array<string, mixed>
     */
    private function list(User $user): array
    {
        $this->client->request('GET', $this->url($user));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function send(string $method, string $url, string $type, string $content): int
    {
        $this->client->request($method, $url.'?cid='.$this->course->getId(), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => $type], content: $content);

        return $this->client->getResponse()->getStatusCode();
    }
}
