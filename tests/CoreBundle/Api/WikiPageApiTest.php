<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CWiki;
use Chamilo\CourseBundle\Entity\CWikiConf;
use Chamilo\CourseBundle\Entity\CWikiDiscuss;
use Chamilo\CourseBundle\Entity\CWikiMailcue;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Writing in the wiki: who may create, change, protect, discuss, restore and delete pages, and what each action
 * leaves behind. Learners share the pages of a course, so a lock, a protection or a hidden page must really hold.
 *
 * @psalm-type Context = array{course: Course, teacher: User, learner: User, other: User}
 */
final class WikiPageApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAPageIsCreatedReadAndShownWithWhatEachUserMayDo(): void
    {
        $f = $this->wikiCourse('create');

        $empty = $this->get($f, '/api/wiki/page', $f['learner']);
        $form = $this->get($f, '/api/wiki/form', $f['teacher']);
        $home = $this->create($f, $f['teacher'], 'Home', '<p>Welcome to [[Rules]]</p>');

        $this->assertSame(200, $empty['status'], json_encode($empty['data']));
        $this->assertFalse($empty['data']['exists']);
        $this->assertSame(200, $form['status'], json_encode($form['data']));
        $this->assertTrue($form['data']['isNew']);
        $this->assertTrue($form['data']['canManage']);
        $this->assertSame(201, $home['status'], json_encode($home['data']));
        $this->assertSame('index', $home['data']['reflink'], 'The home page has a fixed reference.');
        $this->assertSame(1, $home['data']['version']);

        $asTeacher = $this->get($f, '/api/wiki/page', $f['teacher'])['data'];
        $asLearner = $this->get($f, '/api/wiki/page', $f['learner'])['data'];
        $this->assertTrue($asTeacher['exists']);
        $this->assertTrue($asTeacher['canManage']);
        $this->assertTrue($asTeacher['canDelete']);
        $this->assertFalse($asLearner['canManage']);
        $this->assertFalse($asLearner['canDelete']);
        $this->assertStringContainsString('Welcome to', $asLearner['content']);
    }

    public function testATitleIsNeededAndCannotBeUsedTwice(): void
    {
        $f = $this->wikiCourse('title');
        $this->create($f, $f['teacher'], 'Rules', '<p>one</p>');

        $this->assertSame(409, $this->create($f, $f['learner'], 'Rules', '<p>two</p>')['status']);
        $this->assertSame(400, $this->create($f, $f['learner'], '   ', '<p>two</p>')['status']);
        $this->assertSame(400, $this->create($f, $f['learner'], str_repeat('a', 300), '<p>two</p>')['status']);
        $this->assertSame(400, $this->create($f, $f['learner'], 'Progress', '<p>x</p>', ['progress' => 15])['status']);
    }

    public function testALearnerMustHoldTheLockOfAPageToSaveIt(): void
    {
        $f = $this->wikiCourse('locking');
        $pageId = $this->create($f, $f['teacher'], 'Shared', '<p>first</p>')['data']['pageId'];

        $unlocked = $this->update($f, $f['learner'], $pageId, 1, '<p>second</p>');
        $lock = $this->post($f, '/api/wiki/page/'.$pageId.'/lock', $f['learner']);
        $taken = $this->post($f, '/api/wiki/page/'.$pageId.'/lock', $f['other']);
        $stolen = $this->post($f, '/api/wiki/page/'.$pageId.'/unlock', $f['other']);
        $saved = $this->update($f, $f['learner'], $pageId, 1, '<p>second</p>', ['comment' => 'mine']);
        $outdated = $this->update($f, $f['teacher'], $pageId, 1, '<p>third</p>');

        $this->assertSame(409, $unlocked['status'], 'No lock, no save.');
        $this->assertSame(201, $lock['status'], json_encode($lock['data']));
        $this->assertTrue($lock['data']['lockAcquired']);
        $this->assertSame(409, $taken['status'], 'Someone else is editing.');
        $this->assertSame(403, $stolen['status'], 'A lock is released by its owner or by a manager.');
        $this->assertSame(201, $saved['status'], json_encode($saved['data']));
        $this->assertSame(2, $saved['data']['version']);
        $this->assertSame(409, $outdated['status'], 'The page changed since it was opened.');
        $this->assertSame(201, $this->post($f, '/api/wiki/page/'.$pageId.'/lock', $f['other'])['status'], 'Saving released the lock.');
        $this->assertSame(201, $this->post($f, '/api/wiki/page/'.$pageId.'/unlock', $f['teacher'])['status']);
        $this->assertSame(404, $this->post($f, '/api/wiki/page/999999/lock', $f['learner'])['status']);
    }

    public function testHidingAndProtectingAPageHoldsAgainstLearners(): void
    {
        $f = $this->wikiCourse('protect');
        $pageId = $this->create($f, $f['teacher'], 'Exam', '<p>answers</p>')['data']['pageId'];

        $this->assertSame(403, $this->post($f, '/api/wiki/page/'.$pageId.'/visibility', $f['learner'], ['enabled' => false])['status']);
        $protected = $this->post($f, '/api/wiki/page/'.$pageId.'/protection', $f['teacher'], ['enabled' => true]);
        $this->assertSame(204, $protected['status'], json_encode($protected['data']));
        $this->assertSame(1, $this->latest($f, $pageId)->getEditlock());
        $this->assertSame(403, $this->post($f, '/api/wiki/page/'.$pageId.'/lock', $f['learner'])['status']);

        $this->assertSame(204, $this->post($f, '/api/wiki/page/'.$pageId.'/visibility', $f['teacher'], ['enabled' => false])['status']);
        $this->assertSame(0, $this->latest($f, $pageId)->getVisibility());
        $this->assertSame(403, $this->get($f, '/api/wiki/page', $f['learner'], ['title' => 'exam'])['status']);
        $this->assertSame(200, $this->get($f, '/api/wiki/page', $f['teacher'], ['title' => 'exam'])['status']);
    }

    public function testTheTeacherCanStopLearnersFromAddingPages(): void
    {
        $f = $this->wikiCourse('addlock');
        $this->assertSame(404, $this->post($f, '/api/wiki/context/add-lock', $f['teacher'], ['enabled' => true])['status'], 'Nothing to lock yet.');
        $home = $this->create($f, $f['teacher'], 'Home', '<p>home</p>')['data']['pageId'];

        $locked = $this->post($f, '/api/wiki/context/add-lock', $f['teacher'], ['enabled' => true]);

        $this->assertSame(204, $locked['status'], json_encode($locked['data']));
        $this->assertSame(0, $this->latest($f, $home)->getAddlock());
        $this->assertSame(403, $this->create($f, $f['learner'], 'New page', '<p>x</p>')['status']);
        $this->post($f, '/api/wiki/context/add-lock', $f['teacher'], ['enabled' => false]);
        $this->assertSame(201, $this->create($f, $f['learner'], 'New page', '<p>x</p>')['status']);
    }

    public function testSubscriptionsToAPageAndToTheWholeWikiAreStoredAndRemoved(): void
    {
        $f = $this->wikiCourse('watch');
        $pageId = $this->create($f, $f['teacher'], 'News', '<p>x</p>')['data']['pageId'];
        $url = '/api/wiki/page/'.$pageId.'/subscription';

        $this->post($f, $url, $f['teacher'], ['enabled' => true]);
        $this->post($f, $url, $f['teacher'], ['enabled' => true]);
        $this->post($f, '/api/wiki/context/subscription', $f['teacher'], ['enabled' => true]);

        $this->assertSame(['watch:news', 'wiki'], $this->cues($f), 'Subscribing twice stores one subscription.');
        $this->post($f, $url, $f['teacher'], ['enabled' => false]);
        $this->post($f, '/api/wiki/context/subscription', $f['teacher'], ['enabled' => false]);
        $this->assertSame([], $this->cues($f));
    }

    public function testDeletingAPageRemovesItsVersionsAndDiscussion(): void
    {
        $f = $this->wikiCourse('delete');
        $pageId = $this->create($f, $f['teacher'], 'Draft', '<p>one</p>')['data']['pageId'];
        $this->update($f, $f['teacher'], $pageId, 1, '<p>two</p>');
        $this->create($f, $f['teacher'], 'Kept', '<p>x</p>');
        $this->post($f, '/api/wiki/page/'.$pageId.'/discussion', $f['learner'], ['comment' => 'Nice']);

        $this->assertSame(403, $this->post($f, '/api/wiki/page/'.$pageId.'/delete', $f['learner'])['status']);
        $deleted = $this->post($f, '/api/wiki/page/'.$pageId.'/delete', $f['teacher']);

        $this->assertSame(204, $deleted['status'], json_encode($deleted['data']));
        $this->assertSame(['Kept'], $this->storedTitles($f));
        $this->assertSame([], $this->getEntityManager()->getRepository(CWikiDiscuss::class)->findBy(['cId' => $f['course']->getId()]));

        $all = $this->post($f, '/api/wiki/context/delete', $f['teacher']);
        $this->assertSame(204, $all['status'], json_encode($all['data']));
        $this->assertSame([], $this->storedTitles($f));
        $this->assertSame(404, $this->post($f, '/api/wiki/context/delete', $f['teacher'])['status']);
    }

    public function testDiscussionCommentsAreRatedAndTheTeacherControlsThem(): void
    {
        $f = $this->wikiCourse('talk');
        $pageId = $this->create($f, $f['teacher'], 'Debate', '<p>x</p>')['data']['pageId'];
        $url = '/api/wiki/page/'.$pageId.'/discussion';

        $first = $this->post($f, $url, $f['learner'], ['comment' => 'Good', 'rating' => 8]);
        $this->assertSame(204, $first['status'], json_encode($first['data']));
        $this->post($f, $url, $f['other'], ['comment' => 'Fine', 'rating' => 4]);
        $this->assertSame(400, $this->post($f, $url, $f['other'], ['comment' => '  '])['status']);
        $this->assertSame(400, $this->post($f, $url, $f['other'], ['comment' => 'x', 'rating' => 11])['status']);

        $read = $this->get($f, $url, $f['learner']);
        $this->assertSame(200, $read['status'], json_encode($read['data']));
        $this->assertSame(2, $read['data']['commentCount']);
        $this->assertEquals(6, $read['data']['averageRating']);
        $this->assertFalse($read['data']['canManage']);

        $this->assertSame(403, $this->post($f, $url.'/rating', $f['learner'], ['enabled' => false])['status']);
        $this->post($f, $url.'/rating', $f['teacher'], ['enabled' => false]);
        $this->assertSame(403, $this->post($f, $url, $f['other'], ['comment' => 'x', 'rating' => 1])['status']);
        $this->post($f, $url.'/commenting', $f['teacher'], ['enabled' => false]);
        $this->assertSame(403, $this->post($f, $url, $f['other'], ['comment' => 'x'])['status']);
        $this->post($f, $url.'/visibility', $f['teacher'], ['enabled' => false]);
        $this->assertSame(403, $this->get($f, $url, $f['learner'])['status']);

        $this->post($f, $url.'/visibility', $f['teacher'], ['enabled' => true]);
        $this->post($f, $url.'/subscription', $f['learner'], ['enabled' => true]);
        $this->assertSame(['watchdisc:debate'], $this->cues($f));
        $this->post($f, $url.'/subscription', $f['learner'], ['enabled' => false]);
        $this->assertSame([], $this->cues($f));
    }

    public function testAnOldVersionIsComparedAndRestoredAsANewOne(): void
    {
        $f = $this->wikiCourse('history');
        $first = $this->create($f, $f['teacher'], 'Story', '<p>the old text</p>')['data'];
        $pageId = $first['pageId'];
        $second = $this->update($f, $f['teacher'], $pageId, 1, '<p>the new text</p>')['data'];
        $url = '/api/wiki/page/'.$pageId.'/history';

        $history = $this->get($f, $url, $f['teacher']);
        $selected = $this->get($f, $url, $f['teacher'], ['versionIid' => $first['iid']]);
        $compared = $this->get($f, $url, $f['teacher'], ['oldIid' => $first['iid'], 'newIid' => $second['iid'], 'mode' => 'line']);
        $words = $this->get($f, $url, $f['teacher'], ['oldIid' => $first['iid'], 'newIid' => $second['iid'], 'mode' => 'word']);

        $this->assertSame(200, $history['status'], json_encode($history['data']));
        $this->assertCount(2, $history['data']['versions']);
        $this->assertStringContainsString('the old text', json_encode($selected['data']['selectedVersion']));
        $this->assertSame(200, $compared['status'], json_encode($compared['data']));
        $this->assertStringContainsString('old', json_encode($compared['data']['comparison']));
        $this->assertSame(200, $words['status'], json_encode($words['data']));

        $restore = '/api/wiki/page/'.$pageId.'/restore';
        $this->assertSame(409, $this->post($f, $restore, $f['teacher'], ['versionIid' => $second['iid']])['status'], 'It is the current one.');
        $this->assertSame(400, $this->post($f, $restore, $f['teacher'], ['versionIid' => 0])['status']);
        $this->assertSame(404, $this->post($f, $restore, $f['teacher'], ['versionIid' => 999999])['status']);
        $restored = $this->post($f, $restore, $f['teacher'], ['versionIid' => $first['iid']]);
        $this->assertSame(201, $restored['status'], json_encode($restored['data']));
        $this->assertSame(3, $restored['data']['restoredVersion']);
        $this->assertStringContainsString('the old text', $this->get($f, '/api/wiki/page', $f['teacher'], ['title' => 'story'])['data']['content']);
    }

    public function testAnAssignmentGivesEachLearnerAPageAndEnforcesItsLimits(): void
    {
        $f = $this->wikiCourse('assign');

        $plain = $this->create($f, $f['learner'], 'Mine', '<p>x</p>', ['createAssignment' => true]);
        $onHome = $this->create($f, $f['teacher'], 'Home', '<p>x</p>', ['createAssignment' => true]);
        $badDates = $this->create($f, $f['teacher'], 'Essay', '<p>x</p>', ['createAssignment' => true, 'startDate' => '2030-01-02T00:00:00+00:00', 'endDate' => '2030-01-01T00:00:00+00:00']);
        $created = $this->create($f, $f['teacher'], 'Essay', '<p>Write about rivers</p>', [
            'createAssignment' => true,
            'task' => '<p>Three words</p>',
            'maxWords' => 1000,
            'maxVersions' => 2,
            'feedback1' => 'Start',
            'feedbackProgress1' => 10,
        ]);

        $this->assertSame(201, $plain['status'], json_encode($plain['data']));
        $this->assertSame(0, $plain['data']['assignment'], 'A learner gets an ordinary page, never an assignment.');
        $this->assertSame(201, $onHome['status'], json_encode($onHome['data']));
        $this->assertSame(0, $onHome['data']['assignment'], 'The home page is never turned into an assignment.');
        $this->assertSame(400, $badDates['status']);
        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $this->assertCount(5, $this->storedTitles($f), 'The learner page, the home page, one for the teacher and one for each of the two learners.');

        $own = $this->getEntityManager()->getRepository(CWiki::class)->findOneBy(['cId' => $f['course']->getId(), 'userId' => $f['learner']->getId(), 'assignment' => 2]);
        $this->assertNotNull($own);
        $pageId = (int) $own->getPageId();
        $this->assertSame(403, $this->post($f, '/api/wiki/page/'.$pageId.'/lock', $f['other'])['status'], 'The work of another learner.');
        $this->assertSame(201, $this->post($f, '/api/wiki/page/'.$pageId.'/lock', $f['learner'])['status']);
        $this->assertSame(201, $this->update($f, $f['learner'], $pageId, 1, '<p>my river</p>')['status']);
        $this->post($f, '/api/wiki/page/'.$pageId.'/lock', $f['learner']);
        $this->assertSame(409, $this->update($f, $f['learner'], $pageId, 2, '<p>again</p>')['status'], 'No third version.');

        $this->assertNotNull($this->getEntityManager()->getRepository(CWikiConf::class)->findOneBy(['cId' => $f['course']->getId()]));
    }

    public function testCategoriesAndSettingsBelongToTheTeacher(): void
    {
        $f = $this->wikiCourse('settings');

        $this->assertSame(403, $this->post($f, '/api/wiki/categories', $f['teacher'], ['title' => 'Early'])['status'], 'Disabled by default.');
        $this->assertSame(403, $this->post($f, '/api/wiki/settings', $f['learner'], ['enabled' => true, 'categoriesEnabled' => true])['status']);
        $saved = $this->post($f, '/api/wiki/settings', $f['teacher'], ['enabled' => true, 'categoriesEnabled' => true, 'htmlStrictFiltering' => false]);
        $this->assertSame(204, $saved['status'], json_encode($saved['data']));
        $this->assertTrue($this->get($f, '/api/wiki/settings', $f['teacher'])['data']['categoriesEnabled']);

        $this->assertSame(403, $this->post($f, '/api/wiki/categories', $f['learner'], ['title' => 'Mine'])['status']);
        $this->assertSame(400, $this->post($f, '/api/wiki/categories', $f['teacher'], ['title' => ' '])['status']);
        $this->assertSame(204, $this->post($f, '/api/wiki/categories', $f['teacher'], ['title' => 'Science'])['status']);
        $parentId = $this->categories($f)['Science'];
        $this->assertSame(204, $this->post($f, '/api/wiki/categories', $f['teacher'], ['title' => 'Rivers', 'parentId' => $parentId])['status']);
        $childId = $this->categories($f)['Rivers'];
        $this->assertSame(400, $this->patch($f, '/api/wiki/categories/'.$parentId, $f['teacher'], ['title' => 'Science', 'parentId' => $childId])['status'], 'No cycle.');
        $this->assertSame(204, $this->patch($f, '/api/wiki/categories/'.$childId, $f['teacher'], ['title' => 'Lakes'])['status']);
        $this->assertSame(404, $this->patch($f, '/api/wiki/categories/999999', $f['teacher'], ['title' => 'Ghost'])['status']);

        $page = $this->create($f, $f['teacher'], 'Water', '<p>x</p>', ['categoryIds' => [$parentId]]);
        $this->assertSame([$parentId], $page['data']['categoryIds'], json_encode($page['data']));

        $this->assertSame(204, $this->post($f, '/api/wiki/categories/'.$childId.'/delete', $f['teacher'])['status']);
        $this->assertSame(['Science'], array_keys($this->categories($f)));

        $this->post($f, '/api/wiki/settings', $f['teacher'], ['enabled' => false]);
        $this->assertSame(403, $this->get($f, '/api/wiki/page', $f['teacher'])['status'], 'The tool is off.');
    }

    public function testAPageCanBeExportedToTheCourseDocumentsByTheTeacher(): void
    {
        $f = $this->wikiCourse('export');
        $pageId = $this->create($f, $f['teacher'], 'Handout', '<p>keep this</p>')['data']['pageId'];
        $url = '/api/wiki/page/'.$pageId.'/export/document';

        $this->assertSame(403, $this->post($f, $url, $f['learner'])['status']);
        $exported = $this->post($f, $url, $f['teacher']);

        $this->assertSame(204, $exported['status'], json_encode($exported['data']));
        $document = $this->getEntityManager()->getRepository(CDocument::class)->findOneBy(['title' => 'Handout.html']);
        $this->assertNotNull($document);
        $this->assertSame(404, $this->post($f, '/api/wiki/page/999999/export/document', $f['teacher'])['status']);
    }

    public function testAnOutsiderCanNeitherWriteNorUseAnotherCoursesWiki(): void
    {
        $f = $this->wikiCourse('outsider');
        $outsider = $this->createUser('wp_stranger');
        $course = $this->getEntityManager()->find(Course::class, $f['course']->getId());
        $course->setVisibility(Course::REGISTERED);
        $this->getEntityManager()->flush();
        $pageId = $this->create($f, $f['teacher'], 'Private', '<p>x</p>')['data']['pageId'];

        $this->assertSame(403, $this->create($f, $outsider, 'Spam', '<p>x</p>')['status']);
        $this->assertSame(403, $this->post($f, '/api/wiki/page/'.$pageId.'/lock', $outsider)['status']);
        $this->assertSame(403, $this->post($f, '/api/wiki/page/'.$pageId.'/discussion', $outsider, ['comment' => 'x'])['status']);
        $this->assertSame(403, $this->get($f, '/api/wiki/page/'.$pageId.'/history', $outsider)['status']);
    }

    /**
     * @return Context
     */
    private function wikiCourse(string $prefix): array
    {
        $course = $this->createCourse('Wiki page '.$prefix);
        $teacher = $this->createUser('wp_teacher_'.$prefix);
        $learner = $this->createUser('wp_learner_'.$prefix);
        $other = $this->createUser('wp_other_'.$prefix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($other);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return ['course' => $course, 'teacher' => $teacher, 'learner' => $learner, 'other' => $other];
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $extra
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function create(array $f, User $as, string $title, string $content, array $extra = []): array
    {
        return $this->post($f, '/api/wiki/page', $as, $extra + ['title' => $title, 'reflink' => '', 'content' => $content]);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $extra
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function update(array $f, User $as, int $pageId, int $baseVersion, string $content, array $extra = []): array
    {
        return $this->post($f, '/api/wiki/page/'.$pageId, $as, $extra + ['content' => $content, 'baseVersion' => $baseVersion]);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $query
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function get(array $f, string $url, User $as, array $query = []): array
    {
        return $this->send('GET', $f, $url, $as, $query, []);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function post(array $f, string $url, User $as, array $body = []): array
    {
        return $this->send('POST', $f, $url, $as, [], ['json' => (object) $body]);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function patch(array $f, string $url, User $as, array $body): array
    {
        return $this->send('PATCH', $f, $url, $as, [], ['json' => $body, 'headers' => ['Content-Type' => 'application/merge-patch+json']]);
    }

    /**
     * @param Context $f
     */
    private function latest(array $f, int $pageId): CWiki
    {
        $this->getEntityManager()->clear();
        $wiki = $this->getEntityManager()->getRepository(CWiki::class)->findOneBy(['cId' => $f['course']->getId(), 'pageId' => $pageId], ['version' => 'DESC']);
        $this->assertNotNull($wiki);

        return $wiki;
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $query
     * @param array<string, mixed> $options
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function send(string $method, array $f, string $url, User $as, array $query, array $options): array
    {
        $query += [
            'cid' => $f['course']->getId(),
            'sid' => 0,
            'gid' => 0,
            'node' => $f['course']->getResourceNode()->getId(),
        ];
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($as))
            ->request($method, $url.'?'.http_build_query($query), $options)
        ;

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true) ?? []];
    }

    /**
     * @param Context $f
     *
     * @return list<string>
     */
    private function cues(array $f): array
    {
        $this->getEntityManager()->clear();
        $types = array_map(
            static fn (CWikiMailcue $cue): string => (string) $cue->getType(),
            $this->getEntityManager()->getRepository(CWikiMailcue::class)->findBy(['cId' => $f['course']->getId()]),
        );
        sort($types);

        return $types;
    }

    /**
     * The title of every stored page, once per page.
     *
     * @param Context $f
     *
     * @return list<string>
     */
    private function storedTitles(array $f): array
    {
        $this->getEntityManager()->clear();
        $titles = [];
        foreach ($this->getEntityManager()->getRepository(CWiki::class)->findBy(['cId' => $f['course']->getId()]) as $wiki) {
            $titles[$wiki->getPageId()] = $wiki->getTitle();
        }

        return array_values($titles);
    }

    /**
     * @param Context $f
     *
     * @return array<string, int> category id by title
     */
    private function categories(array $f): array
    {
        $result = $this->get($f, '/api/wiki/categories', $f['teacher']);
        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $found = [];
        $walk = static function (array $categories) use (&$walk, &$found): void {
            foreach ($categories as $category) {
                $found[(string) $category['title']] = (int) $category['id'];
                $walk($category['children'] ?? []);
            }
        };
        $walk($result['data']['categories']);

        return $found;
    }
}
