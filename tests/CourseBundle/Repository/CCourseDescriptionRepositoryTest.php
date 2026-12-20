<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Repository;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Repository\CCourseDescriptionRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class CCourseDescriptionRepositoryTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testGetDescriptions(): void
    {
        $repo = self::getContainer()->get(CCourseDescriptionRepository::class);
        $request_stack = $this->getMockedRequestStack([
            'session' => ['studentview' => 1],
        ]);
        $repo->setRequestStack($request_stack);
        $em = $this->getEntityManager();

        $course = $this->createCourse('Test');
        $session = $this->createSession('Test Session');
        $admin = $this->getUser('admin');

        $item = (new CCourseDescription())
            ->setTitle('title')
            ->setContent('content')
            ->setDescriptionType(CCourseDescription::TYPE_DESCRIPTION)
            ->setProgress(100)
            ->setCreator($admin)
            ->setParent($course)
            ->addCourseLink($course)
        ;
        $this->assertHasNoEntityViolations($item);

        $em->persist($item);
        $em->flush();

        $descriptionsInCourse = $repo->findByTypeInCourse(CCourseDescription::TYPE_DESCRIPTION, $course);
        $this->assertCount(1, $descriptionsInCourse);

        $descriptionsInSession = $repo->findByTypeInCourse(CCourseDescription::TYPE_DESCRIPTION, $course, $session);
        $this->assertCount(1, $descriptionsInSession);
    }

    /**
     * The catalogue is public: a draft, pending or deleted description, or one that only lives in a session, must
     * never reach a visitor, and an administrator browsing gets no bypass either.
     */
    public function testCatalogueListsOnlyThePublishedBaseCourseDescriptions(): void
    {
        $repo = self::getContainer()->get(CCourseDescriptionRepository::class);
        $em = $this->getEntityManager();
        $course = $this->createCourse('Catalogue visibility');
        $session = $this->createSession('Catalogue visibility session');

        $this->persistDescription($course, 'cat-published-1', ResourceLink::VISIBILITY_PUBLISHED, 1);
        $this->persistDescription($course, 'cat-published-2', ResourceLink::VISIBILITY_PUBLISHED, 2);
        $this->persistDescription($course, 'cat-draft', ResourceLink::VISIBILITY_DRAFT, 3);
        $this->persistDescription($course, 'cat-pending', ResourceLink::VISIBILITY_PENDING, 4);
        $deleted = $this->persistDescription($course, 'cat-deleted', ResourceLink::VISIBILITY_PUBLISHED, 5);
        $this->persistDescription($course, 'cat-session-only', ResourceLink::VISIBILITY_PUBLISHED, 6, $session);
        $em->flush();

        foreach ($deleted->getResourceNode()->getResourceLinks() as $link) {
            $em->remove($link);
        }
        $em->flush();
        $em->clear();
        $course = $em->getRepository(Course::class)->find($course->getId());

        $titles = static fn (array $items): array => array_map(
            static fn (CCourseDescription $item): string => $item->getTitle(),
            $items
        );

        $this->assertSame(
            ['cat-published-1', 'cat-published-2'],
            $titles($repo->findAllInCourseForCatalogue($course)),
            'Anonymous: only the published base-course descriptions, in display order.'
        );

        $admin = $this->getUser('admin');
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );
        $this->assertSame(
            ['cat-published-1', 'cat-published-2'],
            $titles($repo->findAllInCourseForCatalogue($course)),
            'An administrator token must not bypass the published-only rule.'
        );
    }

    private function persistDescription(
        Course $course,
        string $title,
        int $visibility,
        int $order,
        $session = null
    ): CCourseDescription {
        $item = (new CCourseDescription())
            ->setTitle($title)
            ->setContent('content '.$title)
            ->setDescriptionType(CCourseDescription::TYPE_DESCRIPTION)
            ->setProgress(0)
            ->setCreator($this->getUser('admin'))
            ->setParent($course)
            ->addCourseLink($course, $session, null, $visibility)
        ;
        $this->getEntityManager()->persist($item);
        $this->getEntityManager()->flush();

        foreach ($item->getResourceNode()->getResourceLinks() as $link) {
            $link->setDisplayOrder($order);
        }

        return $item;
    }
}
