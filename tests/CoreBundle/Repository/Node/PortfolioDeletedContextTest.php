<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Portfolio;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * An item outlives the course or the session it was written in, and without them "visible" means visible to everyone.
 */
final class PortfolioDeletedContextTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @testWith ["Chamilo\\CoreBundle\\Entity\\Session"]
     *           ["Chamilo\\CoreBundle\\Entity\\Course"]
     */
    public function testTheVisibleItemsOfADeletedContextAreHidden(string $deleted): void
    {
        $owner = $this->createUser('deleted_context_owner');
        $stranger = $this->createUser('deleted_context_stranger');
        $course = $this->createCourse('Deleted context');
        $otherCourse = $this->createCourse('Remaining context');
        $session = $this->createSession('Deleted context session');
        $linkSession = Session::class === $deleted ? $session : null;

        $visible = $this->item($owner, Portfolio::VISIBILITY_VISIBLE)->addCourseLink($course, $linkSession);
        $hidden = $this->item($owner, Portfolio::VISIBILITY_HIDDEN)->addCourseLink($course, $linkSession);
        $teachers = $this->item($owner, Portfolio::VISIBILITY_HIDDEN_EXCEPT_TEACHER)->addCourseLink($course, $linkSession);
        $perUser = $this->item($owner, Portfolio::VISIBILITY_PER_USER)->addCourseLink($course, $linkSession);
        $shared = $this->item($owner, Portfolio::VISIBILITY_VISIBLE)
            ->addCourseLink($course, $linkSession)
            ->addCourseLink($otherCourse)
        ;
        $elsewhere = $this->item($owner, Portfolio::VISIBILITY_VISIBLE)->addCourseLink($otherCourse);
        $personal = $this->item($owner, Portfolio::VISIBILITY_VISIBLE);
        $this->getEntityManager()->flush();

        $this->delete($deleted, (int) (Session::class === $deleted ? $session : $course)->getId());

        self::assertSame(
            [
                'visible' => Portfolio::VISIBILITY_HIDDEN,
                'hidden' => Portfolio::VISIBILITY_HIDDEN,
                'teachers' => Portfolio::VISIBILITY_HIDDEN_EXCEPT_TEACHER,
                'perUser' => Portfolio::VISIBILITY_PER_USER,
                'shared' => Portfolio::VISIBILITY_VISIBLE,
                'elsewhere' => Portfolio::VISIBILITY_VISIBLE,
                'personal' => Portfolio::VISIBILITY_VISIBLE,
            ],
            array_map($this->visibility(...), compact(
                'visible',
                'hidden',
                'teachers',
                'perUser',
                'shared',
                'elsewhere',
                'personal',
            )),
        );
        self::assertSame(403, $this->read($stranger, $visible));
        self::assertSame(200, $this->read($owner, $visible));
        self::assertSame(403, $this->read($stranger, $shared));
        self::assertSame(200, $this->read($stranger, $personal));
    }

    /**
     * The base course still limits who sees the item.
     */
    public function testAnItemThatStaysInTheBaseCourseKeepsItsVisibility(): void
    {
        $course = $this->createCourse('Base course');
        $session = $this->createSession('Session of the base course');
        $item = $this->item($this->createUser('base_course_owner'), Portfolio::VISIBILITY_VISIBLE)
            ->addCourseLink($course)
            ->addCourseLink($course, $session)
        ;
        $this->getEntityManager()->flush();

        $this->delete(Session::class, (int) $session->getId());

        self::assertSame(Portfolio::VISIBILITY_VISIBLE, $this->visibility($item));
    }

    private function item(User $owner, int $visibility): Portfolio
    {
        $item = (new Portfolio())
            ->setTitle('Item')
            ->setContent('Item')
            ->setVisibility($visibility)
            ->setCreator($owner)
            ->setParent($owner)
        ;
        $this->getEntityManager()->persist($item);

        return $item;
    }

    /**
     * Loaded fresh, as a deletion request does.
     *
     * @param class-string<Course|Session> $class
     */
    private function delete(string $class, int $id): void
    {
        $em = $this->getEntityManager();
        $em->clear();
        $context = $em->find($class, $id);
        if ($context instanceof Course) {
            self::getContainer()->get(CourseRepository::class)->deleteCourse($context);
        } else {
            $em->remove($context);
            $em->flush();
        }
        $em->clear();
    }

    private function visibility(Portfolio $item): int
    {
        return (int) $this->getEntityManager()->getConnection()
            ->fetchOne('SELECT visibility FROM portfolio WHERE id = ?', [$item->getId()])
        ;
    }

    private function read(User $user, Portfolio $item): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/api/portfolio/'.$item->getId())
            ->getStatusCode()
        ;
    }
}
