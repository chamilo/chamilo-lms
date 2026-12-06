<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use AccessUrlEditUsersToUrl;
use Accessurleditcoursestourl;
use Accessurleditsessionstourl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The "begins with" searches of the access URL assignment pages (inc/lib/access_url_edit_*_to_url_functions.lib.php).
 */
final class AccessUrlEditSearchTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private string $tag;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/admin/access_url_edit_courses_to_url.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        defined('XAJAX_DEFAULT_CHAR_ENCODING') || define('XAJAX_DEFAULT_CHAR_ENCODING', 'utf-8');
        Container::getEntityManager()->clear();
        // Lower-case letters only: the needle is the beginning of a title/name.
        $this->tag = 'zq'.strtolower(substr(preg_replace('/[^a-z]/', 'x', base_convert((string) mt_rand(), 10, 26)), 0, 6));
    }

    /**
     * @return string[] the visible labels, in order, of the links of the answer ("..." for the overflow marker)
     */
    private function labels(object $response): array
    {
        $xml = $response->getXML();
        preg_match('~<xjxobj>.*</xjxobj>|<!\[CDATA\[(.*)\]\]>~sU', $xml, $m);
        $html = html_entity_decode((string) ($m[1] ?? $xml));
        preg_match_all('~(?:>([^<>]+)</a><br />|(\.\.\.)<br />)~', $html, $all, PREG_SET_ORDER);

        return array_map(static fn ($x) => trim($x[1] ?: $x[2]), $all);
    }

    public function testCourseSearchMatchesTitleOrCodeBeginningCaseInsensitivelyAndIgnoresDeletedCourses(): void
    {
        $byTitle = $this->createCourse($this->tag.' Beta');
        $byTitle2 = $this->createCourse($this->tag.' alpha');
        $this->createCourse('x '.$this->tag.' middle');
        $deleted = $this->createCourse($this->tag.' deleted');
        $this->conn->executeStatement('UPDATE course SET deleted_at = NOW() WHERE id = ?', [$deleted->getId()]);
        $this->conn->executeStatement('UPDATE course SET code = ? WHERE id = ?', [strtoupper($this->tag).'CODE', $byTitle->getId()]);

        $response = (new Accessurleditcoursestourl())->search_courses(strtoupper($this->tag), 0);
        $labels = $this->labels($response);

        self::assertSame([$this->tag.' alpha ('.$byTitle2->getCode().')', $this->tag.' Beta ('.strtoupper($this->tag).'CODE)'], $labels);
        self::assertSame([], $this->labels((new Accessurleditcoursestourl())->search_courses('', 0)));
        // OLD BEHAVIOUR: "%" is a LIKE wildcard (the middle course matches too).
        self::assertCount(3, $this->labels((new Accessurleditcoursestourl())->search_courses('%'.$this->tag, 0)));
        self::assertCount(1, $this->labels((new Accessurleditcoursestourl())->search_courses(strtoupper($this->tag).'CODE', 0)));
    }

    public function testCourseSearchStopsAtTenResultsWithAnEllipsis(): void
    {
        for ($i = 0; $i < 11; ++$i) {
            $this->createCourse(sprintf('%s many %02d', $this->tag, $i));
        }

        $labels = $this->labels((new Accessurleditcoursestourl())->search_courses($this->tag.' many', 0));

        self::assertCount(11, $labels);
        self::assertSame('...', $labels[10]);
        self::assertStringStartsWith($this->tag.' many 00', $labels[0]);
        self::assertStringStartsWith($this->tag.' many 09', $labels[9]);
    }

    public function testSessionSearchMatchesTheTitleBeginningOrderedByTitle(): void
    {
        $b = $this->createSession($this->tag.' B session');
        $a = $this->createSession($this->tag.' a session');
        $this->createSession('x'.$this->tag.' not a prefix');

        $labels = $this->labels((new Accessurleditsessionstourl())->search_sessions(strtoupper($this->tag), 0));

        self::assertSame([$this->tag.' a session', $this->tag.' B session'], $labels);
        self::assertSame([], $this->labels((new Accessurleditsessionstourl())->search_sessions('', 0)));
        // OLD BEHAVIOUR: "_" is a LIKE wildcard.
        self::assertSame(['x'.$this->tag.' not a prefix'], $this->labels((new Accessurleditsessionstourl())->search_sessions('_'.$this->tag, 0)));
        self::assertNotSame($a->getId(), $b->getId());
    }

    public function testSessionSearchStopsAtTenResultsWithAnEllipsis(): void
    {
        for ($i = 0; $i < 11; ++$i) {
            $this->createSession(sprintf('%s many %02d', $this->tag, $i));
        }

        $labels = $this->labels((new Accessurleditsessionstourl())->search_sessions($this->tag.' many', 0));

        self::assertCount(11, $labels);
        self::assertSame('...', $labels[10]);
    }

    public function testUserSearchMatchesUsernameFirstnameOrLastnameBeginningExcludingSoftDeleted(): void
    {
        $byUsername = $this->createUser($this->tag.'user');
        $byFirstname = $this->createUser('other1_'.$this->tag);
        $byLastname = $this->createUser('other2_'.$this->tag);
        $middle = $this->createUser('other3_'.$this->tag);
        $deleted = $this->createUser($this->tag.'gone');
        $this->conn->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id = ?', ['Zed', 'Zulu', $byUsername->getId()]);
        $this->conn->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id = ?', [strtoupper($this->tag).' first', 'Aaa', $byFirstname->getId()]);
        $this->conn->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id = ?', ['Bbb', $this->tag.' last', $byLastname->getId()]);
        $this->conn->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id = ?', ['Ccc', 'x'.$this->tag, $middle->getId()]);
        $this->conn->executeStatement('UPDATE user SET active = ? WHERE id = ?', [User::SOFT_DELETED, $deleted->getId()]);

        $labels = $this->labels(AccessUrlEditUsersToUrl::search_users($this->tag, 0));

        self::assertCount(3, $labels);
        self::assertContains('Zed Zulu ('.$this->tag.'user)', $this->normalize($labels));
        self::assertSame([], $this->labels(AccessUrlEditUsersToUrl::search_users('', 0)));
        // OLD BEHAVIOUR: "%" is a LIKE wildcard.
        self::assertCount(4, $this->labels(AccessUrlEditUsersToUrl::search_users('%'.$this->tag, 0)));
    }

    public function testUserSearchOrdersByTheNameOrderOfThePlatformAndStopsAtTenResults(): void
    {
        for ($i = 0; $i < 11; ++$i) {
            $user = $this->createUser(sprintf('%sm%02d', $this->tag, $i));
            $this->conn->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id = ?', [sprintf('F%02d', 10 - $i), sprintf('L%02d', $i), $user->getId()]);
        }

        $labels = $this->labels(AccessUrlEditUsersToUrl::search_users($this->tag.'m', 0));

        self::assertCount(11, $labels);
        self::assertSame('...', $labels[10]);
        $first = api_sort_by_first_name() ? 'F00 L10' : 'F10 L00';
        self::assertStringStartsWith($first, $this->normalize($labels)[0]);
    }

    /**
     * @param string[] $labels
     *
     * @return string[]
     */
    private function normalize(array $labels): array
    {
        return array_map(static fn ($l) => preg_replace('/\s+/', ' ', $l), $labels);
    }
}
