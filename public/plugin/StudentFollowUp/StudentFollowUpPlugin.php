<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\PluginBundle\StudentFollowUp\Entity\CarePost;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * Class StudentFollowUpPlugin.
 */
class StudentFollowUpPlugin extends Plugin
{
    public const TABLE_POST = 'sfu_post';

    public $hasEntity = true;

    protected function __construct()
    {
        parent::__construct(
            '0.1',
            'Julio Montoya',
            []
        );
    }

    public static function create(): self
    {
        static $result = null;

        return $result ??= new self();
    }

    public function install(): void
    {
        $schema = Database::getManager()->getConnection()->createSchemaManager();

        if ($schema->tablesExist([self::TABLE_POST])) {
            return;
        }

        $table = new Table(self::TABLE_POST);
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('insert_user_id', Types::INTEGER);
        $table->addColumn('user_id', Types::INTEGER);
        $table->addColumn('parent_id', Types::INTEGER, ['notnull' => false, 'default' => null]);
        $table->addColumn('title', Types::TEXT);
        $table->addColumn('content', Types::TEXT, ['notnull' => false, 'default' => null]);
        $table->addColumn('external_care_id', Types::STRING, ['length' => 255, 'notnull' => false, 'default' => null]);
        $table->addColumn('created_at', Types::DATETIME_MUTABLE, ['notnull' => false, 'default' => null]);
        $table->addColumn('updated_at', Types::DATETIME_MUTABLE, ['notnull' => false, 'default' => null]);
        $table->addColumn('private', Types::BOOLEAN);
        $table->addColumn('external_source', Types::BOOLEAN);
        // Serialized array: the comment is the Doctrine type hint of the "array" type.
        $table->addColumn('tags', Types::TEXT, ['comment' => '(DC2Type:array)']);
        $table->addColumn('attachment', Types::STRING, ['length' => 255]);
        $table->addColumn('lft', Types::INTEGER, ['notnull' => false, 'default' => null]);
        $table->addColumn('rgt', Types::INTEGER, ['notnull' => false, 'default' => null]);
        $table->addColumn('lvl', Types::INTEGER, ['notnull' => false, 'default' => null]);
        $table->addColumn('root', Types::INTEGER, ['notnull' => false, 'default' => null]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['insert_user_id'], 'IDX_35F9473C9C859CC3');
        $table->addIndex(['user_id'], 'IDX_35F9473CA76ED395');
        $table->addIndex(['parent_id'], 'IDX_35F9473C727ACA70');
        $table->addForeignKeyConstraint('user', ['insert_user_id'], ['id'], [], 'FK_35F9473C9C859CC3');
        $table->addForeignKeyConstraint('user', ['user_id'], ['id'], [], 'FK_35F9473CA76ED395');
        $table->addForeignKeyConstraint(self::TABLE_POST, ['parent_id'], ['id'], ['onDelete' => 'SET NULL'], 'FK_35F9473C727ACA70');
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8');
        $table->addOption('collate', 'utf8_unicode_ci');

        PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);
    }

    public function uninstall(): void
    {
        $schema = Database::getManager()->getConnection()->createSchemaManager();

        if ($schema->tablesExist([self::TABLE_POST])) {
            $schema->dropTable(self::TABLE_POST);
        }
    }

    public static function getPermissions(int $studentId, int $currentUserId): array
    {
        $installed = AppPlugin::getInstance()->isInstalled('StudentFollowUp') || AppPlugin::getInstance()->isInstalled('studentfollowup');
        if (false === $installed) {
            return [
                'is_allow' => false,
                'show_private' => false,
            ];
        }

        if ($studentId === $currentUserId) {
            return [
                'is_allow' => true,
                'show_private' => true,
            ];
        }

        $isHrm = api_is_hrm();
        $isHrmRelatedViaPost = false;
        $isCourseCoach = false;
        $isHrmRelatedToSession = false;
        $isAdmin = api_is_platform_admin();

        if ($isHrm) {
            $criteria = [
                'user' => $studentId,
                'insertUser' => $currentUserId,
            ];
            $repo = Database::getManager()->getRepository(CarePost::class);
            $post = $repo->findOneBy($criteria);
            if ($post) {
                $isHrmRelatedViaPost = true;
            }
        }

        $sessions = SessionManager::get_sessions_by_user($studentId, false, true);
        if (!empty($sessions)) {
            foreach ($sessions as $session) {
                $sessionId = (int) $session['session_id'];
                $sessionHrmInfo = SessionManager::getSessionFollowedByHrm(
                    $currentUserId,
                    $sessionId
                );
                if (!empty($sessionHrmInfo)) {
                    $isHrmRelatedToSession = true;

                    break;
                }

                foreach ($session['courses'] as $course) {
                    $coachList = SessionManager::getCoachesByCourseSession(
                        $sessionId,
                        (int) $course['real_id']
                    );
                    if (!empty($coachList) && in_array($currentUserId, $coachList, true)) {
                        $isCourseCoach = true;

                        break 2;
                    }
                }
            }
        }

        $isCareTaker = $isHrmRelatedViaPost && $isHrmRelatedToSession;
        $isAllow = $isAdmin || $isCareTaker || $isHrmRelatedToSession || $isCourseCoach;
        $showPrivate = $isAdmin || $isCareTaker;

        return [
            'is_allow' => $isAllow,
            'show_private' => $showPrivate,
        ];
    }

    public static function getUsers(string $status, int $currentUserId, int $sessionId, int $start, int $limit): array
    {
        $sessions = [];
        $courses = [];
        $sessionsFull = [];

        switch ($status) {
            case COURSEMANAGER:
                $sessionsFull = SessionManager::getSessionsCoachedByUser($currentUserId);
                $sessions = array_column($sessionsFull, 'id');
                if (!empty($sessionId)) {
                    $sessions = [$sessionId];
                }

                $courseList = SessionManager::getCoursesListByCourseCoach($currentUserId);
                /** @var SessionRelCourseRelUser $courseItem */
                foreach ($courseList as $courseItem) {
                    $courses[] = $courseItem->getCourse()->getId();
                }

                break;
            case HRM:
                $sessionsFull = SessionManager::get_sessions_followed_by_hrm($currentUserId);
                $sessions = array_column($sessionsFull, 'id');

                if (!empty($sessionId)) {
                    $sessions = [$sessionId];
                }

                foreach ($sessions as $hrmSessionId) {
                    $sessionHrmInfo = SessionManager::getSessionFollowedByHrm(
                        $currentUserId,
                        (int) $hrmSessionId
                    );
                    if ($sessionHrmInfo && isset($sessionHrmInfo['course_list'])) {
                        $courses = array_merge($courses, array_column($sessionHrmInfo['course_list'], 'id'));
                    }
                }

                break;
        }

        $userList = SessionManager::getUsersByCourseAndSessionList(
            $sessions,
            $courses,
            STUDENT,
            null,
            null
        );

        return [
            'users' => $userList,
            'sessions' => $sessionsFull,
        ];
    }


    public static function normalizeLegacyTags(): void
    {
        $qb = Database::getManager()->getConnection()->createQueryBuilder();
        $qb
            ->update(self::TABLE_POST)
            ->set('tags', ':empty')
            ->where($qb->expr()->or(
                $qb->expr()->isNull('tags'),
                $qb->expr()->in('tags', ':legacy')
            ))
            ->setParameter('empty', 'a:0:{}')
            ->setParameter('legacy', ['', '0', 'b:0;'], ArrayParameterType::STRING)
            ->executeStatement()
        ;
    }

    public static function getPageSize(): int
    {
        return 20;
    }

}
