<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Portfolio;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A visible item of a course is visible to the members of that course, not to every user
 * who asks for it without saying the course.
 */
final class PortfolioPersonalModeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnItemOfACourseIsNotPublicOutsideIt(): void
    {
        $owner = $this->createUser('portfolio_owner');
        $member = $this->createUser('portfolio_member');
        $stranger = $this->createUser('portfolio_stranger');
        $course = $this->createCourse('Portfolio course');
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsStudent($owner);
        $course->addUserAsStudent($member);

        $inCourse = $this->item($owner, 'Course item')->addCourseLink($course);
        $personal = $this->item($owner, 'Personal item');
        $this->getEntityManager()->flush();
        $url = '/api/portfolio/'.$inCourse->getId();

        self::assertSame(403, $this->get($stranger, $url));
        self::assertSame(403, $this->get($stranger, $url.'?cid='.$course->getId()));
        self::assertSame(200, $this->get($stranger, '/api/portfolio/'.$personal->getId()));
        self::assertSame(200, $this->get($owner, $url));
        self::assertSame(200, $this->get($member, $url.'?cid='.$course->getId()));
        self::assertSame(200, $this->get($member, $url));
        self::assertSame(200, $this->get($this->getAdmin(), $url));

        $list = $this->createClientWithCredentials($this->getUserTokenFromUser($stranger))
            ->request('GET', '/api/portfolio/list?user='.$owner->getId())
            ->getContent()
        ;
        self::assertStringContainsString('Personal item', $list);
        self::assertStringNotContainsString('Course item', $list);

        $this->createClientWithCredentials($this->getUserTokenFromUser($stranger))->request(
            'POST',
            '/api/portfolio/comments',
            ['json' => ['itemId' => $inCourse->getId(), 'content' => 'Not a member']]
        );
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * The members who commented on the item keep their comments in their own portfolio.
     */
    public function testAMemberKeepsTheirCommentsOutsideTheCourse(): void
    {
        $owner = $this->createUser('commented_owner');
        $member = $this->createUser('commenting_member');
        $course = $this->createCourse('Commented course');
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsStudent($owner);
        $course->addUserAsStudent($member);
        $item = $this->item($owner, 'Commented item')->addCourseLink($course);
        $this->getEntityManager()->flush();

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($member));
        $client->request(
            'POST',
            '/api/portfolio/comments?cid='.$course->getId(),
            ['json' => ['itemId' => $item->getId(), 'content' => 'From a member']]
        );
        self::assertResponseIsSuccessful();

        self::assertSame(1, $client->request('GET', '/api/portfolio/details')->toArray()['totalComments']);
    }

    private function item(User $owner, string $title): Portfolio
    {
        $item = (new Portfolio())->setTitle($title)->setContent($title)->setCreator($owner)->setParent($owner);
        $this->getEntityManager()->persist($item);

        return $item;
    }

    private function get(User $user, string $url): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('GET', $url)->getStatusCode();
    }
}
