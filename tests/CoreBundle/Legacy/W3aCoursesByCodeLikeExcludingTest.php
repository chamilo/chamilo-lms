<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * CourseManager::getCoursesByCodeLikeExcluding(): the two course lists of admin/dashboard_add_courses_to_user.php
 * (the xajax search by first letters, and the page itself, ordered by title).
 */
final class W3aCoursesByCodeLikeExcludingTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/admin/dashboard_add_courses_to_user.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    /**
     * @return array{0: string, 1: int} code and id
     */
    private function course(string $title): array
    {
        $id = (int) $this->createCourse($title)->getId();
        $code = (string) $this->conn->fetchOne('SELECT code FROM course WHERE id = ?', [$id]);

        return [$code, $id];
    }

    private function codes(array $rows): array
    {
        return array_column($rows, 'code');
    }

    public function testOnlyTheCodesStartingLikeThePatternAreListed(): void
    {
        $tag = 'W3AQ'.strtoupper(substr(uniqid(), -6));
        [$a] = $this->course($tag.' alpha');
        [$b] = $this->course($tag.' beta');
        $this->course('W3AOTHER'.strtoupper(substr(uniqid(), -6)));

        $rows = CourseManager::getCoursesByCodeLikeExcluding($tag.'%', [], null, true);

        $this->assertEqualsCanonicalizing([$a, $b], $this->codes($rows));
        $this->assertSame(['code', 'title'], array_keys($rows[0]));
    }

    public function testTheExcludedCodesAreLeftOut(): void
    {
        $tag = 'W3AX'.strtoupper(substr(uniqid(), -6));
        [$a] = $this->course($tag.' alpha');
        [$b] = $this->course($tag.' beta');

        $rows = CourseManager::getCoursesByCodeLikeExcluding($tag.'%', [$a], null, true);

        $this->assertSame([$b], $this->codes($rows));
    }

    public function testADeletedCourseIsLeftOutOnASingleUrlAndOnMultipleUrls(): void
    {
        $tag = 'W3AD'.strtoupper(substr(uniqid(), -6));
        [$a] = $this->course($tag.' alpha');
        [, $bId] = $this->course($tag.' beta');
        $this->conn->executeStatement('UPDATE course SET deleted_at = NOW() WHERE id = ?', [$bId]);
        $urlId = (int) $this->conn->fetchOne('SELECT access_url_id FROM access_url_rel_course WHERE c_id = ?', [$bId]);

        $single = CourseManager::getCoursesByCodeLikeExcluding($tag.'%', [], null, true);
        $multiple = CourseManager::getCoursesByCodeLikeExcluding($tag.'%', [], $urlId, true);

        $this->assertSame([$a], $this->codes($single));
        // The legacy SQL did not filter the deleted courses on multiple URLs (an oversight); the soft-delete
        // filter of the entity manager does, so a deleted course is no longer offered to the HR manager.
        $this->assertSame([$a], $this->codes($multiple));
    }

    public function testMultipleUrlsKeepOnlyTheCoursesOfTheUrl(): void
    {
        $tag = 'W3AU'.strtoupper(substr(uniqid(), -6));
        [$a, $aId] = $this->course($tag.' alpha');
        $urlId = (int) $this->conn->fetchOne('SELECT access_url_id FROM access_url_rel_course WHERE c_id = ?', [$aId]);

        $this->assertSame([$a], $this->codes(CourseManager::getCoursesByCodeLikeExcluding($tag.'%', [], $urlId, true)));
        $this->assertSame([], CourseManager::getCoursesByCodeLikeExcluding($tag.'%', [], $urlId + 99999, true));
    }

    public function testTheListIsOrderedByTitleWhenAsked(): void
    {
        $tag = 'W3AO'.strtoupper(substr(uniqid(), -6));
        [$z, $zId] = $this->course($tag.' zulu');
        [$a, $aId] = $this->course($tag.' alpha');
        [$m, $mId] = $this->course($tag.' mike');
        // Titles that sort in the opposite order of the codes, so that only the ORDER BY can give this order.
        $this->conn->executeStatement('UPDATE course SET title = ? WHERE id = ?', ['t1', $zId]);
        $this->conn->executeStatement('UPDATE course SET title = ? WHERE id = ?', ['t2', $mId]);
        $this->conn->executeStatement('UPDATE course SET title = ? WHERE id = ?', ['t3', $aId]);

        $rows = CourseManager::getCoursesByCodeLikeExcluding($tag.'%', [], null, true);

        $this->assertSame([$z, $m, $a], $this->codes($rows));
    }

    public function testThePatternIsEscapedAgainstQuotes(): void
    {
        $this->assertSame([], CourseManager::getCoursesByCodeLikeExcluding("x' OR '1'='1", [], null, true));
    }
}
