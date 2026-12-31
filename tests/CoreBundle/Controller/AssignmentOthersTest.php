<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * What main/work/work_list_others.php did, and work.assignment_prevent_duplicate_upload.
 */
final class AssignmentOthersTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private Course $course;
    private User $teacher;
    private User $learner;
    private User $ana;
    private User $zoe;
    private CAssignment $assignment;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $suffix = bin2hex(random_bytes(4));
        $this->teacher = $this->createUser('aoteacher'.$suffix, '', '', 'ROLE_TEACHER');
        $this->learner = $this->createUser('aolearner'.$suffix, '', '', 'ROLE_STUDENT');
        $this->ana = $this->createUser('aoana'.$suffix, '', '', 'ROLE_STUDENT')->setFirstname('Ana');
        $this->zoe = $this->createUser('aozoe'.$suffix, '', '', 'ROLE_STUDENT')->setFirstname('Zoe');
        $this->course = $this->createCourse('AO '.$suffix)->setShowScore(0);
        $this->course->addUserAsTeacher($this->teacher)->addUserAsStudent($this->learner)->addUserAsStudent($this->ana)->addUserAsStudent($this->zoe);
        $this->assignment = $this->work('Essay', $this->teacher)->setQualification(20)->setAllowTextAssignment(0);
        $settings = (new CAssignmentSettings())->setPublication($this->assignment);
        $this->assignment->setAssignment($settings);
        $this->getEntityManager()->persist($settings);
        $this->getEntityManager()->flush();
    }

    public function testALearnerSeesWhatTheOthersHandedInWhenTheCourseShowsIt(): void
    {
        $this->work('zoe.txt', $this->zoe, $this->assignment)->setQualification(15)->setQualificatorId((int) $this->teacher->getId());
        $this->work('ana.txt', $this->ana, $this->assignment);
        $this->work('mine.txt', $this->learner, $this->assignment);
        $this->work('refused.txt', $this->ana, $this->assignment)->setAccepted(false);
        $this->work('deleted.txt', $this->ana, $this->assignment)->setActive(2);
        $this->work('hidden.txt', $this->ana, $this->assignment)->getFirstResourceLink()?->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        $this->getEntityManager()->flush();

        $this->client->loginUser($this->learner);
        $this->assertTrue($this->json('/assignments/student')['othersVisible']);
        $data = $this->json($this->others(), ['sort' => 'firstname']);
        $this->assertSame(2, $data['total']);
        $this->assertSame(['ana.txt', 'zoe.txt'], array_column($data['items'], 'title'));
        $this->assertSame([false, true], array_column($data['items'], 'reviewed'));
        $this->assertEquals([null, 15], array_column($data['items'], 'score'));
        $this->assertSame(['zoe.txt', 'ana.txt'], array_column($this->json($this->others(), ['sort' => 'title', 'direction' => 'desc'])['items'], 'title'));
        $page = $this->json($this->others(), ['sort' => 'firstname', 'page' => 2, 'itemsPerPage' => 1]);
        $this->assertSame([2, ['zoe.txt']], [$page['total'], array_column($page['items'], 'title')]);
        $this->json('/api/c_assignments/'.$data['items'][0]['id']);

        $this->client->loginUser($this->createUser('aostranger'.bin2hex(random_bytes(4)), '', '', 'ROLE_STUDENT'));
        $this->json($this->others(), status: 403);
    }

    public function testNobodySeesThemWhenTheCourseKeepsThemForTheTeachers(): void
    {
        $this->work('ana.txt', $this->ana, $this->assignment);
        $this->course->setShowScore(1);
        $this->getEntityManager()->flush();

        $this->client->loginUser($this->learner);
        $this->assertFalse($this->json('/assignments/student')['othersVisible']);
        $this->json($this->others(), status: 403);
    }

    public function testTheSameFileIsNotSentTwice(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('work.assignment_prevent_duplicate_upload', 'true');
        $this->client->loginUser($this->learner);
        $this->assertSame(201, $this->submit('essay.txt'));
        $this->assertSame(422, $this->submit('essay.txt'));
        $this->assertStringContainsString('already sent this file', (string) $this->client->getResponse()->getContent());
        $this->assertSame(422, $this->submit('essay.txt', 'Another title'), 'whatever its title');
        $this->assertSame(201, $this->submit('essay2.txt'));

        $settings->updateSetting('work.assignment_prevent_duplicate_upload', 'false');
        $this->assertSame(201, $this->submit('essay.txt'));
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

    private function submit(string $name, ?string $title = null): int
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ao');
        file_put_contents($path, 'Some plain text');
        $this->client->request(
            'POST',
            $this->url('/api/c_assignments/upload'),
            ['title' => $title ?? $name, 'filetype' => 'file', 'parentId' => (string) $this->assignment->getIid()],
            ['uploadFile' => new UploadedFile($path, $name, null, null, true)],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/ld+json'],
        );

        return $this->client->getResponse()->getStatusCode();
    }

    private function others(): string
    {
        return '/assignments/'.$this->assignment->getIid().'/submissions/others';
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
