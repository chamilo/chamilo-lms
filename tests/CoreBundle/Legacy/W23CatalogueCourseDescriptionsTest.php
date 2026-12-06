<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * CourseManager::getCatalogueCourseDescriptions(): the descriptions shown by the course information popup of the
 * catalogue (inc/ajax/course_home.ajax.php), which selected c_course_description.c_id/session_id/id (gone: a
 * description is a course resource now) and so always showed "No description".
 */
final class W23CatalogueCourseDescriptionsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function description($course, $teacher, string $title, string $content, int $type): CCourseDescription
    {
        $description = (new CCourseDescription())
            ->setTitle($title)
            ->setContent($content)
            ->setDescriptionType($type)
            ->setProgress(0)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, null)
        ;
        $this->getEntityManager()->persist($description);

        return $description;
    }

    public function testTheDescriptionsOfThatCourseAreReturnedKeyedByIdWithTitleAndContent(): void
    {
        $course = $this->createCourse('w23cd-a');
        $other = $this->createCourse('w23cd-b');
        $teacher = $this->createUser('w23cd-teacher');
        $first = $this->description($course, $teacher, 'Objectives', '<p>Learn</p>', 2);
        $second = $this->description($course, $teacher, 'Method', '<p>Practice</p>', 3);
        $this->description($other, $teacher, 'Foreign', 'x', 2);
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();

        $rows = CourseManager::getCatalogueCourseDescriptions((int) $course->getId());

        $this->assertSame([(int) $first->getIid(), (int) $second->getIid()], array_keys($rows));
        $this->assertSame(['Objectives', 'Method'], array_column($rows, 'title'));
        $this->assertSame(['<p>Learn</p>', '<p>Practice</p>'], array_column($rows, 'content'));
        $this->assertSame((int) $first->getIid(), $rows[(int) $first->getIid()]->id);
    }

    public function testACourseWithoutDescriptionOrAnUnknownCourseGivesNothing(): void
    {
        $course = $this->createCourse('w23cd-empty');

        $this->assertSame([], CourseManager::getCatalogueCourseDescriptions((int) $course->getId()));
        $this->assertSame([], CourseManager::getCatalogueCourseDescriptions(987654321));
    }
}
