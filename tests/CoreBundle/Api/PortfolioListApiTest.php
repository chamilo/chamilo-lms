<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\Portfolio;
use Chamilo\CoreBundle\Entity\PortfolioCategory;
use Chamilo\CoreBundle\Entity\PortfolioComment;
use Chamilo\CoreBundle\Entity\PortfolioRelTag;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * The portfolio list: who sees which entry and comment, and how the list is filtered and ordered.
 *
 * @psalm-type Context = array{course: Course, teacher: User, author: User, reader: User}
 */
final class PortfolioListApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAPersonalPortfolioHoldsOnlyTheOwnersEntries(): void
    {
        $owner = $this->createUser('pf_owner');
        $other = $this->createUser('pf_other');
        $this->item($owner, 'Mine hidden', Portfolio::VISIBILITY_HIDDEN);
        $this->item($owner, 'Mine shown', Portfolio::VISIBILITY_VISIBLE);
        $this->item($other, 'Theirs', Portfolio::VISIBILITY_VISIBLE);

        $own = $this->list($owner);

        $this->assertSame('personal', $own['mode']);
        $this->assertNull($own['courseId'] ?? null);
        $this->assertEqualsCanonicalizing(['Mine hidden', 'Mine shown'], $this->titles($own));
        $this->assertSame(2, $own['totalItems']);
        $this->assertTrue($own['canCreate']);
        $this->assertTrue($own['canViewDetails']);
        $this->assertFalse($own['canManageCategories']);
        $this->assertFalse($own['canManageTags']);
        $this->assertTrue($own['items'][0]['canEdit']);
        $this->assertFalse($own['items'][0]['canCopyToOwn']);
        $this->assertSame([], $own['authors']);

        $seen = $this->list($other, ['user' => $owner->getId()]);
        $this->assertSame(['Mine shown'], $this->titles($seen));
        $this->assertSame((int) $owner->getId(), $seen['selectedUserId']);
        $this->assertFalse($seen['canCreate']);
        $this->assertFalse($seen['canViewDetails']);
        $this->assertFalse($seen['items'][0]['canEdit']);
        $this->assertFalse($seen['items'][0]['canDelete']);
        $this->assertTrue($seen['items'][0]['canCopyToOwn']);
    }

    public function testAnUnknownOwnerAndAnAnonymousReaderAreRefused(): void
    {
        $user = $this->createUser('pf_unknown');

        $this->assertSame(400, $this->request($user, ['user' => 999999999]));
        $this->assertSame(401, self::createClient()->request('GET', '/api/portfolio/list')->getStatusCode());
    }

    public function testVisibilityDecidesWhatCourseMembersSee(): void
    {
        $f = $this->portfolioCourse('visibility');
        $this->item($f['author'], 'Shown', Portfolio::VISIBILITY_VISIBLE, $f['course']);
        $this->item($f['author'], 'Hidden', Portfolio::VISIBILITY_HIDDEN, $f['course']);
        $this->item($f['author'], 'Teacher only', Portfolio::VISIBILITY_HIDDEN_EXCEPT_TEACHER, $f['course']);
        $this->item($f['author'], 'For the reader', Portfolio::VISIBILITY_PER_USER, $f['course'], null, $f['reader']);
        $this->item($f['author'], 'For nobody else', Portfolio::VISIBILITY_PER_USER, $f['course']);
        $this->setting('platform.portfolio_advanced_sharing', 'false');

        $query = ['cid' => $f['course']->getId()];
        $this->assertSame(['Shown'], $this->titles($this->list($f['reader'], $query)));
        $teacher = $this->list($f['teacher'], $query);
        $this->assertEqualsCanonicalizing(['Shown', 'Teacher only'], $this->titles($teacher));
        $this->assertTrue($teacher['canManageTags']);
        $this->assertTrue($teacher['items'][0]['canHighlight']);
        $this->assertTrue($teacher['items'][0]['canCopyToStudent']);
        $this->assertFalse($teacher['items'][0]['canEdit']);
        $this->assertCount(5, $this->titles($this->list($f['author'], $query)));

        $this->setting('platform.portfolio_advanced_sharing', 'true');
        $reader = $this->list($f['reader'], $query);
        $this->assertTrue($reader['advancedSharingEnabled']);
        $this->assertEqualsCanonicalizing(['Shown', 'For the reader'], $this->titles($reader));
        $this->assertSame([(int) $f['author']->getId()], array_column($reader['authors'], 'id'));
        $this->assertNull($reader['selectedUserId'] ?? null);
    }

    public function testACourseListIsClosedToOutsidersAndToOwnersOutsideTheCourse(): void
    {
        $f = $this->portfolioCourse('closed');
        $outsider = $this->createUser('pf_outsider_closed');
        $query = ['cid' => $f['course']->getId()];

        $this->assertSame(403, $this->request($outsider, $query));
        $this->assertSame(403, $this->request($f['reader'], $query + ['user' => $outsider->getId()]));
        $this->assertSame(403, $this->request($f['teacher'], $query + ['user' => $outsider->getId()]));
    }

    public function testEntriesOfOtherCoursesStayOutOfACourseList(): void
    {
        $f = $this->portfolioCourse('here');
        $other = $this->portfolioCourse('there');
        $this->item($f['author'], 'Here', Portfolio::VISIBILITY_VISIBLE, $f['course']);
        $this->item($other['author'], 'There', Portfolio::VISIBILITY_VISIBLE, $other['course']);
        $this->item($f['author'], 'Personal', Portfolio::VISIBILITY_VISIBLE);

        $result = $this->list($f['reader'], ['cid' => $f['course']->getId()]);

        $this->assertSame('course', $result['mode']);
        $this->assertSame(['Here'], $this->titles($result));
        $this->item($f['reader'], 'By the reader', Portfolio::VISIBILITY_VISIBLE, $f['course']);
        $byUser = $this->list($f['reader'], ['cid' => $f['course']->getId(), 'user' => $f['author']->getId()]);
        $this->assertSame(['Here'], $this->titles($byUser), 'Only the entries of the chosen author.');
    }

    public function testASessionShowsItsEntriesAndThoseOfTheBaseCourseWhenAllowed(): void
    {
        $f = $this->portfolioCourse('session');
        $session = $this->createSession('pf session');
        $em = $this->getEntityManager();
        $session = $em->find(Session::class, $session->getId());
        $course = $em->find(Course::class, $f['course']->getId());
        $session->addCourse($course);
        $session->addUserInCourse(Session::STUDENT, $em->find(User::class, $f['reader']->getId()), $course);
        $session->addUserInCourse(Session::STUDENT, $em->find(User::class, $f['author']->getId()), $course);
        $em->flush();
        $this->item($f['author'], 'In the session', Portfolio::VISIBILITY_VISIBLE, $f['course'], $session);
        $this->item($f['author'], 'In the course', Portfolio::VISIBILITY_VISIBLE, $f['course']);
        $query = ['cid' => $f['course']->getId(), 'sid' => $session->getId()];

        $this->setting('platform.portfolio_show_base_course_post_in_sessions', 'false');
        $this->assertSame(['In the session'], $this->titles($this->list($f['reader'], $query)));

        $this->setting('platform.portfolio_show_base_course_post_in_sessions', 'true');
        $result = $this->list($f['reader'], $query);
        $this->assertSame((int) $session->getId(), $result['sessionId']);
        $this->assertEqualsCanonicalizing(['In the session', 'In the course'], $this->titles($result));
        $this->assertSame(['In the course'], $this->titles($this->list($f['reader'], ['cid' => $f['course']->getId()])));
    }

    public function testCommentsFollowTheirOwnVisibility(): void
    {
        $f = $this->portfolioCourse('comments');
        $item = $this->item($f['author'], 'Commented', Portfolio::VISIBILITY_VISIBLE, $f['course']);
        $this->comment($item, $f['teacher'], 'Open remark', PortfolioComment::VISIBILITY_VISIBLE, $f['course']);
        $this->comment($item, $f['teacher'], 'Private remark', PortfolioComment::VISIBILITY_PER_USER, $f['course'], $f['author']);
        $query = ['cid' => $f['course']->getId(), 'text' => 'remark'];
        $this->setting('platform.portfolio_advanced_sharing', 'true');

        $matches = fn (User $user): array => array_column($this->list($user, $query)['commentMatches'], 'excerpt');

        $this->assertSame(['Open remark'], $matches($f['reader']));
        $this->assertEqualsCanonicalizing(['Open remark', 'Private remark'], $matches($f['author']));
        $this->assertEqualsCanonicalizing(['Open remark', 'Private remark'], $matches($f['teacher']), 'The teacher wrote both.');
        $listed = $this->list($f['reader'], ['cid' => $f['course']->getId()]);
        $this->assertSame(1, $listed['items'][0]['commentsCount']);
        $this->assertSame(['Open remark'], array_column($listed['items'][0]['lastComments'], 'excerpt'));
        $this->assertSame([], $listed['commentMatches'], 'Without a search there are no matches.');

        $this->setting('platform.portfolio_advanced_sharing', 'false');
        $this->assertSame(['Open remark'], $matches($f['author']));
    }

    public function testTheListIsSearchedAndOrdered(): void
    {
        $user = $this->createUser('pf_search');
        $this->item($user, 'Bravo', Portfolio::VISIBILITY_VISIBLE, null, null, null, 'about rivers');
        $this->item($user, 'Alpha', Portfolio::VISIBILITY_VISIBLE, null, null, null, 'about hills');
        $this->item($user, 'Charlie', Portfolio::VISIBILITY_VISIBLE, null, null, null, 'about rivers too', true);

        $this->assertSame(['Alpha', 'Bravo', 'Charlie'], $this->titles($this->list($user, ['order' => 'alphabetical'])));
        $this->assertEqualsCanonicalizing(['Bravo', 'Charlie'], $this->titles($this->list($user, ['text' => 'rivers'])));
        $this->assertSame(['Alpha'], $this->titles($this->list($user, ['text' => 'Alph'])));
        $this->assertSame(['Charlie'], $this->titles($this->list($user, ['highlighted' => 1])));
        $this->assertSame([], $this->titles($this->list($user, ['date' => '2999-01-01'])));
        $invalid = $this->list($user, ['date' => 'soon', 'order' => 'sideways']);
        $this->assertSame('', $invalid['filters']['date']);
        $this->assertContains($invalid['filters']['order'], ['chronological', 'alphabetical']);
        $this->assertCount(3, $invalid['items']);

        $this->setting('platform.portfolio_order_post_by_alphabetical_order', 'true');
        $this->assertSame(['Alpha', 'Bravo', 'Charlie'], $this->titles($this->list($user)));
    }

    public function testCategoriesAndTagsNarrowACourseList(): void
    {
        $f = $this->portfolioCourse('tags');
        $parent = $this->category('Parent '.uniqid(), true);
        $child = $this->category('Child '.uniqid(), true, $parent);
        $unrelated = $this->category('Hidden '.uniqid(), false);
        $inParent = $this->item($f['author'], 'In parent', Portfolio::VISIBILITY_VISIBLE, $f['course']);
        $inChild = $this->item($f['author'], 'In child', Portfolio::VISIBILITY_VISIBLE, $f['course']);
        $this->item($f['author'], 'Uncategorised', Portfolio::VISIBILITY_VISIBLE, $f['course']);
        $this->file($this->item($f['author'], 'Elsewhere', Portfolio::VISIBILITY_VISIBLE, $f['course']), $unrelated);
        $this->file($inParent, $parent);
        $this->file($inChild, $child);
        $tag = $this->tag($inChild, $f['course'], 'delta');
        $query = ['cid' => $f['course']->getId()];

        $this->assertSame(['In parent'], $this->titles($this->list($f['reader'], $query + ['categoryId' => $parent])));
        $all = $this->list($f['reader'], $query + ['categoryId' => $parent, 'subCategoryIds' => 'all']);
        $this->assertEqualsCanonicalizing(['In parent', 'In child'], $this->titles($all));
        $some = $this->list($f['reader'], $query + ['categoryId' => $parent, 'subCategoryIds' => $child.','.$unrelated]);
        $this->assertEqualsCanonicalizing(['In parent', 'In child'], $this->titles($some));
        $this->assertCount(4, $this->list($f['reader'], $query + ['categoryId' => 999999999])['items']);

        $tagged = $this->list($f['reader'], $query + ['tags' => [$tag, 0]]);
        $this->assertSame(['In child'], $this->titles($tagged));
        $this->assertSame(['delta'], array_column($tagged['items'][0]['tags'], 'label'));
        $this->assertSame($parent, $tagged['items'][0]['category']['parentId']);
        $this->assertContains('delta', array_column($tagged['tags'], 'label'));

        $offered = array_column($tagged['categories'], 'id');
        $this->assertContains($child, $offered);
        $this->assertNotContains($unrelated, $offered, 'Hidden categories are for administrators.');
        $admin = $this->list($this->getAdmin(), $query);
        $this->assertContains($unrelated, array_column($admin['categories'], 'id'));
        $this->assertTrue($admin['canManageCategories']);
    }

    /**
     * @return Context
     */
    private function portfolioCourse(string $prefix): array
    {
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('Portfolio '.$prefix);
        $teacher = $this->createUser('pf_teacher_'.$prefix);
        $author = $this->createUser('pf_author_'.$prefix);
        $reader = $this->createUser('pf_reader_'.$prefix);
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($author);
        $course->addUserAsStudent($reader);
        $courseRepo->update($course);

        return ['course' => $course, 'teacher' => $teacher, 'author' => $author, 'reader' => $reader];
    }

    private function item(
        User $owner,
        string $title,
        int $visibility,
        ?Course $course = null,
        ?Session $session = null,
        ?User $recipient = null,
        string $content = 'Text',
        bool $highlighted = false,
    ): int {
        $em = $this->getEntityManager();
        $owner = $em->find(User::class, $owner->getId());
        $item = (new Portfolio())
            ->setTitle($title)
            ->setContent($content)
            ->setVisibility($visibility)
            ->setIsHighlighted($highlighted)
            ->setCreator($owner)
            ->setParent($owner)
        ;
        $item->setScore(null);
        if (null !== $course) {
            $course = $em->find(Course::class, $course->getId());
            $session = null === $session ? null : $em->find(Session::class, $session->getId());
            $item->addCourseLink($course, $session);
            if (null !== $recipient) {
                $item->addUserLink($em->find(User::class, $recipient->getId()), $course, $session);
            }
        }
        $em->persist($item);
        $em->flush();

        return (int) $item->getId();
    }

    private function comment(
        int $itemId,
        User $author,
        string $content,
        int $visibility,
        Course $course,
        ?User $recipient = null,
    ): void {
        $em = $this->getEntityManager();
        $author = $em->find(User::class, $author->getId());
        $course = $em->find(Course::class, $course->getId());
        $comment = (new PortfolioComment())
            ->setItem($em->find(Portfolio::class, $itemId))
            ->setContent($content)
            ->setDate(new DateTime())
            ->setVisibility($visibility)
            ->setCreator($author)
            ->setParent($author)
        ;
        $comment->setIsImportant(false);
        $comment->setScore(null);
        $comment->addCourseLink($course);
        if (null !== $recipient) {
            $comment->addUserLink($em->find(User::class, $recipient->getId()), $course);
        }
        $em->persist($comment);
        $em->flush();
    }

    private function category(string $title, bool $visible, ?int $parentId = null): int
    {
        $em = $this->getEntityManager();
        $category = (new PortfolioCategory())->setTitle($title)->setDescription('')->setIsVisible($visible);
        $category->setUser($this->getAdmin());
        $category->setParent(null === $parentId ? null : $em->find(PortfolioCategory::class, $parentId));
        $em->persist($category);
        $em->flush();
        $em->clear();

        return (int) $category->getId();
    }

    private function file(int $itemId, int $categoryId): void
    {
        $em = $this->getEntityManager();
        $em->find(Portfolio::class, $itemId)->setCategory($em->find(PortfolioCategory::class, $categoryId));
        $em->flush();
    }

    private function tag(int $itemId, Course $course, string $label): int
    {
        $em = $this->getEntityManager();
        $field = $em->getRepository(ExtraField::class)->findOneBy(['itemType' => ExtraField::PORTFOLIO_TYPE, 'variable' => 'tags']);
        if (null === $field) {
            $field = (new ExtraField())
                ->setItemType(ExtraField::PORTFOLIO_TYPE)
                ->setVariable('tags')
                ->setDisplayText('Tags')
                ->setValueType(ExtraField::FIELD_TYPE_TAG)
            ;
            $em->persist($field);
        }
        $tag = (new Tag())->setTag($label)->setField($field)->setCount(1);
        $em->persist($tag);
        $relation = (new ExtraFieldRelTag())->setItemId($itemId)->setField($field)->setTag($tag);
        $em->persist($relation);
        $link = (new PortfolioRelTag())->setTag($tag)->setCourse($em->find(Course::class, $course->getId()))->setSession(null);
        $em->persist($link);
        $em->flush();

        return (int) $tag->getId();
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function request(User $user, array $query): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/api/portfolio/list?'.http_build_query($query))
            ->getStatusCode()
        ;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function list(User $user, array $query = []): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/api/portfolio/list?'.http_build_query($query))
        ;
        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->toArray();
    }

    /**
     * @param array<string, mixed> $list
     *
     * @return list<string>
     */
    private function titles(array $list): array
    {
        return array_column($list['items'], 'title');
    }
}
