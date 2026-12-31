<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Doctrine\DBAL\Connection;
use learnpath;
use ScormApi;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The learning path runtime posts a status and a score for the current item. Only SCORM and AICC content may
 * report its own results: for any other item they would let the learner write their own completion and grade.
 * Titles start with "sa_".
 */
final class ScormApiClientResultsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const USER_ID = 1;

    private int $courseId = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/lp/lp_ajax_save_item.php');
        $request->setSession($session);
        Container::setRequest($request);
        $container->get('request_stack')->push($request);

        $admin = $this->getUser('admin');
        $container->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );
        ChamiloSession::write('_user', ['id' => self::USER_ID]);
        $this->courseId = (int) $this->createCourse('scorm-results-'.uniqid())->getId();
        ChamiloSession::write('_real_cid', $this->courseId);
        $course = api_get_course_info_by_id($this->courseId);
        ChamiloSession::write('_cid', $course['code']);
        ChamiloSession::write('_course', $course);
    }

    protected function tearDown(): void
    {
        foreach (['lpobject', 'oLP', '_user', '_real_cid', '_cid', '_course'] as $key) {
            ChamiloSession::erase($key);
        }
        parent::tearDown();
    }

    public function testAScoReportsItsOwnResults(): void
    {
        [$status, $score] = $this->postResults('sco', 'passed');

        $this->assertSame('passed', $status);
        $this->assertSame(100.0, $score);
    }

    public function testADocumentIsCompletedWithoutTheScoreOfTheBrowser(): void
    {
        [$status, $score] = $this->postResults('document', 'passed');

        $this->assertSame('completed', $status);
        $this->assertSame(0.0, $score);
    }

    public function testAHotPotatoesItemIgnoresTheResultsOfTheBrowser(): void
    {
        foreach (['passed', ''] as $posted) {
            [$status, $score] = $this->postResults('hotpotatoes', $posted);

            $this->assertSame('not attempted', $status);
            $this->assertSame(0.0, $score);
        }
    }

    public function testATestItemIgnoresTheResultsOfTheBrowser(): void
    {
        [$status, $score, $progress] = $this->postResults('quiz', 'passed');

        $this->assertSame('not attempted', $status);
        $this->assertSame(0.0, $score);
        $this->assertSame(0, $progress);
    }

    /**
     * @return array{0: string, 1: float, 2: int} the stored item status, item score and path progress
     */
    private function postResults(string $itemType, string $status): array
    {
        ChamiloSession::erase('lpobject');
        $conn = $this->conn();
        $conn->executeStatement(
            "INSERT INTO c_lp (lp_type, title, path, force_commit, content_maker, content_license, js_lib, debug, theme,
                author, prerequisite, hide_toc_frame, seriousgame_mode, autolaunch, max_attempts, subscribe_users,
                created_on, modified_on)
             VALUES (2, 'sa_lp', '', 0, '', '', '', 0, '', '', 0, 0, 0, 0, 0, 0, '2030-01-01 00:00:00', '2030-01-01 00:00:00')"
        );
        $lpId = (int) $conn->lastInsertId();

        $em = $this->getEntityManager();
        $root = (new CLpItem())->setTitle('root')->setPath('root')->setLp($em->find(CLp::class, $lpId))->setItemType('root');
        $em->persist($root);
        $em->flush();
        $rootId = (int) $root->getIid();
        $em->clear();

        $lp = new learnpath($em->find(CLp::class, $lpId), api_get_course_info_by_id($this->courseId), self::USER_ID);
        $itemId = (int) $lp->add_item($em->find(CLpItem::class, $rootId), 0, 'document', 0, 'sa_item');
        $conn->executeStatement('UPDATE c_lp_item SET item_type = ? WHERE iid = ?', [$itemType, $itemId]);
        $em->clear();

        ScormApi::saveItem($lpId, self::USER_ID, 0, $itemId, '100', '100', '0', $status, 10, '', '', [], 'none', null, $this->courseId, 1, 0, 1);

        $row = $conn->fetchAssociative(
            'SELECT iv.status, iv.score, v.progress FROM c_lp_item_view iv
             INNER JOIN c_lp_view v ON v.iid = iv.lp_view_id
             WHERE iv.lp_item_id = ? ORDER BY iv.iid DESC LIMIT 1',
            [$itemId]
        );
        if (false === $row) {
            return ['not attempted', 0.0, 0];
        }

        return [(string) $row['status'], (float) $row['score'], (int) $row['progress']];
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }
}
