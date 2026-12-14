<?php

/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;

/**
 * Plugin class for the NotebookTeacher plugin.
 *
 * @author Jose Angel Ruiz <desarrollo@nosolored.com>
 * @author Julio Montoya
 */
class NotebookTeacherPlugin extends Plugin
{
    const TABLE_NOTEBOOKTEACHER = 'plugin_notebook_teacher';
    public $isCoursePlugin = true;

    /**
     * NotebookTeacherPlugin constructor.
     */
    protected function __construct()
    {
        parent::__construct(
            '1.1',
            'Jose Angel Ruiz - NoSoloRed (original author), Julio Montoya',
            []
        );

        $this->isAdminPlugin = true;
    }

    /**
     * @return NotebookTeacherPlugin
     */
    public static function create()
    {
        static $result = null;

        return $result ?: $result = new self();
    }


    /**
     * Keep the course tool visible only for teachers and course editors.
     *
     * @return string
     */
    public function getToolIconVisibilityPerUserStatus()
    {
        return self::TAB_FILTER_NO_STUDENT;
    }

    /**
     * This method creates the tables required to this plugin.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function install()
    {
        // Installing course settings
        $this->install_course_fields_in_all_courses();

        $tablesToBeCompared = [self::TABLE_NOTEBOOKTEACHER];
        $em = Database::getManager();
        $cn = $em->getConnection();
        $sm = $cn->createSchemaManager();
        $tables = $sm->tablesExist($tablesToBeCompared);

        if ($tables) {
            return false;
        }

        $list = [
            '/64/notebookteacher.png',
            '/64/notebookteacher_na.png',
            '/32/notebookteacher.png',
            '/32/notebookteacher_na.png',
            '/32/test2pdf_na.png',
            '/22/notebookteacher.png',
        ];

        foreach ($list as $file) {
            $source = __DIR__.'/../resources/img/'.$file;
            $destination = __DIR__.'/../../../main/img/icons/'.$file;
            $res = @copy($source, $destination);
            if (!$res) {
                break;
            }
        }

        require_once api_get_path(SYS_PLUGIN_PATH).'NotebookTeacher/database.php';
    }

    /**
     * This method drops the plugin tables.
     */
    public function uninstall()
    {
        // Deleting course settings.
        $this->uninstall_course_fields_in_all_courses();

        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        $tablesToBeDeleted = [self::TABLE_NOTEBOOKTEACHER];
        foreach ($tablesToBeDeleted as $tableToBeDeleted) {
            if ($schemaManager->tablesExist([$tableToBeDeleted])) {
                $schemaManager->dropTable($tableToBeDeleted);
            }
        }
        $this->manageTab(false);
    }

    /**
     * Update.
     */
    public function update()
    {
        $tableNotebookTeacher = self::TABLE_NOTEBOOKTEACHER;

        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        $currentTable = $schemaManager->introspectTable($tableNotebookTeacher);
        if (!$currentTable->hasColumn('student_id')) {
            // The default makes the existing rows get 0 on every platform.
            $newTable = clone $currentTable;
            $newTable->addColumn('student_id', 'integer', ['unsigned' => true, 'notnull' => true, 'default' => 0]);
            PluginSchemaHelper::alterTable(Database::getManager()->getConnection(), $schemaManager->createComparator()->compareTables($currentTable, $newTable));
        }

        $srcfile1 = __DIR__.'/../resources/img/64/notebookteacher.png';
        $srcfile2 = __DIR__.'/../resources/img/64/notebookteacher_na.png';
        $srcfile3 = __DIR__.'/../resources/img/32/notebookteacher.png';
        $srcfile4 = __DIR__.'/../resources/img/22/notebookteacher.png';
        $dstfile1 = __DIR__.'/../../../main/img/icons/64/notebookteacher.png';
        $dstfile2 = __DIR__.'/../../../main/img/icons/64/notebookteacher_na.png';
        $dstfile3 = __DIR__.'/../../../main/img/icons/32/notebookteacher.png';
        $dstfile4 = __DIR__.'/../../../main/img/notebookteacher.png';
        copy($srcfile1, $dstfile1);
        copy($srcfile2, $dstfile2);
        copy($srcfile3, $dstfile3);
        copy($srcfile4, $dstfile4);

        Display::display_header(get_lang(ucfirst(self::TABLE_NOTEBOOKTEACHER)));
        echo 'Plugin actualizado';
        Display::display_footer();
    }
}
