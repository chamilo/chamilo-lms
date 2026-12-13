<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\CourseCategoryRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Admin\CourseExportService;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class CourseExportScopeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testScopedCategoriesAndMembershipsUseTheLegacyColumns(): void
    {
        $main = $this->getAccessUrl();
        self::assertInstanceOf(AccessUrl::class, $main);
        $other = (new AccessUrl())->setUrl('https://course-export-'.uniqid().'.example.org/')
            ->setActive(1)->setCreator($this->getAdmin())->setSuperior($main)
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($other);
        $course = $this->createCourse('Shared course export');
        $privateCourse = $this->createCourse('Main portal only course export');
        self::assertInstanceOf(Course::class, $course);
        self::assertInstanceOf(Course::class, $privateCourse);
        $course->addAccessUrl($other);
        $local = $this->createUser('course_export_local');
        $second = $this->createUser('course_export_second');
        $student = $this->createUser('course_export_student');
        $foreign = $this->createUser('course_export_foreign');
        $hr = $this->createUser('course_export_hr');
        foreach ([$local, $second, $student, $foreign, $hr] as $user) {
            self::assertInstanceOf(User::class, $user);
        }
        $foreign->getPortals()->clear();
        $foreign->setCurrentUrl($other);
        $course->addSubscriptionForUser($local, 0, '', CourseRelUser::TEACHER);
        $course->addSubscriptionForUser($second, 0, '', CourseRelUser::TEACHER);
        $course->addSubscriptionForUser($student, 0, '', CourseRelUser::STUDENT);
        $course->addSubscriptionForUser($foreign, 0, '', CourseRelUser::STUDENT);
        $course->addSubscriptionForUser($hr, 1, '', CourseRelUser::STUDENT);
        $em = $this->getEntityManager();
        $category = (new CourseCategory())->setCode(uniqid('QAEXP'))->setTitle('A & B category')->addUrl($main);
        $later = (new CourseCategory())->setCode(uniqid('QAEXP'))->setTitle('Second category')->addUrl($main);
        $foreignCategory = (new CourseCategory())->setCode(uniqid('QAEXP'))->setTitle('Foreign category')->addUrl($other);
        foreach ([$category, $later, $foreignCategory] as $item) {
            $em->persist($item);
        }
        $em->flush();
        $course->addCategory($category)->addCategory($later)->addCategory($foreignCategory);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $em->flush();

        $service = new CourseExportService($em, self::getContainer()->get(CourseCategoryRepository::class));
        $mainId = (int) $main->getId();
        $otherId = (int) $other->getId();
        $courseId = (int) $course->getId();
        $privateId = (int) $privateCourse->getId();
        $mainOptions = array_column($service->options($mainId), 'id');
        $otherOptions = array_column($service->options($otherId), 'id');
        self::assertContains($courseId, $mainOptions);
        self::assertContains($privateId, $mainOptions);
        self::assertContains($courseId, $otherOptions);
        self::assertNotContains($privateId, $otherOptions);

        $rows = iterator_to_array($service->rows($mainId, true, false, [$courseId]), false);
        self::assertCount(1, $rows);
        self::assertCount(8, $rows[0]);
        $row = array_combine(CourseExportService::COLUMNS, $rows[0]);
        self::assertSame($course->getCode(), $row['Code']);
        self::assertSame($course->getTitle(), $row['Title']);
        self::assertSame($course->getCourseLanguage(), $row['Language']);
        self::assertSame($category->getCode(), $row['CourseCategory']);
        self::assertSame('A & B category', $row['CourseCategoryName']);
        $teachers = [$local->getUsername(), $second->getUsername()];
        sort($teachers);
        self::assertSame(implode('|', $teachers), $row['Teacher']);
        self::assertSame($row['Teacher'], $row['OtherTeachers']);
        self::assertSame($student->getUsername(), $row['Users']);
        $foreignRow = array_combine(CourseExportService::COLUMNS, iterator_to_array($service->rows($otherId, true, false, [$courseId]), false)[0]);
        self::assertSame($foreignCategory->getCode(), $foreignRow['CourseCategory']);
        self::assertSame($foreign->getUsername(), $foreignRow['Users']);
        self::assertSame('', $foreignRow['Teacher']);
        $uncategorized = array_combine(CourseExportService::COLUMNS, iterator_to_array($service->rows($mainId, true, false, [$privateId]), false)[0]);
        self::assertSame('', $uncategorized['CourseCategory']);
        self::assertSame('', $uncategorized['CourseCategoryName']);
        $all = iterator_to_array($service->rows($otherId, true, false, null), false);
        self::assertContains($course->getCode(), array_column($all, 0));
        self::assertNotContains($privateCourse->getCode(), array_column($all, 0));

        $this->expectException(NotFoundHttpException::class);
        iterator_to_array($service->rows($otherId, true, false, [$courseId, $privateId]), false);
    }

    public function testEmptyExplicitSelectionDoesNotExportAllCourses(): void
    {
        $url = $this->getAccessUrl();
        self::assertInstanceOf(AccessUrl::class, $url);
        $service = new CourseExportService($this->getEntityManager(), self::getContainer()->get(CourseCategoryRepository::class));
        $this->expectException(BadRequestHttpException::class);
        iterator_to_array($service->rows((int) $url->getId(), false, false, []), false);
    }
}
