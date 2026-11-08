<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Exception\NotAllowedException;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Characterization of the legacy dropbox helpers (public/main/dropbox/dropbox_functions.inc.php).
 *
 * The dropbox tool itself now runs on Vue + API Platform (CDropboxFile resources); these helpers are only
 * reachable through public/main/dropbox/*.php typed by URL, see the decisions file. They pin the rows read and
 * written in c_dropbox_category/file/post/person/feedback so a rewrite to Doctrine keeps the same behaviour.
 * Fixtures are raw prepared inserts into course 1 (and 2 for the isolation checks); tags start with "db_".
 */
final class DropboxCharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const MAILING_ID_BASE = 10000000;

    private Connection $conn;
    private int $seq = 0;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__.'/../../../public/main/dropbox/dropbox_functions.inc.php';
        require_once __DIR__.'/../../../public/main/dropbox/dropbox_class.inc.php';
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/dropbox/index.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $this->setContext(1, 1);
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function setContext(int $userId, int $courseId, int $sessionId = 0): void
    {
        \ChamiloSession::write('_user', ['id' => $userId, 'user_id' => $userId]);
        \ChamiloSession::write('_real_cid', $courseId);
        \ChamiloSession::write('_cid', 1 === $courseId ? 'AIACT' : 'USINGCHAMILO');
        \ChamiloSession::write('_course', api_get_course_info(1 === $courseId ? 'AIACT' : 'USINGCHAMILO'));
        \ChamiloSession::write('sid', $sessionId);
        \ChamiloSession::erase('login_as');
        Container::getEntityManager()->clear();
    }

    /**
     * Inserts a category and sets cat_id to its iid, as store_addcategory() does.
     */
    private function category(int $userId, string $kind, int $courseId = 1, int $sessionId = 0, ?string $title = null): int
    {
        $this->conn->insert('c_dropbox_category', [
            'c_id' => $courseId,
            'cat_id' => 0,
            'title' => $title ?? 'db_cat_'.(++$this->seq),
            'received' => 'received' === $kind ? 1 : 0,
            'sent' => 'sent' === $kind ? 1 : 0,
            'user_id' => $userId,
            'session_id' => $sessionId,
        ]);
        $id = (int) $this->conn->lastInsertId();
        $this->conn->update('c_dropbox_category', ['cat_id' => $id], ['iid' => $id]);

        return $id;
    }

    private function file(int $uploader, int $catId = 0, int $courseId = 1, string $filename = ''): int
    {
        $n = ++$this->seq;
        $this->conn->insert('c_dropbox_file', [
            'c_id' => $courseId,
            'uploader_id' => $uploader,
            'filename' => '' !== $filename ? $filename : 'db_file_'.$n.'.txt',
            'filesize' => 10,
            'title' => 'db_title_'.$n,
            'description' => 'db_desc',
            'author' => 'db_author',
            'upload_date' => '2020-01-01 10:00:00',
            'last_upload_date' => '2020-01-01 10:00:00',
            'cat_id' => $catId,
            'session_id' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function person(int $fileId, int $userId, int $courseId = 1): void
    {
        $this->conn->insert('c_dropbox_person', ['c_id' => $courseId, 'file_id' => $fileId, 'user_id' => $userId]);
    }

    private function post(int $fileId, int $destUser, int $catId = 0, int $courseId = 1): void
    {
        $this->conn->insert('c_dropbox_post', [
            'c_id' => $courseId,
            'file_id' => $fileId,
            'dest_user_id' => $destUser,
            'cat_id' => $catId,
            'session_id' => 0,
            'feedback_date' => '2020-01-01 10:00:00',
            'feedback' => null,
        ]);
    }

    private function feedbackRow(int $fileId, int $courseId = 1): void
    {
        $this->conn->insert('c_dropbox_feedback', [
            'c_id' => $courseId,
            'feedback_id' => 0,
            'file_id' => $fileId,
            'author_user_id' => 1,
            'feedback' => 'db_fb',
            'feedback_date' => '2020-01-01 10:00:00',
        ]);
    }

    /**
     * Runs the callable and returns the first PHP warning it raised ('' if none), so a pinned warning does not
     * depend on PHPUnit's deprecated expectWarning().
     */
    private function warningRaisedBy(callable $call): string
    {
        $message = '';
        set_error_handler(static function (int $no, string $str) use (&$message): bool {
            $message = '' === $message ? $str : $message;

            return true;
        }, E_WARNING);
        try {
            $call();
        } finally {
            restore_error_handler();
        }

        return $message;
    }

    private function rows(string $table, string $where, array $params = []): int
    {
        return (int) $this->conn->fetchOne("SELECT COUNT(*) FROM $table WHERE $where", $params);
    }

    // ---------------------------------------------------------------- categories: reading

    // ---------------------------------------------------------------- categories: writing

    // ---------------------------------------------------------------- delete_category

    // ---------------------------------------------------------------- store_move

    // ---------------------------------------------------------------- visibility of files

    // ---------------------------------------------------------------- feedback

    public function testStoreFeedbackInsertsTheRowAndSetsFeedbackIdToIid(): void
    {
        $file = $this->file(2);
        $this->post($file, 1);
        $_GET['id'] = (string) $file;
        $_POST['feedback'] = 'db_nice work';

        $this->assertSame(get_lang('The feedback message has been stored'), store_feedback());

        $row = $this->conn->fetchAssociative('SELECT * FROM c_dropbox_feedback WHERE file_id = ?', [$file]);
        $this->assertSame('db_nice work', $row['feedback']);
        $this->assertSame(1, (int) $row['author_user_id']);
        $this->assertSame(1, (int) $row['c_id']);
        $this->assertSame((int) $row['iid'], (int) $row['feedback_id']);
        $this->assertLessThanOrEqual(10, abs(time() - strtotime($row['feedback_date'].' UTC')));
    }

    public function testStoreFeedbackIsRefusedOnAFileTheUserCannotSee(): void
    {
        // Access control: the file id comes from the request. Feedback is only stored on a file the user sent
        // or received in this course, not on someone else's file nor on one of another course.
        $_POST['feedback'] = 'db_injected';
        $someoneElses = $this->file(2);
        $this->person($someoneElses, 2);
        $foreign = $this->file(2, 0, 2);
        $this->person($foreign, 1, 2);

        foreach ([$someoneElses, $foreign, 999999999] as $id) {
            $_GET['id'] = (string) $id;
            $this->assertSame(get_lang('Feedback error'), store_feedback());
        }

        $this->assertSame(0, $this->rows('c_dropbox_feedback', "feedback = 'db_injected'"));
    }

    public function testStoreFeedbackIsAcceptedOnASentOrReceivedFile(): void
    {
        $_POST['feedback'] = 'db_ok';
        $sent = $this->file(1);
        $this->person($sent, 1);
        $received = $this->file(2);
        $this->post($received, 1);

        foreach ([$sent, $received] as $id) {
            $_GET['id'] = (string) $id;
            $this->assertSame(get_lang('The feedback message has been stored'), store_feedback());
        }

        $this->assertSame(2, $this->rows('c_dropbox_feedback', "feedback = 'db_ok'"));
    }

    // ---------------------------------------------------------------- mailing helpers and cleanup
}
