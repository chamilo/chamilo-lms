<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Portfolio;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A portfolio item of a course is shared with that course. Leaving the course out of the request
 * selects the personal portfolio, which must not show it to anybody else.
 */
final class PortfolioContextAccessApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCourseItemIsNotReadableWithoutItsCourse(): void
    {
        $c = $this->build();
        $url = '/api/portfolio/'.$c['courseItem'];
        self::assertSame(
            ['member, in the course' => 200, 'owner, no course' => 200, 'outsider, no course' => 403, 'action' => 403],
            [
                'member, in the course' => $this->http($c['member'], $url.'?cid='.$c['course']),
                'owner, no course' => $this->http($c['owner'], $url),
                'outsider, no course' => $this->http($c['outsider'], $url),
                'action' => $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($c['outsider'])))
                    ->request('POST', $url.'/action', ['json' => ['action' => 'copy_to_own']])->getStatusCode(),
            ]
        );
    }

    public function testPersonalListShowsOnlyPersonalItemsToOthers(): void
    {
        $c = $this->build();
        $ids = fn (int $userId): array => array_column(
            $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($userId)))
                ->request('GET', '/api/portfolio/list?user='.$c['owner'])->toArray()['items'],
            'id'
        );
        $outsider = $ids($c['outsider']);
        $owner = $ids($c['owner']);
        sort($owner);

        self::assertSame([$c['personalItem']], $outsider);
        self::assertSame([$c['courseItem'], $c['personalItem']], $owner);
        self::assertSame(200, $this->http($c['outsider'], '/api/portfolio/'.$c['personalItem']));
    }

    /**
     * @return array<string, int>
     */
    private function build(): array
    {
        $em = $this->getEntityManager();
        $owner = $this->createUser('pf_owner_'.uniqid());
        $member = $this->createUser('pf_member_'.uniqid());
        $outsider = $this->createUser('pf_outsider_'.uniqid());

        $course = $this->createCourse('Portfolio '.uniqid());
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsStudent($owner)->addUserAsStudent($member);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $items = [];
        foreach (['courseItem', 'personalItem'] as $key) {
            $item = (new Portfolio())->setCreator($owner)->setParent($owner);
            $item->setTitle($key)->setContent('<p>'.$key.'</p>')->setVisibility(Portfolio::VISIBILITY_VISIBLE);
            if ('courseItem' === $key) {
                $item->addCourseLink($course);
            }
            $em->persist($item);
            $items[$key] = $item;
        }
        $em->flush();

        $ids = [
            'course' => (int) $course->getId(),
            'courseItem' => (int) $items['courseItem']->getId(),
            'personalItem' => (int) $items['personalItem']->getId(),
            'owner' => (int) $owner->getId(),
            'member' => (int) $member->getId(),
            'outsider' => (int) $outsider->getId(),
        ];
        $em->clear();

        return $ids;
    }

    private function fresh(int $id): User
    {
        return $this->getEntityManager()->find(User::class, $id);
    }

    private function http(int $userId, string $url): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($userId)))
            ->request('GET', $url)->getStatusCode()
        ;
    }
}
