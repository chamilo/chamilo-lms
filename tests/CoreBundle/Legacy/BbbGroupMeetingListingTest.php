<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Bbb;
use Chamilo\CoreBundle\Entity\ConferenceMeeting;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\Tests\ChamiloTestTrait;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The course conference list is open to every course member, while the recordings of a group conference are only for
 * the members of that group and for the conference managers.
 */
final class BbbGroupMeetingListingTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/Bbb/listing.php');
        $request->setSession($session);
        Container::setRequest($request);

        require_once api_get_path(SYS_PLUGIN_PATH).'Bbb/lib/bbb.lib.php';
    }

    public function testGroupMeetingsAreOnlyListedToManagersWithoutAGroupContext(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('bbb listing');
        $group = (new CGroup())
            ->setTitle('Private group')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setMaxStudent(10)
            ->addCourseLink($course)
        ;
        $em->persist($group);

        foreach ([['course meeting', null], ['group meeting', $group]] as [$title, $meetingGroup]) {
            $meeting = (new ConferenceMeeting())
                ->setCourse($course)
                ->setGroup($meetingGroup)
                ->setAccessUrl($this->getAccessUrl())
                ->setTitle($title)
                ->setServiceProvider('bbb')
            ;
            $em->persist($meeting);
        }
        $em->flush();

        /** @var Bbb $bbb */
        $bbb = (new ReflectionClass(Bbb::class))->newInstanceWithoutConstructor();
        $bbb->accessUrl = $this->getAccessUrl()->getId();
        $bbb->groupSupport = true;

        $titles = function (int $groupId, bool $isManager) use ($bbb, $course): array {
            $criteria = $bbb->getCourseListingCriteria($course->getId(), 0, $groupId, $isManager);
            $meetings = $this->getEntityManager()->getRepository(ConferenceMeeting::class)->findBy($criteria);
            $titles = array_map(static fn (ConferenceMeeting $meeting): string => $meeting->getTitle(), $meetings);
            sort($titles);

            return $titles;
        };

        $this->assertSame(['course meeting'], $titles(0, false));
        $this->assertSame(['group meeting'], $titles((int) $group->getIid(), false));
        $this->assertSame(['course meeting', 'group meeting'], $titles(0, true));

        // Without group support, a non-manager still never sees meetings left over from groups.
        $bbb->groupSupport = false;
        $this->assertSame(['course meeting'], $titles(0, false));
    }
}
