<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Component\Badge\OpenBadge2;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Framework\Container;

class SkillRelUserModel extends Model
{
    /**
     * @var string[]
     */
    public $columns = [
        'id',
        'user_id',
        'skill_id',
        'acquired_skill_at',
        'course_id',
        'session_id',
        'acquired_level',
        'validation_status',
        'argumentation',
        'argumentation_author_id',
        'status',
        'last_status_update_user_id',
    ];

    public function __construct()
    {
        $this->table = Database::get_main_table(TABLE_MAIN_SKILL_REL_USER);
    }

    /**
     * @param array $skill_list
     *
     * @return array
     */
    public function getUserBySkills($skill_list)
    {
        $users = [];
        if (!empty($skill_list)) {
            $users = Container::getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(sru.user) AS user_id')
                ->from(SkillRelUser::class, 'sru')
                ->where('sru.skill IN (:skillIds)')
                ->andWhere('sru.status = :status')
                ->setParameter('skillIds', array_map('intval', $skill_list))
                ->setParameter('status', SkillRelUser::STATUS_ACQUIRED)
                ->getQuery()
                ->getArrayResult()
            ;
        }

        return $users;
    }

    /**
     * Get the achieved skills for the user.
     *
     * @param int $userId
     * @param int $courseId  Optional. The course id
     * @param int $sessionId Optional. The session id
     *
     * @return array The skill list. Otherwise return false
     */
    public function getUserSkills($userId, $courseId = 0, $sessionId = 0)
    {
        if (empty($userId)) {
            return [];
        }

        $userId = (int) $userId;
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(sru.skill) AS skill_id')
            ->from(SkillRelUser::class, 'sru')
            ->where('sru.user = :userId')
            ->andWhere('sru.status = :status')
            ->setParameter('userId', $userId)
            ->setParameter('status', SkillRelUser::STATUS_ACQUIRED)
        ;

        if ($courseId > 0) {
            $qb->andWhere('sru.course = :courseId')->setParameter('courseId', $courseId);

            if ($sessionId > 0) {
                // Skill linked to a specific session
                $qb->andWhere('sru.session = :sessionId')->setParameter('sessionId', $sessionId);
            } else {
                // Course-level skill, no session → match NULL
                $qb->andWhere('sru.session IS NULL');
            }
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Get the URL for the issue.
     *
     * @return string
     */
    public static function getIssueUrl(SkillRelUser $skillIssue)
    {
        return api_get_path(WEB_PATH)."badge/{$skillIssue->getId()}";
    }

    /**
     * Get the URL for the All issues page.
     */
    public static function getIssueUrlAll(SkillRelUser $skillIssue): string
    {
        $router = Container::$container->get('router');

        return $router->generate(
            'badge_issued_all',
            [
                'skillId' => $skillIssue->getSkill()->getId(),
                'userId' => $skillIssue->getUser()->getId(),
            ]
        );
    }

    /**
     * Get the URL for the assertion.
     *
     * @return string
     */
    public static function getAssertionUrl(SkillRelUser $skillIssue)
    {
        return OpenBadge2::assertionUrl($skillIssue);
    }
}
