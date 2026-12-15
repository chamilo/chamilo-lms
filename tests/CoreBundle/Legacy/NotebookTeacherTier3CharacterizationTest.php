<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use NotebookTeacher;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Characterization tests for NotebookTeacher::getNoteInformation() and deleteNote() (table plugin_notebook_teacher):
 * a note is only reachable by its owner, inside the current course.
 */
final class NotebookTeacherTier3CharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use PluginTier3SchemaTrait;

    private const COURSE = 987010;
    private const OWNER = 987011;
    private const OTHER = 987012;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::ensurePluginTable('NotebookTeacher', 'plugin_notebook_teacher');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new HttpSession(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/NotebookTeacher/src/index.php');
        $request->setSession($session);
        $request->setLocale('en_US');
        Container::setRequest($request);
        ChamiloSession::write('_user', ['id' => self::OWNER]);
        ChamiloSession::write('_real_cid', self::COURSE);

        require_once api_get_path(SYS_PLUGIN_PATH).'NotebookTeacher/src/NotebookTeacherPlugin.php';

        require_once api_get_path(SYS_PLUGIN_PATH).'NotebookTeacher/src/NotebookTeacher.php';
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        ChamiloSession::erase('_real_cid');
        parent::tearDown();
    }

    public function testNoteInformationReturnsTheAliasedColumnsOfTheOwnNote(): void
    {
        $id = $this->note(self::COURSE, self::OWNER, 'My title', 'My comment', 55, 3);

        $info = NotebookTeacher::getNoteInformation($id);

        $this->assertSame($id, (int) $info['notebook_id']);
        $this->assertSame('My title', $info['note_title']);
        $this->assertSame('My comment', $info['note_comment']);
        $this->assertSame(3, (int) $info['session_id']);
        $this->assertSame(55, (int) $info['student_id']);
        $this->assertSame(['notebook_id', 'note_title', 'note_comment', 'session_id', 'student_id'], array_values(array_filter(array_keys($info), 'is_string')));
    }

    public function testNoteInformationIsEmptyForAnotherUsersNoteAnotherCourseOrAnEmptyId(): void
    {
        $foreign = $this->note(self::COURSE, self::OTHER, 'x', 'y', 1, 0);
        $elsewhere = $this->note(self::COURSE + 1, self::OWNER, 'x', 'y', 1, 0);

        $this->assertSame([], NotebookTeacher::getNoteInformation($foreign));
        $this->assertSame([], NotebookTeacher::getNoteInformation($elsewhere));
        $this->assertSame([], NotebookTeacher::getNoteInformation(0));
        $this->assertSame([], NotebookTeacher::getNoteInformation(0 + 999999999));
    }

    public function testDeleteNoteRemovesOnlyTheOwnNoteOfTheCurrentCourse(): void
    {
        $mine = $this->note(self::COURSE, self::OWNER, 'a', 'b', 1, 0);
        $foreign = $this->note(self::COURSE, self::OTHER, 'a', 'b', 1, 0);
        $elsewhere = $this->note(self::COURSE + 1, self::OWNER, 'a', 'b', 1, 0);

        $this->assertFalse(NotebookTeacher::deleteNote($foreign));
        $this->assertFalse(NotebookTeacher::deleteNote($elsewhere));
        $this->assertSame(1, $this->exists($foreign));
        $this->assertSame(1, $this->exists($elsewhere));

        $this->assertTrue(NotebookTeacher::deleteNote($mine));
        $this->assertSame(0, $this->exists($mine));
        $this->assertFalse(NotebookTeacher::deleteNote($mine), 'Already deleted: nothing affected');
    }

    public function testDeleteNoteRejectsNonIntegerIds(): void
    {
        $mine = $this->note(self::COURSE, self::OWNER, 'a', 'b', 1, 0);

        $this->assertFalse(NotebookTeacher::deleteNote(''));
        $this->assertFalse(NotebookTeacher::deleteNote(0));
        $this->assertFalse(NotebookTeacher::deleteNote($mine.' OR 1=1'));
        $this->assertSame(1, $this->exists($mine));
    }

    public function testDisplayNotesListsTheNotesOfTheCourseSessionAndStudentInTheChosenOrder(): void
    {
        $this->note(self::COURSE, self::OWNER, 'nt_b_second', 'c', 0, 0, '2030-01-02 03:04:05', '2030-01-09 03:04:05');
        $this->note(self::COURSE, self::OWNER, 'nt_a_third', 'c', 0, 0, '2030-01-03 03:04:05', '2030-01-03 03:04:05');
        $this->note(self::COURSE, self::OWNER, 'nt_c_first', 'c', 0, 0, '2030-01-01 03:04:05', '2030-01-01 03:04:05');
        $this->note(self::COURSE, self::OWNER, 'nt_other_course', 'c', 0, 0, '2030-01-01 03:04:05', '2030-01-01 03:04:05', self::COURSE + 1);
        $this->note(self::COURSE, self::OWNER, 'nt_other_session', 'c', 0, 3, '2030-01-01 03:04:05', '2030-01-01 03:04:05');
        $this->note(self::COURSE, self::OWNER, 'nt_student_55', 'c', 55, 0, '2030-01-04 03:04:05', '2030-01-04 03:04:05');

        $this->assertSame(['nt_c_first', 'nt_b_second', 'nt_a_third'], $this->titles($this->display([])), 'creation date, ascending when no direction is given');
        $this->assertSame(['nt_a_third', 'nt_b_second', 'nt_c_first'], $this->titles($this->display(['direction' => 'DESC'], 'creation_date')), 'creation date, descending');
        $this->assertSame(['nt_a_third', 'nt_b_second', 'nt_c_first'], $this->titles($this->display([], 'title')), 'title, ascending');
        $this->assertSame(['nt_c_first', 'nt_b_second', 'nt_a_third'], $this->titles($this->display(['direction' => 'DESC'], 'title')), 'title, descending');
        $this->assertSame(['nt_c_first', 'nt_a_third', 'nt_b_second'], $this->titles($this->display([], 'update_date')), 'last modification date');
        $this->assertSame(['nt_student_55'], $this->titles($this->display(['student_id' => '55'])), 'a student only sees the notes about them');
        $this->assertSame([], $this->titles($this->display(['student_id' => '56'])), 'a student without notes: the notes list stays empty');
    }

    public function testDisplayNotesKeepsTheInsertionOrderWhenTheSortKeyIsTheSame(): void
    {
        foreach (['nt_t_c', 'nt_t_a', 'nt_t_b'] as $title) {
            $this->note(self::COURSE, self::OWNER, $title, 'c', 0, 0);
        }

        $this->assertSame(['nt_t_c', 'nt_t_a', 'nt_t_b'], $this->titles($this->display([])));
        $this->assertSame(['nt_t_c', 'nt_t_a', 'nt_t_b'], $this->titles($this->display(['direction' => 'DESC'])));
    }

    public function testDisplayNotesCountsTheNotesOfTheCourseSessionAndStudent(): void
    {
        $this->note(self::COURSE, self::OWNER, 'nt_k1', 'c', 0, 0);
        $this->note(self::COURSE, self::OWNER, 'nt_k2', 'c', 55, 0);
        $this->note(self::COURSE, self::OWNER, 'nt_k3', 'c', 55, 0);
        $this->note(self::COURSE, self::OWNER, 'nt_k4', 'c', 55, 3);
        $this->note(self::COURSE + 1, self::OWNER, 'nt_k5', 'c', 55, 0);

        $this->assertSame('3', $this->stats($this->display([]))[1], 'every student, base session');
        $this->assertSame('2', $this->stats($this->display(['student_id' => '55']))[1], 'one student');
        $this->assertSame('0', $this->stats($this->display(['student_id' => '56']))[1]);
        $this->assertSame('1', $this->stats($this->display([], 'creation_date', 3))[1], 'another session');
    }

    private function conn(): Connection
    {
        return self::getContainer()->get('doctrine')->getConnection();
    }

    private function exists(int $id): int
    {
        return (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM plugin_notebook_teacher WHERE id = ?', [$id]);
    }

    /**
     * @param array<string, string> $get
     */
    private function display(array $get, string $view = 'creation_date', int $session = 0): string
    {
        $admin = $this->getUser('admin');
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        ChamiloSession::write('_user', ['id' => $admin->getId()]);
        $_GET = $get;
        ChamiloSession::write('notebook_view', $view);
        ChamiloSession::write('sid', $session);
        ob_start();

        try {
            NotebookTeacher::displayNotes();
        } finally {
            $html = (string) ob_get_clean();
            $_GET = [];
            ChamiloSession::write('_user', ['id' => self::OWNER]);
            ChamiloSession::erase('notebook_view');
            ChamiloSession::erase('sid');
        }

        return $html;
    }

    /**
     * @return list<string> the titles of the rendered note cards, in display order
     */
    private function titles(string $html): array
    {
        preg_match_all('#<h4 class="text-base font-semibold text-gray-90">(.*?)</h4>#', $html, $matches);

        return $matches[1];
    }

    /**
     * @return list<string> the values of the stat cards: learners, notes, current filter
     */
    private function stats(string $html): array
    {
        preg_match_all('#<p class="text-lg font-semibold text-gray-90">(.*?)</p>#', $html, $matches);

        return $matches[1];
    }

    private function note(int $course, int $user, string $title, string $comment, int $student, int $session, string $created = '2030-01-02 03:04:05', string $updated = '2030-01-02 03:04:05', ?int $courseId = null): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO plugin_notebook_teacher (c_id, session_id, user_id, student_id, course, title, description, creation_date, update_date, status)
             VALUES (?, ?, ?, ?, 'X', ?, ?, ?, ?, 0)",
            [$courseId ?? $course, $session, $user, $student, $title, $comment, $created, $updated]
        );

        return (int) $this->conn()->lastInsertId();
    }
}
