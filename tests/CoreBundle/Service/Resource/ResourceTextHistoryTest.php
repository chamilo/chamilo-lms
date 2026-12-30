<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Resource;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceHistory;
use Chamilo\CoreBundle\EventSubscriber\ResourceTextHistoryListener;
use Chamilo\CoreBundle\Service\Resource\CourseResourceHistoryService;
use Chamilo\CoreBundle\Service\Resource\ResourceTexts;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLinkCategory;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class ResourceTextHistoryTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private EntityManagerInterface $em;
    private CourseResourceHistoryService $history;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($this->getAdmin(), 'api', ['ROLE_ADMIN', 'ROLE_CURRENT_COURSE_TEACHER'])
        );
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->history = self::getContainer()->get(CourseResourceHistoryService::class);
    }

    #[DataProvider('resources')]
    public function testATextChangeIsKeptAndRestored(string $tool, string $field, callable $create): void
    {
        [$course, $resource] = $this->save($create());
        $nodeId = (int) $resource->getResourceNode()->getId();
        self::assertSame([], $this->rows($nodeId), 'A new resource has no version.');

        $this->change($resource, ['title' => 'New', $field => '<p>New</p>']);
        $list = $this->history->resources($course, 0, null, $tool, 1, 20);
        self::assertSame([$tool], $list['tools']);
        self::assertSame([[$nodeId, 'New', $tool, 2]], array_map(static fn (array $item): array => [$item['id'], $item['title'], $item['tool'], $item['versions']], $list['items']));

        [$second, $first] = $this->history->versions($course, 0, $nodeId, 1, 20)['items'];
        self::assertSame(['baseline', 'editor', true, true], [$first['operation'], $second['operation'], $first['restorable'], $second['current']]);
        $view = $this->history->view($course, 0, $first['id']);
        $values = array_column($view['fields'], null, 'name');
        self::assertSame(['Old', 'New'], [$values['title']['content'], $values['title']['currentContent']]);
        self::assertSame(['<p>Old</p>', '<p>New</p>'], [$values[$field]['content'], $values[$field]['currentContent']]);

        $this->history->restore($course, 0, $first['id'], $view['currentSha256']);
        $this->em->clear();
        $resource = $this->em->find($resource::class, $resource->getResourceIdentifier());
        $texts = self::getContainer()->get(ResourceTexts::class)->get($resource);
        self::assertSame(['Old', '<p>Old</p>', 'Old'], [$texts['title'], $texts[$field], $resource->getResourceNode()->getTitle()]);
        self::assertSame(['baseline', 'editor', 'restore'], array_map(fn (ResourceHistory $row): string => $this->operation($row), $this->rows($nodeId)));
    }

    public static function resources(): iterable
    {
        yield 'announcement' => ['announcement', 'content', static fn (): AbstractResource => (new CAnnouncement())->setTitle('Old')->setContent('<p>Old</p>')];

        yield 'assignment' => ['assignment', 'description', static fn (): AbstractResource => (new CAssignment())->setTitle('Old')->setDescription('<p>Old</p>')->setFiletype('folder')];

        yield 'agenda' => ['agenda', 'content', static fn (): AbstractResource => (new CCalendarEvent())->setTitle('Old')->setContent('<p>Old</p>')];

        yield 'course description' => ['course_description', 'content', static fn (): AbstractResource => (new CCourseDescription())->setTitle('Old')->setContent('<p>Old</p>')->setDescriptionType(1)->setProgress(0)];

        yield 'forum' => ['forum', 'forumComment', static fn (): AbstractResource => (new CForum())->setTitle('Old')->setForumComment('<p>Old</p>')];

        yield 'forum category' => ['forum', 'catComment', static fn (): AbstractResource => (new CForumCategory())->setTitle('Old')->setCatComment('<p>Old</p>')];

        yield 'glossary' => ['glossary', 'description', static fn (): AbstractResource => (new CGlossary())->setTitle('Old')->setDescription('<p>Old</p>')];

        yield 'link' => ['link', 'url', static fn (): AbstractResource => (new CLink())->setTitle('Old')->setUrl('<p>Old</p>')];

        yield 'link category' => ['link', 'description', static fn (): AbstractResource => (new CLinkCategory())->setTitle('Old')->setDescription('<p>Old</p>')];

        yield 'learning path' => ['learnpath', 'description', static fn (): AbstractResource => (new CLp())->setTitle('Old')->setLpType(1)->setDescription('<p>Old</p>')];

        yield 'exercise' => ['quiz', 'description', static fn (): AbstractResource => (new CQuiz())->setTitle('Old')->setDescription('<p>Old</p>')];
    }

    public function testOtherChangesAndTheWorkOfLearnersAreNotKept(): void
    {
        $forum = (new CForum())->setTitle('Forum');
        $this->save($forum);
        $forum->setLocked(1);
        $forum->setForumComment('');
        $this->em->flush();
        self::assertSame([], $this->rows((int) $forum->getResourceNode()->getId()));

        [$course, $assignment] = $this->save((new CAssignment())->setTitle('Assignment')->setDescription('')->setFiletype('folder'));
        [, $work] = $this->save((new CAssignment())->setTitle('Work')->setDescription('')->setFiletype('file')->setPublicationParent($assignment), $course);
        $this->change($work, ['title' => 'Changed work']);
        self::assertSame([], $this->rows((int) $work->getResourceNode()->getId()));
    }

    public function testADeletedResourceIsNotListed(): void
    {
        [$course, $term] = $this->save((new CGlossary())->setTitle('Old')->setDescription('Text'));
        $this->change($term, ['title' => 'New']);
        self::assertSame(1, $this->history->resources($course, 0, null, '', 1, 20)['totalItems']);
        $this->em->remove($term);
        $this->em->flush();
        self::assertSame(['items' => [], 'totalItems' => 0, 'tools' => []], $this->history->resources($course, 0, null, '', 1, 20));
    }

    public function testAStaleRestoreIsRefusedAndAnotherCourseCannotSeeIt(): void
    {
        [$course, $link] = $this->save((new CLink())->setTitle('Old')->setUrl('https://old.example.org'));
        $this->change($link, ['title' => 'New']);
        $nodeId = (int) $link->getResourceNode()->getId();
        $first = $this->history->versions($course, 0, $nodeId, 1, 20)['items'][1];
        $hash = $this->history->view($course, 0, $first['id'])['currentSha256'];
        $this->change($link, ['title' => 'Newer']);

        $other = $this->createCourse('Other '.bin2hex(random_bytes(5)));

        try {
            $this->history->view($other, 0, $first['id']);
            self::fail('The link belongs to another course.');
        } catch (NotFoundHttpException) {
            self::assertCount(3, $this->rows($nodeId));
        }

        $this->expectException(ConflictHttpException::class);
        $this->history->restore($course, 0, $first['id'], $hash);
    }

    /**
     * @return array{Course, AbstractResource}
     */
    private function save(AbstractResource $resource, ?Course $course = null): array
    {
        $course ??= $this->createCourse('Texts '.bin2hex(random_bytes(5)));
        $resource->setParent($course);
        $resource->setCreator($this->getAdmin());
        $resource->addCourseLink($course);
        $this->em->persist($resource);
        $this->em->flush();

        return [$course, $resource];
    }

    /**
     * Change it as a later request would do.
     *
     * @param array<string, string> $texts
     */
    private function change(AbstractResource $resource, array $texts): void
    {
        $listener = self::getContainer()->get(ResourceTextHistoryListener::class);
        $listener->reset();
        self::getContainer()->get(ResourceTexts::class)->set($resource, $texts);
        $this->em->flush();
        // The title of the node is updated during the flush, and saved by the next one.
        $this->em->flush();
    }

    /**
     * @return ResourceHistory[]
     */
    private function rows(int $nodeId): array
    {
        return $this->em->getRepository(ResourceHistory::class)->findBy(['nodeId' => $nodeId], ['id' => 'ASC']);
    }

    private function operation(ResourceHistory $row): string
    {
        return $this->em->getClassMetadata(ResourceHistory::class)->getFieldValue($row, 'operation');
    }
}
