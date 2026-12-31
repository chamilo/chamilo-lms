<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use DocumentManager;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Characterization tests for DocumentManager (document.lib.php), the legacy document helpers.
 *
 * Most of the library already goes through the CDocument repository (resource nodes and links); what still carries
 * raw SQL is pinned here. The classification (callers searched under public/, src/, tests/):
 *
 *   LIVE  get_document_data_by_id (35 callers), get_document_id (8), get_course_quota (9), enough_space (2),
 *         folderExists (3: upload and session AJAX), get_all_document_folders (2)
 *   DEAD  documentExists, is_visible, attach_gradebook_certificate, get_default_certificate_id,
 *         remove_attach_certificate, get_document_id_of_directory_certificate (no callers),
 *         delete_document_from_search_engine (no callers, needs the search engine)
 *
 * Fixtures: documents are raw resource_node + c_document + resource_link rows under course 1 (no repository
 * creation, which deadlocks under concurrent suites). Titles start with "dl_".
 */
final class DocumentLibCharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private int $seq = 0;

    /**
     * @var array<int, array{id: int, code: string}> keyed 1 (own course) and 2 (other course)
     */
    private array $courses = [];

    protected function setUp(): void
    {
        // Defined by global.inc.php on a real page, which the test kernel does not load.
        if (!\defined('DEFAULT_DOCUMENT_QUOTA')) {
            \define('DEFAULT_DOCUMENT_QUOTA', 100000000);
        }
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/document/document.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        ChamiloSession::erase('studentview');
        ChamiloSession::erase('id_session');
        ChamiloSession::erase('_gid');
        // The test database of 2.0 has no demo courses: the test creates its own.
        foreach ([1, 2] as $n) {
            $course = $this->createCourse('dl_course_'.$n);
            $this->courses[$n] = ['id' => (int) $course->getId(), 'code' => $course->getCode()];
        }
        ChamiloSession::write('_real_cid', $this->courses[1]['id']);
        ChamiloSession::write('_cid', $this->courses[1]['code']);
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_real_cid');
        ChamiloSession::erase('_cid');
        self::getContainer()->get('security.token_storage')->setToken(null);
        parent::tearDown();
    }

    // ------------------------------------------------------------------ quota

    // ------------------------------------------------------------------ get_document_data_by_id / get_document_id

    public function testGetDocumentDataByIdRefusesADocumentOfAnotherCourse(): void
    {
        $foreign = $this->doc('dl_course_two_file', 'file', null, 2);

        // Security: the data (title, comment) of a document of ANOTHER course must not come back.
        $this->assertFalse(DocumentManager::get_document_data_by_id($foreign, $this->courses[1]['code']));

        $own = $this->doc('dl_course_one_file', 'file', null, 1);
        $data = DocumentManager::get_document_data_by_id($own, $this->courses[1]['code']);
        $this->assertSame('dl_course_one_file', $data['title']);
        $this->assertSame('file', $data['filetype']);
    }

    // ------------------------------------------------------------------ folderExists (broken raw SQL)

    // ------------------------------------------------------------------ dead helpers on dropped columns

    // ------------------------------------------------------------------ helpers

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /**
     * Raw fixture: node + c_document + published link. Returns the c_document iid.
     */
    private function doc(string $title, string $type, ?int $parentDocIid = null, int $courseId = 1): int
    {
        $this->seq++;
        $courseId = $this->courses[$courseId]['id'];
        $parentNode = null === $parentDocIid
            ? $this->conn()->fetchOne('SELECT resource_node_id FROM course WHERE id = ?', [$courseId])
            : $this->conn()->fetchOne('SELECT resource_node_id FROM c_document WHERE iid = ?', [$parentDocIid]);
        $this->conn()->executeStatement(
            "INSERT INTO resource_node (resource_type_id, creator_id, parent_id, title, slug, level, path, created_at, updated_at, public, uuid)
             VALUES ((SELECT MIN(id) FROM resource_type WHERE title = 'files'), 1, ?, ?, ?, 1, ?, '2030-01-01 00:00:00', '2030-01-01 00:00:00', 0, ?)",
            [$parentNode, $title, 'dl-'.$this->seq.'-'.uniqid(), '/dl'.$this->seq.'-'.uniqid(), Uuid::v4()->toBinary()]
        );
        $nodeId = (int) $this->conn()->lastInsertId();
        // Real nodes carry a materialised path "<parent path><title>-<id>/".
        $this->conn()->executeStatement(
            'UPDATE resource_node SET path = CONCAT((SELECT p.path FROM (SELECT path FROM resource_node WHERE id = ?) p), ?, ?, ?) WHERE id = ?',
            [$parentNode, $title, '-', $nodeId.'/', $nodeId]
        );
        $this->conn()->executeStatement(
            'INSERT INTO c_document (resource_node_id, title, filetype, readonly, template) VALUES (?, ?, ?, 0, 0)',
            [$nodeId, $title, $type]
        );
        $iid = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement(
            "INSERT INTO resource_link (resource_node_id, c_id, visibility, display_order, resource_type_group, created_at, updated_at)
             VALUES (?, ?, 2, 0, 0, '2030-01-01 00:00:00', '2030-01-01 00:00:00')",
            [$nodeId, $courseId]
        );

        return $iid;
    }
}
