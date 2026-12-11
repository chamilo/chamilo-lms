<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The sessions a human resources manager follows (admin/dashboard_add_sessions_to_user.php): lookup, removal and
 * title search, now behind SessionManager methods and DQL.
 */
final class SessionManagerDrhAssignmentTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/admin/dashboard_add_sessions_to_user.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function session(string $title, bool $inUrl = true): int
    {
        $id = (int) $this->createSession($title)->getId();
        if (!$inUrl) {
            $this->conn->executeStatement('DELETE FROM access_url_rel_session WHERE session_id = ?', [$id]);
        }

        return $id;
    }

    private function link(int $sessionId, int $userId, int $relationType): void
    {
        $this->conn->insert('session_rel_user', [
            'session_id' => $sessionId,
            'user_id' => $userId,
            'relation_type' => $relationType,
            'duration' => 0,
            'registered_at' => '2020-01-01 00:00:00',
        ]);
    }

    private function user(): int
    {
        return (int) $this->createUser('drh_'.(++$this->seq).'_'.uniqid())->getId();
    }

    private function relationTypes(int $userId): array
    {
        $rows = $this->conn->fetchAllAssociative(
            'SELECT session_id, relation_type FROM session_rel_user WHERE user_id = ? ORDER BY session_id',
            [$userId]
        );

        return array_map(static fn ($r) => [(int) $r['session_id'], (int) $r['relation_type']], $rows);
    }

    public function testDrhSessionIdsKeepOnlyTheDrhRelationOfThatUserWithoutDuplicates(): void
    {
        $drh = $this->user();
        $other = $this->user();
        $a = $this->session('drh_a');
        $b = $this->session('drh_b');
        $c = $this->session('drh_c');
        $d = $this->session('drh_d');
        $this->link($a, $drh, Session::DRH);
        $this->link($b, $drh, Session::STUDENT);
        $this->link($c, $other, Session::DRH);
        $this->link($d, $drh, Session::DRH);

        $ids = SessionManager::getDrhSessionIds($drh);
        sort($ids);

        self::assertSame([$a, $d], $ids);
        self::assertSame([], SessionManager::getDrhSessionIds($this->user()));
    }

    public function testDrhSessionIdsAreRestrictedToTheAccessUrlWhenOneIsGiven(): void
    {
        $drh = $this->user();
        $inUrl = $this->session('drhu_in');
        $outOfUrl = $this->session('drhu_out', false);
        $this->link($inUrl, $drh, Session::DRH);
        $this->link($outOfUrl, $drh, Session::DRH);

        $all = SessionManager::getDrhSessionIds($drh);
        sort($all);
        self::assertSame([$inUrl, $outOfUrl], $all);
        self::assertSame([$inUrl], SessionManager::getDrhSessionIds($drh, 1));
        self::assertSame([], SessionManager::getDrhSessionIds($drh, 999999));
    }

    public function testDrhSessionIdsAreNotDuplicatedWhenTheSessionIsLinkedTwiceToTheUrl(): void
    {
        $drh = $this->user();
        $session = $this->session('drhdup');
        $this->link($session, $drh, Session::DRH);
        $this->conn->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$session]);

        self::assertSame([$session], SessionManager::getDrhSessionIds($drh, 1));
    }

    public function testSessionNamesByIdsAreOrderedByTitleAndIndexedById(): void
    {
        $b = $this->session('drhn_b');
        $a = $this->session('drhn_a');
        $this->session('drhn_not_asked');

        $names = SessionManager::getSessionNamesByIds([$b, $a]);

        self::assertSame([$a, $b], array_keys($names));
        self::assertSame(['id' => $a, 'name' => 'drhn_a'], $names[$a]);
        self::assertSame([], SessionManager::getSessionNamesByIds([]));
    }

    public function testUnsubscribeRemovesOnlyTheDrhRelationOfThatUser(): void
    {
        $drh = $this->user();
        $other = $this->user();
        $a = $this->session('drhd_a');
        $b = $this->session('drhd_b');
        $this->link($a, $drh, Session::DRH);
        $this->link($b, $drh, Session::DRH);
        $this->link($a, $drh, Session::STUDENT);
        $this->link($a, $other, Session::DRH);

        SessionManager::unsubscribeDrhFromSessions($drh);

        self::assertSame([[$a, Session::STUDENT]], $this->relationTypes($drh));
        self::assertSame([[$a, Session::DRH]], $this->relationTypes($other));
    }

    public function testUnsubscribeWithAnIdListOnlyRemovesThoseSessionsAndAnEmptyListRemovesNothing(): void
    {
        $drh = $this->user();
        $a = $this->session('drhe_a');
        $b = $this->session('drhe_b');
        $this->link($a, $drh, Session::DRH);
        $this->link($b, $drh, Session::DRH);

        SessionManager::unsubscribeDrhFromSessions($drh, []);
        self::assertSame([[$a, Session::DRH], [$b, Session::DRH]], $this->relationTypes($drh));

        SessionManager::unsubscribeDrhFromSessions($drh, [$a]);
        self::assertSame([[$b, Session::DRH]], $this->relationTypes($drh));
    }

    public function testSearchByTitlePrefixIsCaseInsensitiveOrderedExcludingAndTakesWildcardsLiterally(): void
    {
        $zeta = $this->session('Drhs_zeta');
        $alpha = $this->session('drhs_alpha');
        $this->session('xdrhs_not_a_prefix');
        $percent = $this->session('drhs%literal');
        $excluded = $this->session('drhs_excluded');

        $found = SessionManager::searchSessionNamesByTitlePrefix('DRHS', [$excluded]);
        self::assertEqualsCanonicalizing([$percent, $alpha, $zeta], array_column($found, 'id'));
        self::assertContains('Drhs_zeta', array_column($found, 'name'));

        self::assertSame([$percent], array_column(SessionManager::searchSessionNamesByTitlePrefix('drhs%'), 'id'));
        // "_" is a literal underscore, not "any character": "drhs%literal" does not match "drhs_".
        self::assertEqualsCanonicalizing(
            [$alpha, $zeta, $excluded],
            array_column(SessionManager::searchSessionNamesByTitlePrefix('drhs_'), 'id')
        );
        self::assertSame([], SessionManager::searchSessionNamesByTitlePrefix('drhs_', [$zeta, $alpha, $excluded]));
    }

    public function testSearchByTitlePrefixOrdersByTitle(): void
    {
        $c = $this->session('drho_c');
        $a = $this->session('drho_a');
        $b = $this->session('Drho_b');

        self::assertSame([$a, $b, $c], array_column(SessionManager::searchSessionNamesByTitlePrefix('drho_'), 'id'));
    }

    public function testSearchByTitlePrefixIsRestrictedToTheAccessUrl(): void
    {
        $in = $this->session('drhq_in');
        $out = $this->session('drhq_out', false);

        self::assertSame([$in, $out], array_column(SessionManager::searchSessionNamesByTitlePrefix('drhq_'), 'id'));
        self::assertSame([$in], array_column(SessionManager::searchSessionNamesByTitlePrefix('drhq', [], 1), 'id'));
    }
}
