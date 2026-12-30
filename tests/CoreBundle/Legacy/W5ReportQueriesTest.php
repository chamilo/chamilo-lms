<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use Doctrine\DBAL\Connection;
use Login;
use SessionManager;
use Statistics;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tracking;

/**
 * Report and listing queries that were assembled from SQL fragments (W5): statistics.ajax, the current courses
 * report, the session category/course lists and the lost password lookup.
 */
final class W5ReportQueriesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function field(string $variable): ExtraField
    {
        $field = (new ExtraField())
            ->setItemType(ExtraField::USER_FIELD_TYPE)
            ->setValueType(ExtraField::FIELD_TYPE_TEXT)
            ->setVariable($variable)
            ->setDisplayText($variable)
        ;
        $this->getEntityManager()->persist($field);

        return $field;
    }

    private function value(ExtraField $field, int $itemId, string $value): void
    {
        $this->getEntityManager()->persist((new ExtraFieldValues())->setField($field)->setItemId($itemId)->setFieldValue($value));
    }

    public function testExtraFieldValueCountsAreScopedToFieldItemsAndValue(): void
    {
        $field = $this->field('w5_stat_a');
        $other = $this->field('w5_stat_b');
        $this->value($field, 900001, 'x');
        $this->value($field, 900002, 'x');
        $this->value($field, 900003, 'x');
        $this->value($field, 900001, 'y');
        $this->value($other, 900001, 'x');
        $this->value($field, 900004, '1');
        $this->value($field, 900005, '0');
        $this->getEntityManager()->flush();
        $id = (int) $field->getId();

        $this->assertSame(2, Statistics::countExtraFieldValues($id, [900001, 900002], 'x'));
        $this->assertSame(1, Statistics::countExtraFieldValues($id, [900001, 900002, 900009], 'y'));
        $this->assertSame(0, Statistics::countExtraFieldValues($id, [], 'x'));
        $this->assertSame(0, Statistics::countExtraFieldValues($id, [900001], "x' OR '1'='1"));
        $this->assertSame(1, Statistics::countExtraFieldValues($id, [900004, 900005], 1));
    }

    public function testExtraFieldValuesListAndTheEmptyItemList(): void
    {
        $field = $this->field('w5_stat_c');
        $other = $this->field('w5_stat_d');
        $this->value($field, 900011, '2000-01-01');
        $this->value($field, 900012, '1999-05-05');
        $this->value($field, 900013, 'not requested');
        $this->value($other, 900011, 'other field');
        $this->getEntityManager()->flush();

        $values = Statistics::getExtraFieldValues((int) $field->getId(), [900011, 900012]);

        $this->assertSame(['2000-01-01', '1999-05-05'], $values);
        $this->assertSame([], Statistics::getExtraFieldValues((int) $field->getId(), []));
    }

    public function testSessionsByDisplayDatesFilterByWindowStatusAndAccessUrl(): void
    {
        $conn = $this->conn();
        $inStart = $this->createSession('W5 stat in start');
        $inEnd = $this->createSession('W5 stat in end');
        $out = $this->createSession('W5 stat out');
        $foreign = $this->createSession('W5 stat foreign');
        $urlId = (int) $this->getAccessUrl()->getId();
        $conn->executeStatement("UPDATE session SET display_start_date = '2031-03-10 00:00:00', display_end_date = '2031-09-01 00:00:00', status = 1 WHERE id = ?", [$inStart->getId()]);
        $conn->executeStatement("UPDATE session SET display_start_date = '2031-01-01 00:00:00', display_end_date = '2031-03-31 00:00:00', status = 2 WHERE id = ?", [$inEnd->getId()]);
        $conn->executeStatement("UPDATE session SET display_start_date = '2031-04-01 00:00:00', display_end_date = '2031-09-01 00:00:00', status = 1 WHERE id = ?", [$out->getId()]);
        $conn->executeStatement("UPDATE session SET display_start_date = '2031-03-15 00:00:00', display_end_date = '2031-09-01 00:00:00', status = 1 WHERE id = ?", [$foreign->getId()]);
        $conn->executeStatement('DELETE FROM access_url_rel_session WHERE session_id = ?', [$foreign->getId()]);

        $ids = static fn (array $rows): array => array_column($rows, 'id');
        $all = Statistics::getSessionsByDisplayDates('2031-03-01', '2031-03-31');
        $this->assertSame([$inStart->getId(), $inEnd->getId(), $foreign->getId()], $ids($all));
        $this->assertSame([$inStart->getId(), $inEnd->getId()], $ids(Statistics::getSessionsByDisplayDates('2031-03-01', '2031-03-31', 0, $urlId)));
        $this->assertSame([$inEnd->getId()], $ids(Statistics::getSessionsByDisplayDates('2031-03-01', '2031-03-31', 2, $urlId)));
        $this->assertSame(['id' => $inEnd->getId(), 'category_id' => null, 'status' => 2], Statistics::getSessionsByDisplayDates('2031-03-01', '2031-03-31', 2)[0]);
    }

    public function testTheLostPasswordLookupIsCaseInsensitiveByEmailOrUsernameAndOnlyForActiveUsers(): void
    {
        $user = $this->createUser('W5LoginUser', '', 'w5login@example.com');
        $inactive = $this->createUser('w5inactive', '', 'w5inactive@example.com');
        $this->conn()->executeStatement('UPDATE user SET active = 0 WHERE id = ?', [$inactive->getId()]);

        $byName = Login::get_user_accounts_by_username('W5LOGINUSER');
        $this->assertIsArray($byName);
        $this->assertSame($user->getId(), $byName['id']);
        $byMail = Login::get_user_accounts_by_username('W5Login@Example.com');
        $this->assertSame($user->getId(), $byMail['id']);

        $this->assertFalse(Login::get_user_accounts_by_username('w5inactive'));
        $this->assertFalse(Login::get_user_accounts_by_username('w5inactive@example.com'));
        $this->assertFalse(Login::get_user_accounts_by_username('w5login@example.com'.\chr(39).' OR 1=1 -- '));
        $this->assertFalse(Login::get_user_accounts_by_username('w5loginuser@w5login'), 'a name with @ is looked up as an e-mail');
    }

    /**
     * @return array{0: Course, 1: CLp}
     */
    private function courseWithLp(string $name, bool $published = true): array
    {
        $course = $this->createCourse($name);
        $lp = (new CLp())
            ->setTitle($name.' LP')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setLpType(CLp::LP_TYPE)
        ;
        if ($published) {
            $lp->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED);
        }
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        return [$course, $lp];
    }

    public function testTheReportListsThePublishedLearningPathsOfTheBaseCourseOnly(): void
    {
        [$course, $lp] = $this->courseWithLp('W5 lp published');
        [$other, $otherLp] = $this->courseWithLp('W5 lp other');
        $session = $this->createSession('W5 lp session');
        $inSession = (new CLp())
            ->setTitle('W5 session only LP')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($inSession);

        $rows = Tracking::getReportLearningPaths((int) $course->getId(), 0);
        $this->assertSame([['iid' => (int) $lp->getIid(), 'title' => 'W5 lp published LP']], $rows);

        $sessionRows = Tracking::getReportLearningPaths((int) $course->getId(), (int) $session->getId());
        $this->assertSame([(int) $inSession->getIid()], array_column($sessionRows, 'iid'));
    }

    public function testWithoutPublishedLearningPathsTheOnesWithTrackingViewsAreListed(): void
    {
        [$course, $lp] = $this->courseWithLp('W5 lp fallback', false);
        [$empty] = $this->courseWithLp('W5 lp none', false);
        $user = $this->createUser('w5lpfallback');
        $em = $this->getEntityManager();
        $em->persist((new CLpView())->setLp($lp)->setCourse($course)->setUser($user)->setViewCount(1)->setLastItem(0)->setProgress(10));
        $em->flush();

        $this->assertSame([(int) $lp->getIid()], array_column(Tracking::getReportLearningPaths((int) $course->getId(), 0), 'iid'));
        $this->assertSame([], Tracking::getReportLearningPaths((int) $empty->getId(), 0));
    }

    public function testUserStatsGiveTheBestProgressAndTheTotalTimePerLearningPathAndUser(): void
    {
        [$course, $lp] = $this->courseWithLp('W5 lp stats');
        $a = $this->createUser('w5lpstat-a');
        $b = $this->createUser('w5lpstat-b');
        $c = $this->createUser('w5lpstat-c');
        $em = $this->getEntityManager();
        $root = self::getContainer()->get(CLpItemRepository::class)->getRootItem((int) $lp->getIid());
        $item1 = (new CLpItem())->setLp($lp)->setRoot($root)->setParent($root)->setTitle('i1')->setItemType('document')->setPath('0')->setRef('')->setDisplayOrder(1)->setPrerequisite('');
        $item2 = (new CLpItem())->setLp($lp)->setRoot($root)->setParent($root)->setTitle('i2')->setItemType('quiz')->setPath('0')->setRef('')->setDisplayOrder(2)->setPrerequisite('');
        $em->persist($item1);
        $em->persist($item2);
        $viewA1 = (new CLpView())->setLp($lp)->setCourse($course)->setUser($a)->setViewCount(1)->setLastItem(0)->setProgress(40);
        $viewA2 = (new CLpView())->setLp($lp)->setCourse($course)->setUser($a)->setViewCount(2)->setLastItem(0)->setProgress(60);
        $viewB = (new CLpView())->setLp($lp)->setCourse($course)->setUser($b)->setViewCount(1)->setLastItem(0)->setProgress(100);
        $viewC = (new CLpView())->setLp($lp)->setCourse($course)->setUser($c)->setViewCount(1)->setLastItem(0)->setProgress(5);
        foreach ([$viewA1, $viewA2, $viewB, $viewC] as $view) {
            $em->persist($view);
        }
        $em->flush();
        foreach ([[$item1, $viewA1, 30], [$item2, $viewA1, 20], [$item1, $viewA2, 5], [$item1, $viewB, 7]] as [$item, $view, $time]) {
            $em->persist((new CLpItemView())->setItem($item)->setView($view)->setViewCount(1)->setStartTime(0)->setTotalTime($time)->setScore(0.0)->setStatus('completed')->setSuspendData('')->setLessonLocation('')->setCoreExit('')->setMaxScore(''));
        }
        $em->flush();

        $rows = Tracking::getReportLearningPathUserStats(
            (int) $course->getId(),
            0,
            [(int) $lp->getIid()],
            [(int) $a->getId(), (int) $b->getId(), (int) $c->getId()]
        );

        $this->assertSame(
            [
                ['lp_id' => (int) $lp->getIid(), 'user_id' => (int) $a->getId(), 'progress' => 60, 'total_time' => 55],
                ['lp_id' => (int) $lp->getIid(), 'user_id' => (int) $b->getId(), 'progress' => 100, 'total_time' => 7],
                ['lp_id' => (int) $lp->getIid(), 'user_id' => (int) $c->getId(), 'progress' => 5, 'total_time' => 0],
            ],
            $rows
        );
        $this->assertSame([], Tracking::getReportLearningPathUserStats((int) $course->getId(), 0, [], [1]));
        $this->assertSame([], Tracking::getReportLearningPathUserStats((int) $course->getId(), 0, [1], []));
    }

    public function testItemTypeCountsGroupTheItemsOfOneLearningPath(): void
    {
        [, $lp] = $this->courseWithLp('W5 lp items');
        [, $other] = $this->courseWithLp('W5 lp items other');
        $em = $this->getEntityManager();
        $itemRepo = self::getContainer()->get(CLpItemRepository::class);
        $root = $itemRepo->getRootItem((int) $lp->getIid());
        $otherRoot = $itemRepo->getRootItem((int) $other->getIid());
        foreach (['document', 'document', 'quiz', 'link'] as $index => $type) {
            $em->persist((new CLpItem())->setLp($lp)->setRoot($root)->setParent($root)->setTitle('i'.$index)->setItemType($type)->setPath('0')->setRef('')->setDisplayOrder($index + 1)->setPrerequisite(''));
        }
        $em->persist((new CLpItem())->setLp($other)->setRoot($otherRoot)->setParent($otherRoot)->setTitle('o')->setItemType('forum')->setPath('0')->setRef('')->setDisplayOrder(1)->setPrerequisite(''));
        $em->flush();

        $this->assertSame(
            ['document' => 2, 'link' => 1, 'quiz' => 1, 'root' => 1],
            Tracking::getLearningPathItemTypeCounts((int) $lp->getIid())
        );
    }

    private function category(string $title, ?string $start = null, ?string $end = null): SessionCategory
    {
        $category = (new SessionCategory())->setUrl($this->getAccessUrl())->setTitle($title);
        if (null !== $start) {
            $category->setDateStart(new DateTime($start));
        }
        if (null !== $end) {
            $category->setDateEnd(new DateTime($end));
        }
        $this->getEntityManager()->persist($category);
        $this->getEntityManager()->flush();

        return $category;
    }

    public function testTheCategoryPageCountsSessionsOfTheUrlSortsByAllowlistAndPages(): void
    {
        $conn = $this->conn();
        $b = $this->category('W5cat-b', '2031-01-02', '2031-02-02');
        $a = $this->category('W5cat-a', '2031-03-03');
        $c = $this->category('W5cat-c', '2031-01-01', '2031-12-31');
        foreach ([[$b, 'W5s1', true], [$b, 'W5s2', true], [$b, 'W5s3', false], [$c, 'W5s4', true]] as [$cat, $title, $inUrl]) {
            $session = $this->createSession($title);
            $conn->executeStatement('UPDATE session SET session_category_id = ? WHERE id = ?', [$cat->getId(), $session->getId()]);
            if (!$inUrl) {
                $conn->executeStatement('DELETE FROM access_url_rel_session WHERE session_id = ?', [$session->getId()]);
            }
        }

        $page = SessionManager::getSessionCategoryPage('W5cat', 'title', 'ASC', 20, 0);
        $this->assertSame(3, $page['total']);
        $this->assertSame(['W5cat-a', 'W5cat-b', 'W5cat-c'], array_column($page['rows'], 'title'));
        $this->assertSame([0, 2, 1], array_column($page['rows'], 'nbr_session'), 'a session of another URL is not counted');
        $this->assertSame('2031-03-03', $page['rows'][0]['date_start']);
        $this->assertNull($page['rows'][0]['date_end']);

        $this->assertSame(['W5cat-b', 'W5cat-c', 'W5cat-a'], array_column(SessionManager::getSessionCategoryPage('W5cat', 'nbr_session', 'DESC', 20, 0)['rows'], 'title'));
        $this->assertSame(['W5cat-c', 'W5cat-b', 'W5cat-a'], array_column(SessionManager::getSessionCategoryPage('W5cat', 'date_start', 'ASC', 20, 0)['rows'], 'title'));
        $this->assertSame(['W5cat-a', 'W5cat-b', 'W5cat-c'], array_column(SessionManager::getSessionCategoryPage('W5cat', 'bogus; DROP', 'ASC', 20, 0)['rows'], 'title'));
        $this->assertSame(['W5cat-c', 'W5cat-b', 'W5cat-a'], array_column(SessionManager::getSessionCategoryPage('W5cat', 'date_end', 'DESC', 20, 0)['rows'], 'title'));

        $limited = SessionManager::getSessionCategoryPage('W5cat', 'title', 'ASC', 1, 1);
        $this->assertSame(['W5cat-b', 'W5cat-c'], array_column($limited['rows'], 'title'), 'limit + 1 rows from the offset');
        $this->assertSame(3, $limited['total']);

        $this->assertSame(0, SessionManager::getSessionCategoryPage('W5cat-%', 'title', 'ASC', 20, 0)['total'], 'a LIKE wildcard in the keyword is literal');
        $this->assertSame(1, SessionManager::getSessionCategoryPage('cat-b', 'title', 'ASC', 20, 0)['total']);
    }

    public function testTheSessionCourseListJoinsRoomlessCoursesSortsAndPages(): void
    {
        $session = $this->createSession('W5 courses session');
        $other = $this->createSession('W5 courses other');
        $c1 = $this->createCourse('W5 course B');
        $c2 = $this->createCourse('W5 course A');
        $c3 = $this->createCourse('W5 course C');
        $session->addCourse($c1);
        $session->addCourse($c2);
        $session->addCourse($c3);
        $other->addCourse($this->createCourse('W5 course foreign'));
        $this->getEntityManager()->flush();
        $this->conn()->executeStatement('UPDATE session_rel_course SET nbr_users = ? WHERE session_id = ? AND c_id = ?', [5, $session->getId(), $c1->getId()]);
        $this->conn()->executeStatement('UPDATE session_rel_course SET nbr_users = ? WHERE session_id = ? AND c_id = ?', [9, $session->getId(), $c2->getId()]);
        $sid = (int) $session->getId();

        $byTitle = SessionManager::getSessionCoursesPage($sid, 'title', 20, 0);
        $this->assertSame(['W5 course A', 'W5 course B', 'W5 course C'], array_column($byTitle, 'title'));
        $this->assertSame($this->mappedNull(), $byTitle[0]['room_title']);
        $this->assertSame($this->mappedNull(), $byTitle[0]['branch_title']);
        $this->assertSame([9, 5, 0], array_column($byTitle, 'nbr_users'));
        $this->assertSame($c2->getCode(), $byTitle[0]['code']);
        $this->assertSame(['W5 course C', 'W5 course B', 'W5 course A'], array_column(SessionManager::getSessionCoursesPage($sid, 'nbr_users', 20, 0), 'title'));

        $this->assertSame(['W5 course B', 'W5 course C'], array_column(SessionManager::getSessionCoursesPage($sid, 'title', 1, 1), 'title'));
    }

    public function testSessionsOfAndOutsideACategoryAndTheBulkCategoryUpdate(): void
    {
        $conn = $this->conn();
        $cat = $this->category('W5 move cat');
        $s1 = $this->createSession('W5 move b');
        $s2 = $this->createSession('W5 move a');
        $s3 = $this->createSession('W5 move c');
        $foreign = $this->createSession('W5 move foreign');
        $conn->executeStatement('DELETE FROM access_url_rel_session WHERE session_id = ?', [$foreign->getId()]);
        $catId = (int) $cat->getId();

        SessionManager::setSessionsCategory([(int) $s1->getId(), (int) $s2->getId()], $catId);

        $inside = SessionManager::getSessionsOfCategory($catId);
        $this->assertSame(['W5 move a', 'W5 move b'], array_column($inside, 'title'));
        $outsideIds = array_column(SessionManager::getSessionsOutsideCategory($catId, (int) $this->getAccessUrl()->getId()), 'id');
        $this->assertContains((int) $s3->getId(), $outsideIds);
        $this->assertNotContains((int) $s1->getId(), $outsideIds);
        $this->assertNotContains((int) $foreign->getId(), $outsideIds, 'sessions of another URL are not offered');
        $this->assertContains((int) $foreign->getId(), array_column(SessionManager::getSessionsOutsideCategory($catId), 'id'));
        $this->assertContains((int) $s1->getId(), array_column(SessionManager::getSessionsOutsideCategory(null), 'id'));

        SessionManager::setSessionsCategory([(int) $s1->getId()], null);
        $this->assertSame(['W5 move a'], array_column(SessionManager::getSessionsOfCategory($catId), 'title'));
        SessionManager::setSessionsCategory([], $catId);
        $this->assertSame(['W5 move a'], array_column(SessionManager::getSessionsOfCategory($catId), 'title'));
        $this->assertNull($conn->fetchOne('SELECT session_category_id FROM session WHERE id = ?', [$s3->getId()]));
    }
}
