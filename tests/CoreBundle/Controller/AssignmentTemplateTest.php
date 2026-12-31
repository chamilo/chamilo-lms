<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentComment;
use Chamilo\CourseBundle\Entity\CAssignmentRelDocument;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CAssignmentRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * What the legacy lists of a learner had: the answers to the documents of an assignment (upload_from_template.php),
 * and the feedback and the last upload of each assignment.
 */
final class AssignmentTemplateTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private Course $course;
    private User $teacher;
    private User $learner;
    private User $ana;
    private CAssignment $assignment;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $suffix = bin2hex(random_bytes(4));
        $this->teacher = $this->createUser('aoteacher'.$suffix, '', '', 'ROLE_TEACHER');
        $this->learner = $this->createUser('aolearner'.$suffix, '', '', 'ROLE_STUDENT');
        $this->ana = $this->createUser('aoana'.$suffix, '', '', 'ROLE_STUDENT')->setFirstname('Ana');
        $this->course = $this->createCourse('AO '.$suffix)->setShowScore(1);
        $this->course->addUserAsTeacher($this->teacher)->addUserAsStudent($this->learner)->addUserAsStudent($this->ana);
        $this->assignment = $this->work('Essay', $this->teacher)->setQualification(20)->setAllowTextAssignment(0);
        $settings = (new CAssignmentSettings())->setPublication($this->assignment);
        $this->assignment->setAssignment($settings);
        $this->getEntityManager()->persist($settings);
        $this->getEntityManager()->flush();
    }

    public function testALearnerAnswersFromADocumentOfTheAssignment(): void
    {
        $sheet = $this->document('sheet.html', '<html><body><p>Question <strong>1</strong></p><script>alert(1)</script></body></html>');
        $guide = $this->document('guide.pdf', '%PDF-1.4');
        $foreign = $this->document('foreign.html', '<p>Secret</p>', false);
        // Creating the course renames its node after its first children are saved.
        $courseNode = $this->course->getResourceNode();
        $assignmentNode = $this->assignment->getResourceNode();
        $this->getEntityManager()->refresh($courseNode);
        $this->getEntityManager()->getConnection()->update('resource_node', ['path' => $courseNode->getPath().'Essay-'.$assignmentNode->getId().'/'], ['id' => $assignmentNode->getId()]);
        $this->getEntityManager()->clear();
        $path = '/assignments/'.$this->assignment->getIid();

        $this->client->loginUser($this->learner);
        $template = $this->json($path.'/templates/'.$sheet);
        $this->assertStringContainsString('_sheet_'.gmdate('Y-m-d'), $template['title']);
        $this->assertSame('<p>Question <strong>1</strong></p>', trim($template['html']));
        $this->assertSame('', $this->json($path.'/templates/'.$guide)['html']);
        $this->json($path.'/templates/'.$foreign, status: 404);
        $this->assertSame([], $this->json($path.'/submissions')['answeredDocuments']);

        $this->assertSame(422, $this->submit('answer.txt', $foreign));
        $this->assertSame(201, $this->submit('answer.txt', $sheet));
        $this->assertSame([$sheet], $this->json($path.'/submissions')['answeredDocuments']);

        $this->client->loginUser($this->ana);
        $this->assertSame([], $this->json($path.'/submissions')['answeredDocuments']);
        $this->client->loginUser($this->createUser('atstranger'.bin2hex(random_bytes(4)), '', '', 'ROLE_STUDENT'));
        $this->json($path.'/templates/'.$sheet, status: 403);
    }

    public function testTheListShowsTheFeedbackAndTheLastUploadOfTheLearner(): void
    {
        $first = $this->work('first.txt', $this->learner, $this->assignment)->setSentDate(new DateTime('-2 days'))->setQualification(12);
        $last = $this->work('last.txt', $this->learner, $this->assignment)->setQualification(15);
        $theirs = $this->work('theirs.txt', $this->ana, $this->assignment);
        foreach ([[$first, false], [$last, false], [$last, true], [$theirs, false]] as [$submission, $teacherOnly]) {
            $comment = (new CAssignmentComment())->setComment('Well done')->setPublication($submission)->setUser($this->teacher)->setTeacherOnly($teacherOnly)->setParent($submission)->setCreator($this->teacher);
            $this->getEntityManager()->persist($comment);
        }
        $this->getEntityManager()->flush();
        $latest = fn (): ?array => $this->json('/assignments/student')['hydra:member'][0]['latestSubmission'];

        $this->client->loginUser($this->learner);
        $this->assertSame($last->getIid(), $latest()['id']);
        $this->assertEquals([15, 2], [$latest()['score'], $latest()['comments']], 'without the comments for the teachers');
        $this->client->loginUser($this->ana);
        $this->assertSame([$theirs->getIid(), 1], [$latest()['id'], $latest()['comments']]);
    }

    public function testALearnerEditsATextThatWasWrittenOnline(): void
    {
        $this->getEntityManager()->persist((new CCourseSetting())->setCId((int) $this->course->getId())->setVariable('student_delete_own_publication')->setTitle('student_delete_own_publication')->setCategory('work')->setValue('1'));
        $repo = self::getContainer()->get(CAssignmentRepository::class);
        $online = $this->work('Text.html', $this->learner, $this->assignment)->setDescription('<p>First</p>');
        $repo->addFileFromString($online, 'Text.html', 'text/html', '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><p>First</p></body></html>', true);
        $uploaded = $this->work('Page.html', $this->learner, $this->assignment);
        $repo->addFileFromString($uploaded, 'Page.html', 'text/html', '<html><body>Uploaded</body></html>', true);
        $this->getEntityManager()->flush();

        $this->client->loginUser($this->learner);
        $this->assertSame([true, true], array_column($this->json('/assignments/'.$this->assignment->getIid().'/submissions')['hydra:member'], 'canEdit'));
        foreach ([$online, $uploaded] as $submission) {
            $this->client->request('PATCH', $this->url('/assignments/submissions/'.$submission->getIid().'/edit'), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], content: '{"title":"New","description":"<p>Second</p><script>alert(1)</script>"}');
            self::assertResponseIsSuccessful();
            $submission = $repo->find($submission->getIid());
            $this->assertSame(['New', '<p>Second</p>'], [$submission->getTitle(), $submission->getDescription()]);
        }
        $this->assertStringContainsString('<body><p>Second</p></body>', $repo->getResourceFileContent($repo->find($online->getIid())), 'the teachers read the file');
        $this->assertStringContainsString('Uploaded', $repo->getResourceFileContent($repo->find($uploaded->getIid())), 'an uploaded file is never touched');
    }

    private function document(string $name, string $content, bool $added = true): int
    {
        $em = $this->getEntityManager();
        $document = (new CDocument())->setTitle($name)->setFiletype('file')->setParent($this->course)->setCreator($this->teacher)->addCourseLink($this->course);
        $em->persist($document);
        $em->flush();
        self::getContainer()->get(CDocumentRepository::class)->addFileFromString($document, $name, 'text/html', $content, true);
        if ($added) {
            $em->persist((new CAssignmentRelDocument())->setPublication($this->assignment)->setDocument($document));
            $em->flush();
        }

        return (int) $document->getIid();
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
        $this->getEntityManager()->persist($work);
        $this->getEntityManager()->flush();

        return $work;
    }

    private function submit(string $name, int $documentId = 0): int
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ao');
        file_put_contents($path, 'Some plain text');
        $this->client->request(
            'POST',
            $this->url('/api/c_assignments/upload'),
            ['title' => $name, 'filetype' => 'file', 'parentId' => (string) $this->assignment->getIid(), 'documentId' => (string) $documentId],
            ['uploadFile' => new UploadedFile($path, $name, null, null, true)],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/ld+json'],
        );

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function json(string $path, array $query = [], int $status = 200): array
    {
        $this->client->request('GET', $this->url($path, $query));
        self::assertResponseStatusCodeSame($status);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function url(string $path, array $query = []): string
    {
        return $path.'?'.http_build_query(['cid' => $this->course->getId()] + $query);
    }
}
