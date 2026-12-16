<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\SkillRelProfile;

class SkillRelProfileModel extends Model
{
    public $columns = ['id', 'skill_id', 'profile_id'];

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->table = Database::get_main_table(TABLE_MAIN_SKILL_REL_PROFILE);
        $this->tableProfile = Database::get_main_table(TABLE_MAIN_SKILL_PROFILE);
    }

    /**
     * @param int $profileId
     *
     * @return array
     */
    public function getSkillsByProfile($profileId)
    {
        $profileId = (int) $profileId;
        $skills = $this->get_all(['where' => ['profile_id = ? ' => $profileId]]);
        $return = [];
        if (!empty($skills)) {
            foreach ($skills as $skill_data) {
                $return[] = $skill_data['skill_id'];
            }
        }

        return $return;
    }

    /**
     * This function is for getting profile info from profile_id.
     *
     * @param int $profileId
     *
     * @return array
     */
    public function getProfileInfo($profileId)
    {
        $profileId = (int) $profileId;
        $profileData = Database::getManager()->createQueryBuilder()
            ->select(
                'pr.id AS id',
                'IDENTITY(rp.skill) AS skill_id',
                'IDENTITY(rp.profile) AS profile_id',
                'pr.title AS title',
                'pr.description AS description'
            )
            ->from(SkillRelProfile::class, 'rp')
            ->innerJoin('rp.profile', 'pr')
            ->where('rp.profile = :profileId')
            ->orderBy('rp.id', 'ASC')
            ->setParameter('profileId', $profileId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()[0] ?? false
        ;

        return $profileData;
    }
}
