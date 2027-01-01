<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

use const JSON_THROW_ON_ERROR;

/**
 * The course copy takes everything of the source course, unpublished items included, so the right to
 * view a course (a learner, or anybody signed in for a course open to the platform) is not enough to
 * pick it as the source: only someone who teaches it may, as in 1.11.x.
 */
class CourseMaintenanceCopySourceAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const DRAFT_TITLE = 'copy-source-draft.txt';

    public function testALearnerOfTheSourceCourseCannotListItsResources(): void
    {
        [$client, $teacher, $destination, $source] = $this->setUpCourses(Course::REGISTERED);
        $source->addUserAsStudent($teacher);
        self::getContainer()->get(CourseRepository::class)->update($source);

        $client->loginUser($teacher);
        $this->request($client, 'GET', $destination, '/copy/resources?sourceCourseId='.$source->getCode());

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testACourseOpenToThePlatformCannotBeCopiedByAnyTeacher(): void
    {
        [$client, $teacher, $destination, $source] = $this->setUpCourses(Course::OPEN_PLATFORM);

        $client->loginUser($teacher);
        $this->request($client, 'GET', $destination, '/copy/resources?sourceCourseId='.$source->getCode());
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->request($client, 'POST', $destination, '/copy/execute', [
            'sourceCourseId' => $source->getCode(),
            'copyOption' => 'full_copy',
            'sameFileNameOption' => 2,
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testALearnerOfTheSourceCourseDoesNotGetItAsCopySource(): void
    {
        [$client, $teacher, $destination, $source] = $this->setUpCourses(Course::REGISTERED);
        $source->addUserAsStudent($teacher);
        self::getContainer()->get(CourseRepository::class)->update($source);

        $client->loginUser($teacher);
        $this->request($client, 'GET', $destination, '/copy/options');

        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($source->getCode(), (string) $client->getResponse()->getContent());
    }

    public function testATeacherOfBothCoursesCopiesTheUnpublishedContent(): void
    {
        [$client, $teacher, $destination, $source] = $this->setUpCourses(Course::REGISTERED);
        $source->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($source);

        $client->loginUser($teacher);
        $this->request($client, 'GET', $destination, '/copy/options');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($source->getCode(), (string) $client->getResponse()->getContent());

        $this->request($client, 'GET', $destination, '/copy/resources?sourceCourseId='.$source->getCode());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(self::DRAFT_TITLE, (string) $client->getResponse()->getContent());
    }

    public function testAnAdminCopiesFromAnyCourse(): void
    {
        [$client, , $destination, $source] = $this->setUpCourses(Course::REGISTERED);

        $client->loginUser($this->getAdmin());
        $this->request($client, 'GET', $destination, '/copy/resources?sourceCourseId='.$source->getCode());

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(self::DRAFT_TITLE, (string) $client->getResponse()->getContent());
    }

    /**
     * A teacher of the destination course, and a source course taught by someone else that holds an
     * unpublished document.
     *
     * @return array{0: KernelBrowser, 1: User, 2: Course, 3: Course}
     */
    private function setUpCourses(int $sourceVisibility): array
    {
        $client = static::createClient();
        Container::setContainer(self::getContainer());
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $teacher = $this->createUser('cm_copy_teacher');
        $owner = $this->createUser('cm_copy_owner');

        $destination = $this->createCourse('CM copy destination');
        $destination->addUserAsTeacher($teacher);
        $courseRepo->update($destination);

        $source = $this->createCourse('CM copy source');
        $source->setVisibility($sourceVisibility);
        $source->addUserAsTeacher($owner);
        $courseRepo->update($source);

        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        // On this branch the builder takes the first document node of the course as the documents root, and
        // leaves it out of the copy: put the draft two levels down.
        $parent = $source;
        foreach (['root', 'lessons'] as $folderTitle) {
            $folder = (new CDocument())
                ->setFiletype('folder')
                ->setTitle($folderTitle)
                ->setTemplate(false)
                ->setReadonly(false)
                ->setParent($parent)
                ->setCreator($owner)
                ->addCourseLink($source)
            ;
            $documentRepo->create($folder);
            $parent = $folder;
        }

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle(self::DRAFT_TITLE)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($parent)
            ->setCreator($owner)
            ->addCourseLink($source, null, null, ResourceLink::VISIBILITY_DRAFT)
        ;

        $documentRepo->create($document);
        $documentRepo->addFileFromString($document, self::DRAFT_TITLE, 'text/plain', 'unpublished', true);

        return [$client, $teacher, $destination, $source];
    }

    private function request(KernelBrowser $client, string $method, Course $destination, string $path, array $payload = []): void
    {
        $separator = str_contains($path, '?') ? '&' : '?';
        $client->request(
            $method,
            '/course_maintenance/'.$destination->getResourceNode()->getId().$path.$separator.'cid='.$destination->getId().'&sid=0&gid=0',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            'GET' === $method ? null : json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }
}
