<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\ResourceLink;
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

    private function description($course, $teacher, string $title, string $content, int $type, int $visibility = ResourceLink::VISIBILITY_PUBLISHED, $session = null): CCourseDescription
    {
        $description = (new CCourseDescription())
            ->setTitle($title)
            ->setContent($content)
            ->setDescriptionType($type)
            ->setProgress(0)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, $session, null, $visibility)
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

    public function testOnlyPublishedDescriptionsOfTheBaseCourseAreShown(): void
    {
        $course = $this->createCourse('w23cd-vis');
        $teacher = $this->createUser('w23cd-vis-teacher');
        $published = $this->description($course, $teacher, 'Public', 'p', 2);
        $this->description($course, $teacher, 'Draft', 'd', 3, ResourceLink::VISIBILITY_DRAFT);
        $this->description($course, $teacher, 'Pending', 'x', 4, ResourceLink::VISIBILITY_PENDING);
        $session = $this->createSession('w23cd-vis-session');
        $this->description($course, $teacher, 'Session only', 's', 6, ResourceLink::VISIBILITY_PUBLISHED, $session);
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();

        $rows = CourseManager::getCatalogueCourseDescriptions((int) $course->getId());

        $this->assertSame([(int) $published->getIid()], array_keys($rows));
        $this->assertSame(['Public'], array_column($rows, 'title'));
    }

    public function testAClosedOrHiddenCourseDisclosesNothing(): void
    {
        $teacher = $this->createUser('w23cd-closed-teacher');
        foreach ([COURSE_VISIBILITY_CLOSED, COURSE_VISIBILITY_HIDDEN] as $visibility) {
            $course = $this->createCourse('w23cd-closed-'.$visibility);
            $this->description($course, $teacher, 'Secret', 's', 2);
            $course->setVisibility($visibility);
            $this->getEntityManager()->flush();
            $this->getEntityManager()->clear();

            $this->assertSame([], CourseManager::getCatalogueCourseDescriptions((int) $course->getId()), 'visibility '.$visibility);
        }

        $open = $this->createCourse('w23cd-open');
        $this->description($open, $teacher, 'Shown', 's', 2);
        $open->setVisibility(COURSE_VISIBILITY_OPEN_WORLD);
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();
        $this->assertCount(1, CourseManager::getCatalogueCourseDescriptions((int) $open->getId()));
    }
}
