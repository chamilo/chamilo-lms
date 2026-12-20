<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Branch;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\Room;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * The room and category controls are not merely descriptive: their selections
 * must be persisted on the new course, and must never allow cross-portal writes.
 */
final class CourseCreationSelectionsTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testDirectCreationPersistsRoomAndAllSelectedCategories(): void
    {
        $client = self::createClient();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $this->configureCreation();
        $url = $this->getAccessUrl();
        self::assertInstanceOf(AccessUrl::class, $url);
        [$room, $category, $child] = $this->createSelections($url, $suffix);
        $roomId = $room->getId();
        $categoryId = $category->getId();
        $childId = $child->getId();
        $client->loginUser($this->getAdmin());

        $code = 'QASELECT'.$suffix;
        $this->postCourse($client, $code, [
            'roomId' => '/api/rooms/'.$roomId,
            'category' => [$categoryId, $childId, $categoryId],
        ]);
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        $course = $this->findCourse($code);
        self::assertInstanceOf(Course::class, $course);
        self::assertSame($roomId, $course->getRoom()?->getId());
        $actual = $course->getCategories()->map(static fn (CourseCategory $category): int => $category->getId())->toArray();
        self::assertEqualsCanonicalizing([$categoryId, $childId], $actual);

        // A direct creation with no selections must still work as before.
        $code = 'QAEMPTY'.$suffix;
        $this->postCourse($client, $code, ['roomId' => null, 'category' => []]);
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        $course = $this->findCourse($code);
        self::assertInstanceOf(Course::class, $course);
        self::assertNull($course->getRoom());
        self::assertCount(0, $course->getCategories());
    }

    public function testRejectsForeignAndMalformedSelectionsBeforeCreatingCourse(): void
    {
        $client = self::createClient();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $this->configureCreation();
        $url = $this->getAccessUrl();
        self::assertInstanceOf(AccessUrl::class, $url);
        [$localRoom, $localCategory] = $this->createSelections($url, $suffix);
        $otherUrl = (new AccessUrl())
            ->setUrl('https://selection-'.strtolower($suffix).'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($url)
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);
        [$foreignRoom, $foreignCategory] = $this->createSelections($otherUrl, 'F'.$suffix);
        $client->loginUser($this->getAdmin());

        $cases = [
            [403, ['roomId' => '/api/rooms/'.$foreignRoom->getId()]],
            [403, ['roomId' => $localRoom->getId(), 'category' => [$localCategory->getId(), $foreignCategory->getId()]]],
            [400, ['roomId' => 'https://example.org/api/rooms/'.$localRoom->getId()]],
            [400, ['roomId' => true]],
            [400, ['category' => [$localCategory->getId().'junk']]],
            [400, ['category' => [$localCategory->getId(), null]]],
        ];
        foreach ($cases as $index => [$expected, $payload]) {
            $code = 'QADENY'.$suffix.$index;
            $this->postCourse($client, $code, $payload);
            self::assertSame($expected, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
            self::assertNull($this->findCourse($code), 'Rejected selections must not leave a partially created course.');
        }
    }

    public function testTeacherCannotAssignModelCategoryThroughManipulatedPayload(): void
    {
        $client = self::createClient();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $this->configureCreation();
        $url = $this->getAccessUrl();
        self::assertInstanceOf(AccessUrl::class, $url);
        [$room, $category] = $this->createSelections($url, $suffix);
        $roomId = $room->getId();
        $categoryId = $category->getId();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('course.course_category_code_to_use_as_model', $category->getCode())
        ;
        $teacher = $this->createUser('qa_selection_teacher_'.strtolower($suffix), '', '', 'ROLE_TEACHER');
        self::assertNotNull($teacher);
        $client->loginUser($teacher);
        $code = 'QAMODEL'.$suffix;
        $this->postCourse($client, $code, ['roomId' => $roomId, 'category' => [$categoryId]]);
        self::assertSame(403, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertNull($this->findCourse($code));

        // The same teacher retains the normal direct creation capability.
        $code = 'QATEACH'.$suffix;
        $this->postCourse($client, $code, ['roomId' => (string) $roomId]);
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        $course = $this->findCourse($code);
        self::assertInstanceOf(Course::class, $course);
        self::assertSame($roomId, $course->getRoom()?->getId());
    }

    private function configureCreation(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('workflows.allow_users_to_create_courses', 'true');
        $settings->updateSetting('course.course_validation', 'false');
        $settings->updateSetting('course.allow_base_course_category', 'false');
        $settings->updateSetting('course.course_category_code_to_use_as_model', '');
    }

    /**
     * @return array{Room, CourseCategory, CourseCategory}
     */
    private function createSelections(AccessUrl $url, string $suffix): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $branch = (new Branch())->setTitle('QA branch '.$suffix)->setUrl($url);
        $room = (new Room())->setTitle('QA room '.$suffix)->setBranch($branch);
        $category = (new CourseCategory())
            ->setTitle('QA category '.$suffix)
            ->setCode('QACAT'.$suffix)
            ->setTreePos(1)
            ->addUrl($url)
        ;
        $child = (new CourseCategory())
            ->setTitle('QA child '.$suffix)
            ->setCode('QACHILD'.$suffix)
            ->setTreePos(1)
            ->setParent($category)
        ;
        foreach ([$branch, $room, $category, $child] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return [$room, $category, $child];
    }

    /**
     * @param array<string, mixed> $selections
     */
    private function postCourse(KernelBrowser $client, string $code, array $selections): void
    {
        $client->request('POST', '/course/create', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ], json_encode(array_merge([
            'name' => 'QA course '.$code,
            'code' => $code,
            'language' => 'en_US',
            'fillDemoContent' => false,
        ], $selections), JSON_THROW_ON_ERROR));
    }

    private function findCourse(string $code): ?Course
    {
        return self::getContainer()->get(CourseRepository::class)->findOneBy(['code' => $code]);
    }
}
