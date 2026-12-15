<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;

/**
 * Class UserQuestionAttemptLoader.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class UserQuestionAttemptLoader implements LoaderInterface
{
    /**
     * {@inheritdoc}
     */
    public function load(array $incomingData)
    {
        // track_e_attempt has no c_id nor session_id: the course and the session come from the exercise result.
        return \Database::insert(
            \Database::get_main_table(TABLE_STATISTIC_TRACK_E_ATTEMPT),
            [
                'exe_id' => $incomingData['exe_id'],
                'user_id' => $incomingData['user_id'],
                'question_id' => $incomingData['question_id'],
                'answer' => $incomingData['answer'],
                'marks' => (float) $incomingData['marks'],
                'teacher_comment' => '',
                'tms' => $incomingData['tms']->format('Y-m-d H:i:s'),
                'position' => 0,
                'seconds_spent' => 0,
            ]
        );
    }
}
