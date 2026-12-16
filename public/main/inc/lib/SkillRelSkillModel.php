<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelSkill;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;

class SkillRelSkillModel extends Model
{
    public $columns = ['skill_id', 'parent_id', 'relation_type', 'level'];
    public string $tableSkill;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->table = Database::get_main_table(TABLE_MAIN_SKILL_REL_SKILL);
        $this->tableSkill = Database::get_main_table(TABLE_MAIN_SKILL);
    }

    /**
     * Gets an element.
     *
     * @param int $id
     *
     * @return array
     */
    public function getSkillInfo($id)
    {
        $id = (int) $id;

        if (empty($id)) {
            return [];
        }

        $result = Database::select(
            '*',
            $this->table,
            ['where' => ['skill_id = ?' => $id]],
            'first'
        );

        return $result;
    }

    /**
     * @param int  $skillId
     * @param bool $add_child_info
     *
     * @return array
     */
    public function getSkillParents($skillId, $add_child_info = true)
    {
        $skillId = (int) $skillId;
        // The first relation row of the skill decides (a skill may have several parents).
        $skill = $this->getRelationRowsQueryBuilder()
            ->where('srs.skill = :skillId')
            ->orderBy('srs.id', 'ASC')
            ->setParameter('skillId', $skillId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()[0] ?? null;

        $parents = [];
        if (!empty($skill)) {
            if (null != $skill['parent_id']) {
                $parents = self::getSkillParents($skill['parent_id']);
            }
            if ($add_child_info) {
                $parents[] = $skill;
            }
        }

        return $parents;
    }

    /**
     * @param int $skillId
     *
     * @return array
     */
    public function getDirectParents($skillId)
    {
        $skillId = (int) $skillId;
        $skill = Database::getManager()->createQueryBuilder()
            ->select('IDENTITY(srs.parent) AS skill_id')
            ->from(SkillRelSkill::class, 'srs')
            ->where('srs.skill = :skillId')
            ->orderBy('srs.id', 'ASC')
            ->setParameter('skillId', $skillId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()[0] ?? null;
        $parents = [];
        if (!empty($skill)) {
            $parents[] = $skill;
        }

        return $parents;
    }

    /**
     * @param int  $skill_id
     * @param bool $load_user_data
     * @param bool $user_id
     *
     * @return array
     */
    public function getChildren(
        $skill_id,
        $load_user_data = false,
        $user_id = false,
        $order = ''
    ) {
        $skill_id = (int) $skill_id;
        // The skill table is joined on the id of the relation row (not on skill_id), as in the old query.
        $skills = $this->getRelationRowsQueryBuilder()
            ->innerJoin(Skill::class, 's', Join::WITH, 's.id = srs.id')
            ->where('srs.parent = :skillId')
            ->orderBy('s.title', 'ASC')
            ->addOrderBy('srs.id', 'ASC')
            ->setParameter('skillId', $skill_id)
            ->getQuery()
            ->getArrayResult();

        $skill_obj = new SkillModel();
        $skill_rel_user = new SkillRelUserModel();

        if ($load_user_data) {
            $passed_skills = $skill_rel_user->getUserSkills($user_id);
            $done_skills = [];
            foreach ($passed_skills as $done_skill) {
                $done_skills[] = $done_skill['skill_id'];
            }
        }

        if (!empty($skills)) {
            foreach ($skills as &$skill) {
                $skill['data'] = $skill_obj->get($skill['skill_id']);
                if (isset($skill['data']) && !empty($skill['data'])) {
                    if (!empty($done_skills)) {
                        $skill['data']['passed'] = 0;
                        if (in_array($skill['skill_id'], $done_skills)) {
                            $skill['data']['passed'] = 1;
                        }
                    }
                } else {
                    $skill = null;
                }
            }
        }

        return $skills;
    }

    /**
     * @param array $params
     *
     * @return bool
     */
    public function updateBySkill($params)
    {
        $result = Database::update(
            $this->table,
            $params,
            ['skill_id = ? ' => $params['skill_id']]
        );
        if ($result) {
            return true;
        }

        return false;
    }

    /**
     * @param int $skill_id
     * @param int $parent_id
     *
     * @return bool
     */
    public function relationExists($skill_id, $parent_id)
    {
        $result = $this->find(
            'all',
            [
                'where' => [
                    'skill_id = ? AND parent_id = ?' => [
                        $skill_id,
                        $parent_id,
                    ],
                ],
            ]
        );

        if (!empty($result)) {
            return true;
        }

        return false;
    }

    /**
     * Rows of skill_rel_skill with the keys of the table columns.
     */
    private function getRelationRowsQueryBuilder(): QueryBuilder
    {
        return Database::getManager()->createQueryBuilder()
            ->select(
                'srs.id AS id',
                'IDENTITY(srs.skill) AS skill_id',
                'IDENTITY(srs.parent) AS parent_id',
                'srs.relationType AS relation_type',
                'srs.level AS level'
            )
            ->from(SkillRelSkill::class, 'srs')
        ;
    }
}
