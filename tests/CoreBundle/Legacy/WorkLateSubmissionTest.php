<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\Uuid;

/**
 * The legacy assignment upload pages refuse the submission of a learner after the end date.
 */
final class WorkLateSubmissionTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__.'/../../../public/main/work/work.lib.php';
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/work/work.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $_GET = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    private function publishedWork(int $courseId, ?int $parent = null, int $accepted = 1, int $active = 1): int
    {
        $admin = $this->getUser('admin')->getId();
        $this->conn->insert('c_student_publication', [
            'parent_id' => $parent,
            'user_id' => $admin,
            'title' => 'wp_work_'.(++$this->seq),
            'active' => $active,
            'accepted' => $accepted,
            'post_group_id' => 0,
            'sent_date' => '2020-01-01 10:00:00',
            'filetype' => 'file',
            'has_properties' => 0,
            'qualification' => 0,
            'qualificator_id' => 0,
            'weight' => 0,
            'allow_text_assignment' => 0,
            'contains_file' => 0,
            'document_id' => 0,
        ]);
        $workId = (int) $this->conn->lastInsertId();

        $typeId = (int) $this->conn->fetchOne("SELECT id FROM resource_type WHERE title = 'student_publications'");
        $now = '2020-01-01 00:00:00';
        $this->conn->executeStatement(
            'INSERT INTO resource_node (resource_type_id, creator_id, title, slug, level, path, created_at, updated_at, public, uuid)
             VALUES (?, ?, ?, ?, 1, ?, ?, ?, 0, ?)',
            [$typeId, $admin, 'wp_node_'.$workId, 'wp-node-'.$workId, 'wp-node-'.$workId.'/', $now, $now, Uuid::v4()->toBinary()]
        );
        $nodeId = (int) $this->conn->lastInsertId();
        $this->conn->update('c_student_publication', ['resource_node_id' => $nodeId], ['iid' => $workId]);
        $this->conn->insert('resource_link', [
            'resource_node_id' => $nodeId,
            'c_id' => $courseId,
            'session_id' => null,
            'visibility' => 2,
            'display_order' => 0,
            'resource_type_group' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $workId;
    }

    private function accepted(int $workId): int
    {
        return (int) $this->conn->fetchOne('SELECT accepted FROM c_student_publication WHERE iid = ?', [$workId]);
    }

    private function active(int $workId): int
    {
        return (int) $this->conn->fetchOne('SELECT active FROM c_student_publication WHERE iid = ?', [$workId]);
    }

    /**
     * The legacy upload pages only hide their form from learners once the end date has passed, so the
     * submission itself must be refused for them. A teacher still sees the form and may still submit.
     */
    public function testProcessWorkFormRefusesALateSubmissionOfALearner(): void
    {
        // Defined by global.inc.php in a web request.
        if (!\defined('DEFAULT_DOCUMENT_QUOTA')) {
            \define('DEFAULT_DOCUMENT_QUOTA', 100000000);
        }
        $learner = $this->createUser('wp_late_learner', '', '', 'ROLE_STUDENT');
        $past = gmdate('Y-m-d H:i:s', time() - 86400);
        $future = gmdate('Y-m-d H:i:s', time() + 86400);

        $this->logInLegacy($learner);
        $before = (int) $this->conn->fetchOne('SELECT COUNT(*) FROM c_student_publication');
        [$result, $errors] = $this->submitToAssignmentEndingOn($past, (int) $learner->getId());
        $this->assertNull($result);
        $this->assertContains('End date already passed', $errors, 'a late submission is refused');
        $this->assertSame($before + 1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM c_student_publication'), 'only the assignment was added');

        // The test platform refuses the file itself (disk quota): only the end date check matters here.
        [, $errors] = $this->submitToAssignmentEndingOn($future, (int) $learner->getId());
        $this->assertNotContains('End date already passed', $errors, 'a submission before the end date passes the check');

        $admin = $this->getUser('admin');
        $this->logInLegacy($admin);
        [, $errors] = $this->submitToAssignmentEndingOn($past, (int) $admin->getId());
        $this->assertNotContains('End date already passed', $errors, 'a teacher may still submit');
    }

    private function logInLegacy(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        ChamiloSession::write('_user', ['id' => $user->getId()]);
        ChamiloSession::write('_real_cid', 1);
    }

    /**
     * @return array{mixed, array<int, string>} the result of processWorkForm() and the error messages it flashed
     */
    private function submitToAssignmentEndingOn(string $endsOn, int $userId): array
    {
        $folder = $this->publishedWork(1);
        $this->conn->update('c_student_publication', ['filetype' => 'folder'], ['iid' => $folder]);
        $this->conn->insert('c_student_publication_assignment', [
            'publication_id' => $folder,
            'ends_on' => $endsOn,
            'add_to_calendar' => 0,
            'enable_qualification' => 0,
        ]);
        Container::getEntityManager()->clear();
        Container::getRequest()->files->set('file', $this->getUploadedFile());
        Container::getSession()->getFlashBag()->clear();

        $result = processWorkForm(
            ['iid' => $folder],
            ['title' => 'wp_upload', 'description' => 'wp', 'contains_file' => 1],
            ['real_id' => 1, 'code' => (string) $this->getCourse(1)?->getCode()],
            0,
            0,
            $userId,
            $this->getUploadedFileArray()
        );

        return [$result, Container::getSession()->getFlashBag()->get('danger')];
    }
}
