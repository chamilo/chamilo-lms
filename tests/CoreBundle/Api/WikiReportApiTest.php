<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CWiki;
use Chamilo\CourseBundle\Entity\CWikiConf;
use Chamilo\CourseBundle\Entity\CWikiMailcue;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

use const JSON_THROW_ON_ERROR;

/**
 * The wiki reports tell a teacher what happens in the wiki and a learner what they may open. A learner must never
 * be shown a hidden page or the detailed statistics, and every list has to follow the sort and the page asked for.
 *
 * @psalm-type Context = array{course: Course, teacher: User, learner: User, author: User}
 */
final class WikiReportApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheListOfAllPagesShowsTheLatestVersionOfEachPageAndHidesTheHiddenOnesFromLearners(): void
    {
        $f = $this->wikiCourse('all');

        $asTeacher = $this->report($f, 'all', $f['teacher']);
        $asLearner = $this->report($f, 'all', $f['learner']);

        $this->assertSame(200, $asTeacher['status'], json_encode($asTeacher['data']));
        $this->assertSame(['Alpha', 'Beta', 'Gamma', 'Secret'], $this->titles($asTeacher), 'A teacher sees the hidden page too, sorted by title.');
        $this->assertSame(4, $asTeacher['data']['totalItems']);
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->titles($asLearner), 'A learner does not.');
        $alpha = $asTeacher['data']['items'][0];
        $this->assertSame(2, $alpha['version'], 'Only the latest version of Alpha is listed.');
        $this->assertSame('Alpha, second version', $alpha['comment']);
        $this->assertSame($f['teacher']->getFullName(), $alpha['authorName']);
        $this->assertSame(80, $alpha['progress'], 'The stored progress 8 is shown as a percentage.');
        $this->assertSame(5, $alpha['hits'], 'The visits of the version, not of the whole page.');
        $this->assertTrue($alpha['visible']);
        $this->assertFalse($asTeacher['data']['items'][3]['visible']);
        $this->assertSame('All pages', $asTeacher['data']['title']);
        $this->assertSame('all', $asTeacher['data']['report']);
    }

    public function testWhatTheUserMayDoIsReportedWithTheListAndNotOnlyChecked(): void
    {
        $f = $this->wikiCourse('flags');
        $this->subscribe($f, $f['teacher']);

        $teacher = $this->report($f, 'all', $f['teacher'])['data'];
        $learner = $this->report($f, 'all', $f['learner'])['data'];

        $this->assertTrue($teacher['canManage']);
        $this->assertTrue($teacher['canCreate']);
        $this->assertTrue($teacher['canDeleteWiki']);
        $this->assertTrue($teacher['canSubscribeAll']);
        $this->assertTrue($teacher['allChangesSubscribed'], 'The teacher subscribed to every change.');
        $this->assertFalse($learner['canManage']);
        $this->assertFalse($learner['canDeleteWiki']);
        $this->assertFalse($learner['canSubscribeAll']);
        $this->assertFalse($learner['allChangesSubscribed']);
        $this->assertTrue($learner['canCreate'], 'Learners may add pages while the course allows it.');
        $this->assertContains('statistics', array_column($teacher['availableReports'], 'value'));
        $this->assertNotContains('statistics', array_column($learner['availableReports'], 'value'), 'Statistics are for managers.');
        $this->assertNull($teacher['sessionId'] ?? null);
        $this->assertSame((int) $f['course']->getId(), $teacher['courseId']);

        $this->page($f, 'notes', 'Notes', '<p>mine</p>', 1, (int) $f['learner']->getId(), ['assignment' => 2]);
        $this->page($f, 'plain', 'Plain', '<p>open</p>', 1, (int) $f['author']->getId());

        $canEdit = array_column($this->report($f, 'all', $f['learner'])['data']['items'], 'canEdit', 'title');
        $this->assertSame(
            ['Alpha' => false, 'Beta' => false, 'Gamma' => false, 'Notes' => true, 'Plain' => true],
            $canEdit,
            'A learner cannot edit a teacher assignment page, the assignment of someone else or a protected page.',
        );
        $this->assertSame([true, true, true, true, true, true], array_column($this->report($f, 'all', $f['teacher'])['data']['items'], 'canEdit'));
    }

    public function testLearnersCannotCreatePagesWhenTheTeacherLockedTheAdditions(): void
    {
        $f = $this->wikiCourse('lock');
        $em = $this->getEntityManager();
        foreach ($em->getRepository(CWiki::class)->findBy(['cId' => $f['course']->getId()]) as $wiki) {
            $wiki->setAddlock(0);
        }
        $em->flush();

        $this->assertFalse($this->report($f, 'all', $f['learner'])['data']['canCreate']);
        $this->assertTrue($this->report($f, 'all', $f['teacher'])['data']['canCreate']);
    }

    public function testTheLatestChangesListEveryVersionNewestFirst(): void
    {
        $f = $this->wikiCourse('recent');

        $result = $this->report($f, 'recent', $f['teacher']);

        $this->assertSame(200, $result['status']);
        $this->assertSame('Latest changes', $result['data']['title']);
        $this->assertSame(5, $result['data']['totalItems'], 'Four pages, one of them with two versions, hidden page included.');
        $this->assertSame('updatedAt', $result['data']['sortBy']);
        $this->assertSame('desc', $result['data']['sortOrder']);
        $dates = array_column($result['data']['items'], 'updatedAt');
        $sorted = $dates;
        rsort($sorted);
        $this->assertSame($sorted, $dates);
        $this->assertSame(['Secret', 'Gamma', 'Beta', 'Alpha', 'Alpha'], $this->titles($result));
        $this->assertSame([false, false, false, false, false], array_column($result['data']['items'], 'canEdit'), 'Old versions are not edited from this list.');
        $this->assertSame(['Gamma', 'Beta', 'Alpha', 'Alpha'], $this->titles($this->report($f, 'recent', $f['learner'])));
    }

    public function testPagesSortAndPaginateAsAsked(): void
    {
        $f = $this->wikiCourse('page');

        $second = $this->report($f, 'all', $f['teacher'], ['itemsPerPage' => 2, 'page' => 2]);
        $descending = $this->report($f, 'all', $f['teacher'], ['sortBy' => 'title', 'sortOrder' => 'desc']);
        $byHits = $this->report($f, 'all', $f['teacher'], ['sortBy' => 'hits', 'sortOrder' => 'desc']);
        $byAuthor = $this->report($f, 'all', $f['teacher'], ['sortBy' => 'authorName', 'sortOrder' => 'asc']);
        $unknownSort = $this->report($f, 'all', $f['teacher'], ['sortBy' => 'password', 'sortOrder' => 'desc']);
        $capped = $this->report($f, 'all', $f['teacher'], ['itemsPerPage' => 5000, 'page' => -3]);
        $none = $this->report($f, 'all', $f['teacher'], ['itemsPerPage' => 0]);

        $this->assertSame(['Gamma', 'Secret'], $this->titles($second));
        $this->assertSame(4, $second['data']['totalItems'], 'The total ignores the page.');
        $this->assertSame(2, $second['data']['page']);
        $this->assertSame(['Secret', 'Gamma', 'Beta', 'Alpha'], $this->titles($descending));
        $this->assertSame('Alpha', $this->titles($byHits)[0], 'Sorted by number as a number: 8 before 3.');
        $this->assertSame($this->namesByTitle($byAuthor), $this->namesByTitle($byAuthor, true), 'Authors are in alphabetical order.');
        $this->assertSame('title', $unknownSort['data']['sortBy'], 'A column that does not exist is replaced by the default.');
        $this->assertSame(100, $capped['data']['itemsPerPage'], 'A page holds 100 items at most.');
        $this->assertSame(1, $capped['data']['page'], 'The first page is the smallest.');
        $this->assertSame(1, $none['data']['itemsPerPage']);
        $this->assertCount(1, $none['data']['items']);
    }

    public function testSearchNeedsATermOfThreeLettersAndLooksInTitlesContentAndOldVersions(): void
    {
        $f = $this->wikiCourse('search');

        $empty = $this->report($f, 'search', $f['teacher']);
        $short = $this->report($f, 'search', $f['teacher'], ['search' => 'al']);
        $title = $this->report($f, 'search', $f['teacher'], ['search' => 'ALP']);
        $inContent = $this->report($f, 'search', $f['teacher'], ['search' => 'zebra']);
        $contentSearch = $this->report($f, 'search', $f['teacher'], ['search' => 'zebra', 'searchContent' => 'true']);
        $old = $this->report($f, 'search', $f['teacher'], ['search' => 'first draft', 'searchContent' => 'true']);
        $allVersions = $this->report($f, 'search', $f['teacher'], ['search' => 'first draft', 'searchContent' => 'true', 'allVersions' => 'true']);
        $hidden = $this->report($f, 'search', $f['learner'], ['search' => 'secret']);

        $this->assertSame(200, $empty['status']);
        $this->assertSame([], $empty['data']['items'], 'Nothing is searched without a term.');
        $this->assertSame(400, $short['status'], 'Two letters are too short.');
        $this->assertSame(['Alpha'], $this->titles($title), 'The match ignores case.');
        $this->assertSame([], $this->titles($inContent), 'The content is only searched on request.');
        $this->assertSame(['Beta'], $this->titles($contentSearch));
        $this->assertSame([], $this->titles($old), 'The latest version no longer has the old text.');
        $this->assertSame(['Alpha'], $this->titles($allVersions));
        $this->assertSame(1, $allVersions['data']['items'][0]['version'], 'The old version is the one listed.');
        $this->assertSame([], $this->titles($hidden), 'A learner cannot find a hidden page.');
        $this->assertSame('zebra', $contentSearch['data']['search']);
        $this->assertTrue($contentSearch['data']['searchContent']);
    }

    public function testTheBacklinksOfAPageAreThePagesThatLinkToIt(): void
    {
        $f = $this->wikiCourse('back');

        $result = $this->report($f, 'backlinks', $f['teacher'], ['target' => 'beta']);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertSame(['Alpha'], $this->titles($result), 'Only Alpha links to Beta.');
        $this->assertSame('beta', $result['data']['targetReflink']);
        $this->assertSame('Beta', $result['data']['targetTitle']);
        $this->assertSame(['Beta'], $this->titles($this->report($f, 'backlinks', $f['teacher'], ['target' => 'alpha'])), 'And Beta links back.');
        $this->assertSame(['Gamma'], $this->titles($this->report($f, 'backlinks', $f['teacher'], ['target' => 'gamma'])), 'Only Gamma itself links to Gamma.');
        $this->assertSame(400, $this->report($f, 'backlinks', $f['teacher'], ['target' => 'nothing_here'])['status'], 'The page has to exist.');
        $this->assertSame(200, $this->report($f, 'backlinks', $f['teacher'], ['target' => 'secret'])['status']);
        $this->assertSame(400, $this->report($f, 'backlinks', $f['learner'], ['target' => 'secret'])['status'], 'A learner cannot even name a hidden page.');
    }

    public function testTheMostActiveUsersAreCountedByContributionAndAnonymousEditsByAddress(): void
    {
        $f = $this->wikiCourse('active');
        $this->page($f, 'anon', 'Anon page', 'x', 1, 0, ['ip' => '10.0.0.1']);
        $this->page($f, 'anon2', 'Anon page two', 'x', 1, 0, ['ip' => '10.0.0.1']);
        $this->page($f, 'anon3', 'Anon page three', 'x', 1, 0, ['ip' => '10.0.0.2']);

        $result = $this->report($f, 'active-users', $f['teacher']);

        $this->assertSame(200, $result['status']);
        $items = $result['data']['items'];
        $byName = [];
        foreach ($items as $item) {
            $byName[$item['authorName']][] = $item['contributions'];
        }
        $this->assertSame(['contributions', 'desc'], [$result['data']['sortBy'], $result['data']['sortOrder']]);
        $this->assertSame([2, 3], [$byName[$f['author']->getFullName()][0] ?? null, $byName[$f['teacher']->getFullName()][0] ?? null], 'The author wrote two versions, the teacher three.');
        $this->assertSame([2, 1], $byName['Anonymous'], 'Anonymous edits are grouped by IP address.');
        $this->assertNull(array_values(array_filter($items, static fn (array $i): bool => 'Anonymous' === $i['authorName']))[0]['userId']);
        $this->assertSame(3, $items[0]['contributions'], 'The most active user is first.');
    }

    public function testTheContributionsOfAUserListTheirVersionsOnly(): void
    {
        $f = $this->wikiCourse('contrib');

        $author = $this->report($f, 'user-contributions', $f['teacher'], ['userId' => $f['author']->getId()]);
        $unknown = $this->report($f, 'user-contributions', $f['teacher'], ['userId' => 99999999]);
        $anonymous = $this->report($f, 'user-contributions', $f['teacher']);

        $this->assertSame(200, $author['status'], json_encode($author['data']));
        $this->assertSame($f['author']->getId(), $author['data']['userId']);
        $this->assertSame($f['author']->getFullName(), $author['data']['userName']);
        $this->assertSame(['Gamma', 'Alpha'], $this->titles($author), 'Newest first: Gamma, then the first version of Alpha.');
        $this->assertSame('Unknown user', $unknown['data']['userName']);
        $this->assertSame([], $unknown['data']['items']);
        $this->assertSame('Anonymous', $anonymous['data']['userName']);
        $this->assertNull($anonymous['data']['userId'] ?? null);
    }

    public function testTheRankingReportsCountVersionsVisitsAndLinks(): void
    {
        $f = $this->wikiCourse('rank');

        $changed = $this->report($f, 'most-changed', $f['teacher'])['data'];
        $visited = $this->report($f, 'most-visited', $f['teacher'])['data'];
        $linked = $this->report($f, 'most-linked', $f['teacher'])['data'];

        $this->assertSame(['Alpha' => 2, 'Beta' => 1, 'Gamma' => 1, 'Secret' => 1], array_column($changed['items'], 'changes', 'title'));
        $this->assertSame('Alpha', $changed['items'][0]['title'], 'The page changed most often is first.');
        $this->assertSame(['changes', 'desc'], [$changed['sortBy'], $changed['sortOrder']]);
        $this->assertSame(['Alpha' => 8, 'Beta' => 4, 'Gamma' => 1, 'Secret' => 0], array_column($visited['items'], 'hits', 'title'), 'The visits of every version are added.');
        $this->assertSame(['hits', 'desc'], [$visited['sortBy'], $visited['sortOrder']]);
        $this->assertSame(['Alpha', 'Beta'], array_column($linked['items'], 'title'), 'Alpha and Beta link to each other; Wanted pages and Gamma are not linked.');
        $this->assertTrue($linked['items'][0]['linked']);
    }

    public function testOrphanedAndWantedPagesFollowTheLinksBetweenPages(): void
    {
        $f = $this->wikiCourse('orphan');

        $orphans = $this->report($f, 'orphaned', $f['teacher'])['data'];
        $wanted = $this->report($f, 'wanted', $f['teacher'])['data'];
        $wantedByLearner = $this->report($f, 'wanted', $f['learner'])['data'];

        $this->assertSame(['Gamma', 'Secret'], array_column($orphans['items'], 'title'), 'Pages that nobody links to.');
        $this->assertTrue($orphans['items'][0]['orphaned']);
        $this->assertSame(['Home', 'missing page'], array_column($wanted['items'], 'title'), 'Links to pages that do not exist yet; a page without any link counts as linking to the missing home page.');
        $byReflink = static fn (array $data): array => array_column($data['items'], 'canCreate', 'reflink');
        $this->assertSame(['index' => true, 'missing_page' => true], $byReflink($wanted));
        $this->assertSame(['missing_page' => true], $byReflink($wantedByLearner), 'A learner may create it while the course allows it, and the hidden page is not theirs to see.');

        $em = $this->getEntityManager();
        foreach ($em->getRepository(CWiki::class)->findBy(['cId' => $f['course']->getId()]) as $wiki) {
            $wiki->setAddlock(0);
        }
        $em->flush();
        $this->assertSame(['missing_page' => false], $byReflink($this->report($f, 'wanted', $f['learner'])['data']), 'And may not once the additions are locked.');
    }

    public function testTheStatisticsAddUpThePagesVersionsAndTheirContent(): void
    {
        $f = $this->wikiCourse('stats');
        $conf = new CWikiConf();
        $conf->setCId((int) $f['course']->getId())->setPageId($this->pageId('beta'))->setTask('Write a summary')->setFeedback1('')->setFeedback2('')->setFeedback3('')->setFprogress1('')->setFprogress2('')->setFprogress3('')->setDelayedsubmit(0);
        $this->getEntityManager()->persist($conf);
        $this->getEntityManager()->flush();

        $result = $this->report($f, 'statistics', $f['teacher']);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertSame([], $result['data']['items'], 'Statistics have no list.');
        $stats = $result['data']['statistics'];
        $this->assertSame(['general', 'pages', 'content'], array_keys($stats));
        $this->assertTrue($stats['general']['learnersCanAddPages'] ?? true);
        $this->assertTrue($stats['general']['learnersCanAddPages']);
        $this->assertSame(2, $stats['general']['contributors'], 'The teacher and the author wrote versions.');
        $this->assertSame(2, $stats['general']['contributorIpAddresses']);
        $this->assertNotNull($stats['general']['firstCreatedAt']);
        $this->assertGreaterThan($stats['general']['firstCreatedAt'], $stats['general']['lastUpdatedAt']);
        $this->assertEquals(32.5, $stats['general']['averageProgress'], 'Latest progress 80, 50, 0 and 0 over four pages.');
        $this->assertEquals(0, $stats['general']['averageScore']);
        $pages = $stats['pages'];
        $this->assertSame(4, $pages['pages']);
        $this->assertSame(5, $pages['versions']);
        $this->assertSame(1, $pages['hiddenPages']);
        $this->assertSame(1, $pages['protectedPages']);
        $this->assertSame(1, $pages['emptyPages'], 'Gamma has no content.');
        $this->assertSame(1, $pages['emptyVersions']);
        $this->assertSame(10, $pages['visits'], 'Visits of the latest versions: 5, 4, 1 and 0.');
        $this->assertSame(13, $pages['versionVisits'], 'And with the old version of Alpha.');
        $this->assertSame(1, $pages['taskPages']);
        $this->assertSame(1, $pages['teacherAssignmentPages']);
        $this->assertSame(1, $pages['learnerAssignmentPages']);
        $this->assertSame(3, $pages['versionComments'], 'Two versions of Alpha and Gamma have a comment.');
        $this->assertSame(0, $pages['teacherRatingOnlyPages']);
        $this->assertSame(4, $pages['learnerRatingPages']);
        $this->assertSame(2, $stats['content']['latest']['externalLinks'], 'Links in the latest versions.');
        $this->assertSame(1, $stats['content']['latest']['mailLinks']);
        $this->assertSame(1, $stats['content']['latest']['images']);
        $this->assertSame(1, $stats['content']['latest']['tables']);
        $this->assertSame(2, $stats['content']['latest']['wikiLinks']);
        $this->assertGreaterThan($stats['content']['latest']['words'], $stats['content']['allVersions']['words'], 'Old versions add words.');
        $this->assertSame(403, $this->report($f, 'statistics', $f['learner'])['status'], 'Statistics are for managers.');
    }

    public function testOnlyTheMembersOfTheCourseCanReadItsReports(): void
    {
        $f = $this->wikiCourse('access');
        $outsider = $this->createUser('wiki_outsider_access');
        $course = $this->getEntityManager()->find(Course::class, $f['course']->getId());
        $course->setVisibility(Course::CLOSED);
        $this->getEntityManager()->flush();

        $this->assertSame(403, $this->report($f, 'all', $outsider)['status']);
        $this->assertSame(403, $this->report($f, 'all', $f['learner'])['status'], 'Only the teachers enter a Closed course.');
        $this->assertSame(200, $this->report($f, 'all', $f['teacher'])['status']);
        $this->assertSame(403, $this->report($f, 'statistics', $outsider)['status']);

        $course = $this->getEntityManager()->find(Course::class, $f['course']->getId());
        $course->setVisibility(Course::REGISTERED);
        $this->getEntityManager()->flush();

        $this->assertSame(403, $this->report($f, 'all', $outsider)['status']);
        $this->assertSame(200, $this->report($f, 'all', $f['learner'])['status']);
    }

    public function testTheReportMustBeAskedForTheNodeOfTheCourseAndAKnownReport(): void
    {
        $f = $this->wikiCourse('bad');
        $other = $this->wikiCourse('bad_other');

        $this->assertSame(400, $this->report($f, 'nonsense', $f['teacher'])['status']);
        $this->assertSame(400, $this->report($f, 'DROP TABLE', $f['teacher'])['status']);
        $this->assertSame(403, $this->report($f, 'all', $f['teacher'], [], (int) $other['course']->getResourceNode()->getId())['status'], 'The node of another course.');
        $this->assertSame(403, $this->report($f, 'all', $f['teacher'], [], 0)['status'], 'No node.');
        $this->assertSame('Alpha', $this->titles($this->report($f, 'ALL', $f['teacher']))[0], 'The report name is not case sensitive.');
        $this->assertSame('Alpha', $this->titles($this->report($f, ' all ', $f['teacher']))[0]);
    }

    public function testAnotherCoursesPagesAreNeverListed(): void
    {
        $f = $this->wikiCourse('iso');
        $other = $this->wikiCourse('iso_other');
        $this->page($other, 'foreign', 'Foreign page', 'x', 1, (int) $other['teacher']->getId());

        $titles = $this->titles($this->report($f, 'all', $f['teacher']));

        $this->assertNotContains('Foreign page', $titles);
        $this->assertContains('Foreign page', $this->titles($this->report($other, 'all', $other['teacher'])));
    }

    public function testTheReportsAreRefusedWhenTheCourseDisabledItsWiki(): void
    {
        $f = $this->wikiCourse('off');
        $this->getEntityManager()->persist((new CCourseSetting())->setCId((int) $f['course']->getId())->setVariable('enabled')->setTitle('enabled')->setCategory('wiki')->setValue('0'));
        $this->getEntityManager()->flush();

        $this->assertSame(403, $this->report($f, 'all', $f['teacher'])['status']);
    }

    public function testASessionThatIsNotPartOfTheCourseIsRefused(): void
    {
        $f = $this->wikiCourse('sess');
        $session = $this->createSession('Wiki foreign session');

        $result = $this->report($f, 'all', $f['teacher'], ['sid' => $session->getId()]);

        $this->assertSame(403, $result['status'], json_encode($result['data']));
    }

    /**
     * Alpha (two versions, links to Beta and to a page that does not exist yet), Beta (a task page that links back to
     * Alpha), Gamma (protected, links only to itself, nobody else links to it) and a hidden page.
     *
     * @return Context
     */
    private function wikiCourse(string $prefix): array
    {
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('Wiki '.$prefix);
        $teacher = $this->createUser('wk_teacher_'.$prefix);
        $learner = $this->createUser('wk_learner_'.$prefix);
        $author = $this->createUser('wk_author_'.$prefix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($author);
        $courseRepo->update($course);
        $f = ['course' => $course, 'teacher' => $teacher, 'learner' => $learner, 'author' => $author];
        $this->page($f, 'alpha', 'Alpha', '<p>first draft of alpha</p>', 1, (int) $author->getId(), ['hits' => 3, 'comment' => 'Alpha, first version', 'ago' => 50, 'ip' => '10.1.1.1', 'progress' => '2']);
        $this->page($f, 'alpha', 'Alpha', '<p>alpha with <a href="mailto:x@y.z">mail</a> and [[beta]] and [[missing_page]]</p>', 2, (int) $teacher->getId(), ['hits' => 5, 'comment' => 'Alpha, second version', 'linksto' => 'beta missing_page', 'ago' => 40, 'ip' => '10.1.1.2', 'progress' => '8', 'assignment' => 1]);
        $this->page($f, 'beta', 'Beta', '<p>zebra <img src="a.png" /> <a href="https://example.org">link</a></p><table><tr><td>x</td></tr></table>', 1, (int) $teacher->getId(), ['hits' => 4, 'linksto' => 'alpha', 'ago' => 30, 'ip' => '10.1.1.2', 'progress' => '5', 'assignment' => 2]);
        $this->page($f, 'gamma', 'Gamma', '', 1, (int) $author->getId(), ['hits' => 1, 'ago' => 20, 'ip' => '10.1.1.1', 'editlock' => 1, 'comment' => 'Gamma only', 'linksto' => 'gamma']);
        $this->page($f, 'secret', 'Secret', '<p>for teachers</p>', 1, (int) $teacher->getId(), ['hits' => 0, 'ago' => 10, 'ip' => '10.1.1.2', 'visibility' => 0]);

        return $f;
    }

    /**
     * @var array<string, int>
     */
    private array $pages = [];

    /**
     * @param Context              $f
     * @param array<string, mixed> $o
     */
    private function page(array $f, string $reflink, string $title, string $content, int $version, int $userId, array $o = []): CWiki
    {
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $f['course']->getId());
        $key = $f['course']->getId().':'.$reflink;
        $wiki = (new CWiki())
            ->setCId((int) $course->getId())
            ->setPageId($this->pages[$key] ?? 0)
            ->setReflink($reflink)
            ->setTitle($title)
            ->setContent($content)
            ->setUserId($userId)
            ->setGroupId(0)
            ->setSessionId(0)
            ->setDtime(new DateTime('-'.($o['ago'] ?? 5).' minutes'))
            ->setAddlock(1)
            ->setEditlock($o['editlock'] ?? 0)
            ->setVisibility($o['visibility'] ?? 1)
            ->setAddlockDisc(1)
            ->setVisibilityDisc(1)
            ->setRatinglockDisc(1)
            ->setAssignment($o['assignment'] ?? 0)
            ->setComment($o['comment'] ?? '')
            ->setProgress($o['progress'] ?? '0')
            ->setScore(0)
            ->setVersion($version)
            ->setIsEditing(0)
            ->setTimeEdit(null)
            ->setHits($o['hits'] ?? 0)
            ->setLinksto($o['linksto'] ?? '')
            ->setTag('')
            ->setUserIp($o['ip'] ?? '127.0.0.1')
            ->setParent($course)
            ->addCourseLink($course)
        ;
        $wiki->setCreator($this->getAdmin());
        $em->persist($wiki);
        $em->flush();
        if (0 === ($this->pages[$key] ?? 0)) {
            $wiki->setPageId((int) $wiki->getIid());
            $em->flush();
            $this->pages[$key] = (int) $wiki->getIid();
        }

        return $wiki;
    }

    private function pageId(string $reflink): int
    {
        foreach ($this->pages as $key => $id) {
            if (str_ends_with($key, ':'.$reflink)) {
                return $id;
            }
        }

        return 0;
    }

    /**
     * @param Context $f
     */
    private function subscribe(array $f, User $user): void
    {
        $em = $this->getEntityManager();
        $cue = new CWikiMailcue();
        $cue->setCId((int) $f['course']->getId());
        $cue->setType('wiki');
        $cue->setUserId((int) $user->getId());
        $cue->setGroupId(0);
        $cue->setSessionId(0);
        $em->persist($cue);
        $em->flush();
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $query
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function report(array $f, string $report, User $as, array $query = [], ?int $node = null): array
    {
        $query += [
            'cid' => $f['course']->getId(),
            'sid' => 0,
            'gid' => 0,
            'node' => $node ?? $f['course']->getResourceNode()->getId(),
            'report' => $report,
        ];
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($as))->request('GET', '/api/wiki/report?'.http_build_query($query));

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true, 512, JSON_THROW_ON_ERROR) ?? []];
    }

    /**
     * @param array{status: int, data: array<string, mixed>} $result
     *
     * @return list<string>
     */
    private function titles(array $result): array
    {
        /** @var list<array<string, mixed>> $items */
        $items = $result['data']['items'] ?? [];

        return array_map(static fn (array $item): string => (string) $item['title'], $items);
    }

    /**
     * @param array{status: int, data: array<string, mixed>} $result
     *
     * @return list<string>
     */
    private function namesByTitle(array $result, bool $sorted = false): array
    {
        /** @var list<array<string, mixed>> $items */
        $items = $result['data']['items'];
        $names = array_map(static fn (array $item): string => (string) $item['authorName'], $items);
        if ($sorted) {
            usort($names, 'strnatcasecmp');
        }

        return $names;
    }
}
