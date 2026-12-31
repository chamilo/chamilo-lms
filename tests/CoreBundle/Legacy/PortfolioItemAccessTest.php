<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Portfolio;
use Chamilo\CoreBundle\Entity\Session as CourseSession;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use PortfolioController;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A visible item of a course is visible to the members of that course, not to every user
 * who asks for it without saying the course, or through another course.
 */
final class PortfolioItemAccessTest extends KernelTestCase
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
        $request = Request::create('/main/portfolio/index.php');
        $request->setSession($session);
        Container::setRequest($request);
        // The user of a previous test must not decide this one.
        $container->get('security.token_storage')->setToken(null);
    }

    public function testAnItemOfACourseIsVisibleToItsMembersOnly(): void
    {
        $owner = $this->createUser('pf_owner');
        $member = $this->createUser('pf_member');
        $stranger = $this->createUser('pf_stranger');
        $course = $this->courseOf('pf_course', $owner, $member);
        $otherCourse = $this->courseOf('pf_other_course', $stranger);
        $item = $this->item($owner, 'Course item')->addCourseLink($course);
        $personal = $this->item($owner, 'Personal item');
        Container::getEntityManager()->flush();

        self::assertFalse($this->canView($stranger, $item));
        self::assertFalse($this->canView($stranger, $item, $otherCourse));
        self::assertTrue($this->canView($stranger, $personal));
        self::assertTrue($this->canView($member, $item));
        self::assertTrue($this->canView($member, $item, $course));
        self::assertTrue($this->canView($owner, $item));
        self::assertTrue($this->canView($this->getAdmin(), $item));

        $item->setVisibility(Portfolio::VISIBILITY_HIDDEN);
        self::assertFalse($this->canView($member, $item));
        self::assertFalse($this->canView($member, $item, $course));
        self::assertTrue($this->canView($owner, $item, $course));
    }

    public function testAnItemOfASessionIsVisibleToTheUsersOfThatSession(): void
    {
        $owner = $this->createUser('pf_session_owner');
        $learner = $this->createUser('pf_session_learner');
        $courseLearner = $this->createUser('pf_base_learner');
        $course = $this->courseOf('pf_session_course', $courseLearner);
        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $session = $this->createSession('pf_session')->addCourse($course);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(CourseSession::STUDENT, $owner, $course, $session);
        $sessionRepo->addUserInCourse(CourseSession::STUDENT, $learner, $course, $session);
        $sessionRepo->update($session);
        $item = $this->item($owner, 'Session item')->addCourseLink($course, $session);
        Container::getEntityManager()->flush();

        self::assertTrue($this->canView($learner, $item));
        self::assertTrue($this->canView($learner, $item, $course, $session));
        self::assertFalse($this->canView($courseLearner, $item));
        self::assertFalse($this->canView($courseLearner, $item, $course));
    }

    public function testTheListOfAnotherUserLeavesOutTheCoursesOfOthers(): void
    {
        $owner = $this->createUser('pf_list_owner');
        $member = $this->createUser('pf_list_member');
        $stranger = $this->createUser('pf_list_stranger');
        $course = $this->courseOf('pf_list_course', $owner, $member);
        $this->item($owner, 'Course item')->addCourseLink($course);
        $this->item($owner, 'Personal item');
        Container::getEntityManager()->flush();

        self::assertSame(['Personal item'], $this->listedTitles($stranger, $owner));
        self::assertSame(['Course item', 'Personal item'], $this->listedTitles($member, $owner));
        self::assertSame(['Course item', 'Personal item'], $this->listedTitles($owner, $owner));
    }

    public function testTheContentShownForGradingIsFiltered(): void
    {
        $owner = $this->createUser('pf_html_owner');
        $item = $this->item($owner, 'Html item')
            ->setContent('<p>pf-content</p><img src="x.png" alt="a" onerror="alert(1)">')
        ;
        Container::getEntityManager()->flush();
        Container::getEntityManager()->refresh($item);

        $shown = (string) $this->call($this->getAdmin(), 'generateItemContent', [$item]);

        self::assertStringContainsString('pf-content', $shown);
        self::assertStringNotContainsString('onerror', $shown);
    }

    public function testOnlyRegisteredUsersWriteInTheCourse(): void
    {
        $member = $this->createUser('pf_write_member');
        $guest = $this->createUser('pf_write_guest');
        $course = $this->courseOf('Portfolio write course', $member);

        self::assertTrue($this->call($member, 'canCurrentUserWriteInCourse', [], $course));
        self::assertFalse($this->call($guest, 'canCurrentUserWriteInCourse', [], $course));
    }

    private function courseOf(string $title, User ...$learners): Course
    {
        $course = $this->createCourse($title);
        $course->setVisibility(Course::REGISTERED);
        foreach ($learners as $learner) {
            $course->addUserAsStudent($learner);
        }
        Container::getEntityManager()->flush();

        return $course;
    }

    private function item(User $owner, string $title): Portfolio
    {
        $item = (new Portfolio())->setTitle($title)->setContent($title)->setCreator($owner)->setParent($owner);
        Container::getEntityManager()->persist($item);

        return $item;
    }

    private function canView(User $user, Portfolio $item, ?Course $course = null, ?CourseSession $session = null): bool
    {
        return $this->call($user, 'canCurrentUserViewItem', [$item], $course, $session);
    }

    /**
     * @return array<int, string>
     */
    private function listedTitles(User $user, User $owner): array
    {
        $titles = array_map(
            static fn (Portfolio $item): string => $item->getTitle(),
            $this->call($user, 'getItemsForIndex', [], null, null, $owner)
        );
        sort($titles);

        return $titles;
    }

    /**
     * The pages end the process when they refuse a request, so the rules are called directly.
     */
    private function call(
        User $user,
        string $method,
        array $arguments,
        ?Course $course = null,
        ?CourseSession $session = null,
        ?User $owner = null,
    ): mixed {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        ChamiloSession::write('_uid', (int) $user->getId());
        ChamiloSession::write('_user', api_get_user_info((int) $user->getId()));

        $class = new ReflectionClass(PortfolioController::class);
        $controller = $class->newInstanceWithoutConstructor();
        $properties = [
            'em' => Container::getEntityManager(),
            'owner' => $owner ?? $user,
            'course' => $course,
            'session' => $session,
            'advancedSharingEnabled' => false,
        ];
        foreach ($properties as $name => $value) {
            $class->getProperty($name)->setValue($controller, $value);
        }

        return $class->getMethod($method)->invokeArgs($controller, $arguments);
    }
}
