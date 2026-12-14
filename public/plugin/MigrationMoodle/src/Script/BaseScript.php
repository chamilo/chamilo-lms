<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Script;

use Chamilo\PluginBundle\MigrationMoodle\Traits\MapTrait\MapTrait;

/**
 * Class BaseScript.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Script
 */
abstract class BaseScript
{
    use MapTrait;

    /**
     * BaseScript constructor.
     */
    public function __construct()
    {
        $this->calledClass = get_called_class();
    }

    public function run()
    {
        \Database::insert(
            'plugin_migrationmoodle_task',
            ['name' => $this->getTaskName()]
        );

        $this->process();
    }

    abstract public function process();

    /**
     * @param int $userId
     *
     * @return bool
     */
    protected function isLoadedUser($userId)
    {
        return $this->isLoadedId($userId, 'users_task');
    }

    /**
     * @param int $lpId
     *
     * @return bool
     */
    protected function isMigratedLearningPath($lpId)
    {
        return $this->isLoadedId($lpId, 'course_sections_task');
    }

    /**
     * @param int $scormId
     *
     * @return bool
     */
    protected function isMigratedScorm($scormId)
    {
        return $this->isLoadedId($scormId, 'course_modules_scorm_task');
    }

    /**
     * @param string $message
     */
    protected function showMessage($message)
    {
        echo '['.date(\DateTime::ATOM)."]\t$message".PHP_EOL;
    }

    /**
     * @param int    $id
     * @param string $taskName
     *
     * @return bool
     */
    private function isLoadedId($id, $taskName)
    {
        $count = \Database::getConnection()->createQueryBuilder()
            ->select('COUNT(pmi.id)')
            ->from('plugin_migrationmoodle_item', 'pmi')
            ->innerJoin('pmi', 'plugin_migrationmoodle_task', 'pmt', 'pmi.task_id = pmt.id')
            ->where('pmt.name = :task')
            ->andWhere('pmi.loaded_id = :loaded')
            ->setParameter('task', $taskName)
            ->setParameter('loaded', (int) $id)
            ->executeQuery()
            ->fetchOne();

        return (int) $count > 0;
    }
}
