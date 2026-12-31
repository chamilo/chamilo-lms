<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Repository\CForumRepository;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use function forumIsOpenToLearners;

/**
 * A learner only opens a published forum, within its dates.
 */
final class ForumLearnerAccessTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function tearDown(): void
    {
        ChamiloSession::erase('_real_cid');
        parent::tearDown();
    }

    public function testClosedOrHiddenForumsAreNotOpen(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/forum/viewforum.php');
        $request->setSession($httpSession);
        Container::setRequest($request);

        $course = $this->createCourse('forum_learner_access');
        ChamiloSession::write('_real_cid', $course->getId());
        $forum = (new CForum())
            ->setTitle('forum')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        $container->get(CForumRepository::class)->create($forum);

        $this->assertTrue(forumIsOpenToLearners($forum), 'published, without dates');

        $forum->setStartTime(new DateTime('+1 day'));
        $this->assertFalse(forumIsOpenToLearners($forum), 'not open yet');

        $forum->setStartTime(new DateTime('-2 days'))->setEndTime(new DateTime('-1 day'));
        $this->assertFalse(forumIsOpenToLearners($forum), 'already closed');

        $forum->setEndTime(new DateTime('+1 day'));
        $this->assertTrue(forumIsOpenToLearners($forum));

        $forum->getFirstResourceLink()->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        $this->assertFalse(forumIsOpenToLearners($forum), 'hidden');
    }
}
