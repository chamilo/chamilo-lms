<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Level;
use Chamilo\CoreBundle\Entity\Session as CoreSession;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelCourse;
use Chamilo\CoreBundle\Entity\SkillRelGradebook;
use Chamilo\CoreBundle\Entity\SkillRelItem;
use Chamilo\CoreBundle\Entity\SkillRelItemRelUser;
use Chamilo\CoreBundle\Entity\SkillRelSkill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\Badge\OpenBadgeExportPolicy;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CSurvey;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\ORMException;
use Fhaculty\Graph\Graph;
use Fhaculty\Graph\Vertex;

class SkillModel extends Model
{
    /**
     * @var string[]
     */
    public $columns = [
        'id',
        'title',
        'description',
        'acquirable',
        'access_url_id',
        'updated_at',
        'short_code',
        'icon',
        'criteria',
    ];
    public array $required = ['title'];

    public string $table_user;
    public string $table_skill_rel_gradebook;
    public string $table_skill_rel_user;
    public string $table_course;
    public string $table_skill_rel_skill;
    public string $table_gradebook;
    public string $sessionTable;

    /**
     * Array of colours by depth, for the coffee wheel. Each depth has 4 col.
     */
    /*var $colours = array(
      0 => array('#f9f0ab', '#ecc099', '#e098b0', '#ebe378'),
      1 => array('#d5dda1', '#4a5072', '#8dae43', '#72659d'),
      2 => array('#b28647', '#2e6093', '#393e64', '#1e8323'),
      3 => array('#9f6652', '#9f6652', '#9f6652', '#9f6652'),
      4 => array('#af643c', '#af643c', '#af643c', '#af643c'),
      5 => array('#72659d', '#72659d', '#72659d', '#72659d'),
      6 => array('#8a6e9e', '#8a6e9e', '#8a6e9e', '#8a6e9e'),
      7 => array('#92538c', '#92538c', '#92538c', '#92538c'),
      8 => array('#2e6093', '#2e6093', '#2e6093', '#2e6093'),
      9 => array('#3a5988', '#3a5988', '#3a5988', '#3a5988'),
     10 => array('#393e64', '#393e64', '#393e64', '#393e64'),
    );*/
    public function __construct()
    {
        $this->table = Database::get_main_table(TABLE_MAIN_SKILL);
        $this->table_user = Database::get_main_table(TABLE_MAIN_USER);
        $this->table_skill_rel_gradebook = Database::get_main_table(TABLE_MAIN_SKILL_REL_GRADEBOOK);
        $this->table_skill_rel_user = Database::get_main_table(TABLE_MAIN_SKILL_REL_USER);
        $this->table_course = Database::get_main_table(TABLE_MAIN_COURSE);
        $this->table_skill_rel_skill = Database::get_main_table(TABLE_MAIN_SKILL_REL_SKILL);
        $this->table_gradebook = Database::get_main_table(TABLE_MAIN_GRADEBOOK_CATEGORY);
        $this->sessionTable = Database::get_main_table(TABLE_MAIN_SESSION);
    }

    /**
     * Gets an element.
     *
     * @param int $id
     *
     * @return array|mixed
     */
    public function get($id)
    {
        $result = parent::get($id);
        if (empty($result)) {
            return [];
        }

        $skill = Database::getManager()->find(Skill::class, $id);

        // @todo fix badges icons
        // $path = api_get_path(WEB_UPLOAD_PATH).'badges/';
        $path = '';
        /*if (!empty($result['icon'])) {
         * $iconSmall = sprintf(
         * '%s-small.png',
         * sha1($result['name'])
         * );
         * $iconBig = sprintf(
         * '%s.png',
         * sha1($result['name'])
         * );
         * $iconMini = $path.$iconSmall;
         * $iconSmall = $path.$iconSmall;
         * $iconBig = $path.$iconBig;
         * } else {
         * $iconMini = Display::returnIconPath('badges-default.png', ICON_SIZE_MEDIUM);
         * $iconSmall = Display::returnIconPath('badges-default.png', ICON_SIZE_BIG);
         * $iconBig = Display::returnIconPath('badges-default.png', ICON_SIZE_HUGE);
         * }*/

        /*$result['icon_mini'] = $iconMini;
         * $result['icon_small'] = $iconSmall;
         * $result['icon_big'] = $iconBig;
         * $result['img_mini'] = Display::img($iconBig, $result['title'], ['width' => ICON_SIZE_MEDIUM]);
         * $result['img_big'] = Display::img($iconBig, $result['name']);
         * $result['img_small'] = Display::img($iconSmall, $result['name']);*/
        $result['title'] = $skill->getTitle();
        $result['short_code'] = $skill->getShortCode();

        return $result;
    }

    /**
     * @param array  $skills
     * @param string $imageSize     mini|small|big
     * @param bool   $addDivWrapper
     *
     * @return string
     */
    public function processSkillList($skills, $imageSize = '', $addDivWrapper = true)
    {
        if (empty($skills)) {
            return '';
        }

        if (empty($imageSize)) {
            $imageSize = 'img_small';
        } else {
            $imageSize = "img_$imageSize";
        }

        $html = '';
        if ($addDivWrapper) {
            $html = '<div class="scrollbar-inner badges-sidebar">';
        }
        $html .= '<ul class="list-unstyled list-badges">';
        foreach ($skills as $skill) {
            if (isset($skill['data'])) {
                $skill = $skill['data'];
            }

            $targetUrl = $skill['url'] ?? null;
            $badgeHtml = $skill[$imageSize] ?? '';
            $titleText = $skill['title'] ?? '';
            $html .= '<li class="thumbnail">';
            if (!empty($badgeHtml)) {
                if (!empty($targetUrl)) {
                    $badgeHtml = Display::url($badgeHtml, $targetUrl, ['target' => '_blank']);
                }
                $html .= $badgeHtml;
            }
            $titleInner = $titleText;
            if (!empty($targetUrl)) {
                $titleInner = Display::url($titleText, $targetUrl, ['target' => '_blank']);
            }
            $html .= '<div class="caption"><p class="text-center">'.$titleInner.'</p></div>';
            $html .= '</li>';
        }
        $html .= '</ul>';

        if ($addDivWrapper) {
            $html .= '</div>';
        }

        return $html;
    }

    /**
     * @param mixed  $skills
     * @param string $imageSize mini|small|big
     */
    public function processSkillListSimple(
        $skills,
        string $imageSize = 'mini',
        string $style = '',
        bool $showBadge = true,
        bool $showTitle = true,
        bool $showViewBadgeLink = true
    ): string {
        if (empty($skills)) {
            return '';
        }

        $imageParams = '';

        switch ($imageSize) {
            case 'mini':
                $imageParams = '?w='.ICON_SIZE_MEDIUM;

                break;

            case 'small':
                $imageParams = '?w='.ICON_SIZE_BIG;

                break;

            case 'big':
                $imageParams = '?w='.ICON_SIZE_HUGE;

                break;
        }

        $skillRepo = Container::getSkillRepository();
        $html = '';
        foreach ($skills as $skill) {
            if (isset($skill['data'])) {
                $skill = $skill['data'];
            }

            $targetUrl = $skill['url'] ?? null;
            $wrapperStyle = !empty($style) ? ' style="'.$style.'"' : '';
            $itemHtml = '<div class="skill-badge-wrapper"'.$wrapperStyle.'>';

            if ($showBadge) {
                $skillEntity = $skillRepo->find($skill['id']);
                if (null !== $skillEntity) {
                    $url = $this->getWebIconPath($skillEntity);

                    $badgeImage = Display::img(
                        $url.$imageParams,
                        $skillEntity->getTitle(),
                        null,
                        false
                    );
                    if (!empty($targetUrl)) {
                        $badgeImage = Display::url($badgeImage, $targetUrl, [
                            'target' => '_blank',
                            'style' => 'display:inline-block;width:auto;',
                        ]);
                    }

                    $itemHtml .= '<div class="item">'.$badgeImage.'</div>';
                }
            }

            // Title
            if ($showTitle) {
                $titleText = $skill['title'] ?? '';
                if (!empty($skill['short_code'])) {
                    $titleText = $skill['short_code'];
                }

                $titleInner = $titleText;

                // Link only the title text (not the whole card)
                if (!empty($targetUrl)) {
                    $titleInner = Display::url($titleText, $targetUrl, [
                        'target' => '_blank',
                        'class' => 'skill-badge-title-link',
                        'style' => 'display:inline-block;width:auto;',
                    ]);
                }

                $itemHtml .= '<div class="caption">'.$titleInner.'</div>';
            }

            if ($showViewBadgeLink && !empty($targetUrl)) {
                $viewLabel = get_lang('View badge');
                $itemHtml .= '<div class="skill-badge-action">'
                    .Display::url($viewLabel, $targetUrl, ['target' => '_blank'])
                    .'</div>';
            }

            $itemHtml .= '</div>';
            $html .= $itemHtml;
        }

        return $html;
    }

    /**
     * Append a query param string like "w=64" to a URL, preserving existing query strings.
     */
    private function appendQueryParam(string $url, string $param): string
    {
        if ('' === $param) {
            return $url;
        }

        $separator = (str_contains($url, '?')) ? '&' : '?';

        return $url.$separator.$param;
    }

    /**
     * @param int $id
     *
     * @return array
     */
    public function getSkillInfo($id)
    {
        $skillRelSkill = new SkillRelSkillModel();
        $skillInfo = $this->get($id);
        if (!empty($skillInfo)) {
            $skillInfo['extra'] = $skillRelSkill->getSkillInfo($id);
            $skillInfo['gradebooks'] = $this->getGradebooksBySkill($id);
        }

        return $skillInfo;
    }

    /**
     * @param array<int, int> $skill_list
     *
     * @return array<int, array>
     */
    public function getSkillsInfo(array $skill_list): array
    {
        $skillRepo = Container::getSkillRepository();
        $skill_list = array_map('intval', $skill_list);

        $skills = $skillRepo->findBy(['id' => $skill_list]);
        $skillsInfo = [];

        /** @var Skill $skill */
        foreach ($skills as $skill) {
            if (!$skill->getIcon()) {
                // continue;
            }

            $skillsInfo[] = [
                'id' => $skill->getId(),
                'title' => $skill->getTitle(),
                'description' => $skill->getDescription(),
                'acquirable' => $skill->isAcquirable(),
                'access_url_id' => $skill->getAccessUrlId(),
                'updated_at' => $skill->getUpdatedAt()->format('Y-m-d H:i:s'),
                'short_code' => $skill->getShortCode(),
                'icon' => $skill->getIcon(),
                'criteria' => $skill->getCriteria(),
                'status' => $skill->getStatus(),
                'asset_id' => (string) $skill->getAsset()?->getId(),
                'profile_id' => $skill->getLevelProfile()?->getId(),
                'icons_small' => sprintf('badges/%s-small.png', sha1($skill->getTitle())),
            ];
        }

        return $skillsInfo;
    }

    /**
     * @param bool $load_user_data
     * @param bool $user_id
     * @param int  $id
     * @param int  $parent_id
     *
     * @return array
     */
    public function getAllSkills(
        $load_user_data = false,
        $user_id = false,
        $id = null,
        $parent_id = null
    ) {
        $skillRepo = Container::getSkillRepository();
        $assetRepo = Container::getAssetRepository();

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                's.id AS id',
                's.title AS title',
                's.description AS description',
                's.acquirable AS acquirable',
                'IDENTITY(ss.parent) AS parent_id',
                'ss.relationType AS relation_type',
                's.icon AS icon',
                's.shortCode AS short_code',
                's.status AS status'
            )
            ->from(SkillRelSkill::class, 'ss')
            ->innerJoin('ss.skill', 's')
            ->orderBy('ss.id', 'ASC')
            ->addOrderBy('ss.parent', 'ASC')
        ;

        if (!empty($id)) {
            $qb->where('s.id = :skillId')->setParameter('skillId', (int) $id);
        }

        if (!empty($parent_id)) {
            $qb->andWhere('IDENTITY(ss.parent) = :parentId')->setParameter('parentId', (int) $parent_id);
        }

        $rows = $qb->getQuery()->getArrayResult();
        $skills = [];
        if (!empty($rows)) {
            foreach ($rows as $row) {
                $row['acquirable'] = (int) $row['acquirable'];
                $row['parent_id'] = null === $row['parent_id'] ? null : (int) $row['parent_id'];
                $skillId = (int) $row['id'];
                $skill = $skillRepo->find($skillId);

                $row['asset'] = '';
                if ($skill && $skill->getAsset()) {
                    $row['asset'] = $assetRepo->getAssetUrl($skill->getAsset());
                }

                if ($skill) {
                    $row['title'] = $skill->getTitle();
                }

                $row['short_code'] = isset($row['short_code']) ? trim((string) $row['short_code']) : '';

                $skillRelSkill = new SkillRelSkillModel();
                $parents = $skillRelSkill->getSkillParents($skillId);
                $row['level'] = count($parents) - 1;
                $row['gradebooks'] = $this->getGradebooksBySkill($skillId);

                $skills[$row['id']] = $row;
            }
        }

        // Load all children of the parent_id
        if (!empty($skills) && !empty($parent_id)) {
            foreach ($skills as $skill) {
                $children = $this->getAllSkills($load_user_data, $user_id, $id, $skill['id']);
                if (!empty($children)) {
                    // $skills = array_merge($skills, $children);
                    $skills += $children;
                }
            }
        }

        return $skills;
    }

    /**
     * @param int $skill_id
     *
     * @return array|resource
     */
    public function getGradebooksBySkill($skill_id)
    {
        $skill_id = (int) $skill_id;
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'g.id AS id',
                'IDENTITY(g.user) AS user_id',
                'IDENTITY(g.course) AS c_id',
                'IDENTITY(g.parent) AS parent_id',
                'IDENTITY(g.session) AS session_id',
                'IDENTITY(g.gradeModel) AS grade_model_id',
                'IDENTITY(g.document) AS document_id',
                'g.title AS title',
                'g.description AS description',
                'g.weight AS weight',
                'g.visible AS visible',
                'g.certifMinScore AS certif_min_score',
                'g.locked AS locked',
                'g.defaultLowestEvalExclude AS default_lowest_eval_exclude',
                'g.generateCertificates AS generate_certificates',
                'g.certificateValidityPeriod AS certificate_validity_period',
                'g.isRequirement AS is_requirement',
                'g.depends AS depends',
                'g.minimumToValidate AS minimum_to_validate',
                'g.gradeBooksToValidateInDependence AS gradebooks_to_validate_in_dependence',
                'g.allowSkillsBySubcategory AS allow_skills_by_subcategory',
                'g.calculationMode AS calculation_mode'
            )
            ->from(SkillRelGradebook::class, 'sg')
            ->innerJoin('sg.gradeBookCategory', 'g')
            ->where('IDENTITY(sg.skill) = :skillId')
            ->setParameter('skillId', $skill_id)
            ->getQuery()
            ->getArrayResult()
        ;

        // The raw table row held every column as a plain scalar: integers for ids and flags, a string for the mode.
        $intKeys = [
            'user_id', 'c_id', 'parent_id', 'session_id', 'grade_model_id', 'document_id', 'visible',
            'default_lowest_eval_exclude', 'generate_certificates', 'is_requirement',
        ];
        foreach ($rows as &$row) {
            foreach ($intKeys as $key) {
                $row[$key] = null === $row[$key] ? null : (int) $row[$key];
            }
            $row['calculation_mode'] = $row['calculation_mode']->value;
        }
        unset($row);

        return $rows;
    }

    /**
     * Get one level children.
     *
     * @param int  $skill_id
     * @param bool $load_user_data
     *
     * @return array
     */
    public function getChildren($skill_id, $load_user_data = false)
    {
        $skillRelSkill = new SkillRelSkillModel();
        if ($load_user_data) {
            $user_id = api_get_user_id();
            $skills = $skillRelSkill->getChildren($skill_id, true, $user_id);
        } else {
            $skills = $skillRelSkill->getChildren($skill_id);
        }

        return $skills;
    }

    /**
     * Get all children of the current node (recursive).
     *
     * @param int $skillId
     *
     * @return array
     */
    public function getAllChildren($skillId)
    {
        $skillRelSkill = new SkillRelSkillModel();
        $children = $skillRelSkill->getChildren($skillId);
        foreach ($children as $child) {
            $subChildren = $this->getAllChildren($child['id']);
        }

        if (!empty($subChildren)) {
            $children = array_merge($children, $subChildren);
        }

        return $children;
    }

    /**
     * Gets all parents from from the wanted skill.
     *
     * @param mixed $skillId
     */
    public function get_parents($skillId)
    {
        $skillRelSkill = new SkillRelSkillModel();
        $skills = $skillRelSkill->getSkillParents($skillId, true);
        foreach ($skills as &$skill) {
            $skill['data'] = $this->get($skill['skill_id']);
        }

        return $skills;
    }

    /**
     * All direct parents.
     *
     * @param int $skillId
     *
     * @return array
     */
    public function getDirectParents($skillId)
    {
        $skillRelSkill = new SkillRelSkillModel();
        $skills = $skillRelSkill->getDirectParents($skillId, true);
        if (!empty($skills)) {
            foreach ($skills as &$skill) {
                $skillData = $this->get($skill['skill_id']);
                if (empty($skillData)) {
                    continue;
                }
                $skill['data'] = $skillData;
                $skill_info2 = $skillRelSkill->getSkillInfo($skill['skill_id']);
                $parentId = isset($skill_info2['parent_id']) ?: 0;
                $skill['data']['parent_id'] = $parentId;
            }

            return $skills;
        }

        return [];
    }

    /**
     * Adds a new skill.
     *
     * @return bool|null
     */
    public function add(array $params)
    {
        if (empty($params['parent_id'])) {
            $params['parent_id'] = 1;
        }

        if (!is_array($params['parent_id'])) {
            $params['parent_id'] = [$params['parent_id']];
        }

        $skillRelSkill = new SkillRelSkillModel();

        // Saving name, description and acquisition behavior.
        $params['access_url_id'] = api_get_current_access_url_id();
        $params['icon'] = '';
        $params['acquirable'] = !empty($params['acquirable']) ? 1 : 0;

        $skill_id = $this->save($params);
        $em = Database::getManager();
        $repo = $em->getRepository(Skill::class);
        $repoGradebook = $em->getRepository(GradebookCategory::class);

        if ($skill_id) {
            $skill = $repo->find($skill_id);
            // Saving skill_rel_skill (parent_id, relation_type)
            foreach ($params['parent_id'] as $parent_id) {
                $relation_exists = $skillRelSkill->relationExists($skill_id, $parent_id);
                if (!$relation_exists) {
                    $skillRelSkill =
                        (new SkillRelSkill())
                            ->setSkill($skill)
                            ->setParent($repo->find($parent_id))
                            ->setLevel($params['level'] ?? 0)
                            ->setRelationType($params['relation_type'] ?? 0)
                    ;
                    $em->persist($skillRelSkill);
                    $em->flush();
                }
            }

            if ($skill->isAcquirable() && !empty($params['gradebook_id'])) {
                foreach ($params['gradebook_id'] as $gradebook_id) {
                    $skillRelGradebook = (new SkillRelGradebook())
                        ->setGradeBookCategory($repoGradebook->find($gradebook_id))
                        ->setSkill($skill)
                    ;
                    $em->persist($skillRelGradebook);
                    $em->flush();
                }
            }

            return $skill_id;
        }

        return null;
    }

    /**
     * @param int $userId
     * @param int $courseId
     * @param int $sessionId
     *
     * @return bool
     */
    public function addSkillToUser(
        $userId,
        GradebookCategory $category,
        $courseId,
        $sessionId
    ) {
        $skill_rel_user = new SkillRelUserModel();

        // Load subcategories
        if ($category->hasSubCategories()) {
            $subCategories = $category->getSubCategories();
            if (!empty($subCategories)) {
                foreach ($subCategories as $subCategory) {
                    $this->addSkillToUser($userId, $subCategory, $courseId, $sessionId);
                }
            }
        }

        $skills = $category->getSkills();
        if (!empty($skills)) {
            foreach ($skills as $skill) {
                $skillEntity = $skill->getSkill();
                if (!$skillEntity instanceof Skill || !$skillEntity->isAcquirable()) {
                    continue;
                }

                $skillId = $skillEntity->getId();
                $hasSkill = $this->userHasSkill(
                    $userId,
                    $skillId,
                    $courseId,
                    $sessionId
                );

                if (!$hasSkill) {
                    $params = [
                        'user_id' => $userId,
                        'skill_id' => $skillId,
                        'acquired_skill_at' => api_get_utc_datetime(),
                        'course_id' => (int) $courseId,
                        'session_id' => $sessionId ? (int) $sessionId : null,
                        'validation_status' => 1,
                        'argumentation' => '',
                        'argumentation_author_id' => $userId,
                    ];
                    $skill_rel_user->save($params);

                    $user = Database::getManager()->find(User::class, (int) $userId);

                    if ($user instanceof User) {
                        $this->notifySkillAssignedToUser($user, $skillEntity, (int) $userId);
                    }
                }
            }
        }

        return true;
    }

    /* Deletes a skill */
    public function delete($id): void
    {
        /*$params = array('skill_id' => $skill_id);
         * $skillRelSkill     = new SkillRelSkill();
         * $skills = $skillRelSkill->get_all(array('where'=>array('skill_id = ?' =>$skill_id)));
         * $skill_rel_profile     = new SkillRelProfile();
         * $skillRelGradebook = new SkillRelGradebook();
         * $skill_rel_user     = new SkillRelUser();
         * $this->delete($skill_id);
         * $skillRelGradebook->delete($params);*/
    }

    public function edit(array $params)
    {
        if (empty($params['parent_id'])) {
            $params['parent_id'] = 1;
        }

        $params['gradebook_id'] = $params['gradebook_id'] ?? [];
        $params['acquirable'] = !empty($params['acquirable']) ? 1 : 0;

        $skillRelSkill = new SkillRelSkillModel();
        $skillRelGradebook = new SkillRelGradebookModel();

        // Saving name, description
        $this->update($params);
        $skillId = $params['id'];

        if ($skillId) {
            // Saving skill_rel_skill (parent_id, relation_type)
            if (!is_array($params['parent_id'])) {
                $params['parent_id'] = [$params['parent_id']];
            }

            // Cannot change parent of root
            if (1 == $skillId) {
                $params['parent_id'] = [];
            }

            foreach ($params['parent_id'] as $parent_id) {
                $relation_exists = $skillRelSkill->relationExists($skillId, $parent_id);
                if (!$relation_exists) {
                    $attributes = [
                        'skill_id' => $skillId,
                        'parent_id' => $parent_id,
                        'relation_type' => $params['relation_type'] ?? 0,
                        // 'level'         => $params['level'],
                    ];
                    $skillRelSkill->updateBySkill($attributes);
                }
            }

            $skillRelGradebook->updateGradeBookListBySkill(
                $skillId,
                $params['gradebook_id'],
                1 === $params['acquirable']
            );

            return $skillId;
        }

        return null;
    }

    /**
     * Get user's skills.
     *
     * @throws Exception
     */
    public function getUserSkills(int $userId, ?bool $getSkillData = false, ?int $courseId = 0, ?int $sessionId = 0): array
    {
        $em = Database::getManager();
        $userId = (int) $userId;
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;

        $qb = $em->createQueryBuilder()
            ->select(
                'DISTINCT s.id AS id',
                'u.id AS issue',
                'u.acquiredSkillAt AS acquired_skill_at',
                'IDENTITY(u.course) AS course_id'
            )
            ->from(SkillRelUser::class, 'u')
            ->innerJoin('u.skill', 's')
            ->where('IDENTITY(u.user) = :userId')
            ->andWhere('u.status = :status')
            ->setParameter('userId', $userId)
            ->setParameter('status', SkillRelUser::STATUS_ACQUIRED)
        ;

        if (!empty($sessionId)) {
            $qb->andWhere('IDENTITY(u.session) = :sessionId')->setParameter('sessionId', $sessionId);
        }

        if (!empty($courseId)) {
            $qb->andWhere('IDENTITY(u.course) = :courseId')->setParameter('courseId', $courseId);
        }

        $skills = $qb->getQuery()->getArrayResult();
        foreach ($skills as &$skillRow) {
            // The raw table row held the date as a string and the course id as an integer.
            $skillRow['acquired_skill_at'] = $skillRow['acquired_skill_at']->format('Y-m-d H:i:s');
            $skillRow['course_id'] = null === $skillRow['course_id'] ? null : (int) $skillRow['course_id'];
        }
        unset($skillRow);
        $skillList = [];
        if (!empty($skills)) {
            foreach ($skills as $skill) {
                if ($getSkillData) {
                    $skillData = $this->get($skill['id']);
                    $skillData['url'] = api_get_path(WEB_PATH).'badge/'.$skill['id'].'/user/'.$userId;
                    $skillList[$skill['id']] = array_merge($skill, $skillData);
                } else {
                    $skillList[$skill['id']] = $skill['id'];
                }
            }
        }

        return $skillList;
    }

    /**
     * @param array $skills
     * @param int   $level
     *
     * @return string
     */
    public function processVertex(Vertex $vertex, $skills = [], $level = 0)
    {
        $isHierarchicalTable = ('true' === api_get_setting('skill.skills_hierarchical_view_in_user_tracking'));
        $subTable = '';
        if ($vertex->getVerticesEdgeTo()->count() > 0) {
            if ($isHierarchicalTable) {
                $subTable .= '<ul>';
            }

            foreach ($vertex->getVerticesEdgeTo() as $subVertex) {
                $data = $subVertex->getAttribute('graphviz.data');
                $passed = isset($skills[(int) $data['id']]);
                $transparency = '';
                if (false === $passed) {
                    $transparency = 'opacity: 0.4; filter: alpha(opacity=40);';
                }

                if ($isHierarchicalTable) {
                    $label = $this->processSkillListSimple([$data], 'mini', $transparency);
                    $subTable .= '<li>'.$label;
                    $subTable .= $this->processVertex($subVertex, $skills, $level + 1);
                    $subTable .= '</li>';
                } else {
                    $imageSize = 'mini';
                    if (2 == $level) {
                        $imageSize = 'small';
                    }

                    $showTitle = true;
                    if ($level > 2) {
                        $showTitle = false;
                    }

                    $label = $this->processSkillListSimple(
                        [$data],
                        $imageSize,
                        $transparency,
                        true,
                        $showTitle,
                        false
                    );

                    $children = $this->processVertex($subVertex, $skills, $level + 1);

                    $subTable .= '<div class="skill-user-tracking-item" style="display:inline-block; vertical-align:top; text-align:center; margin:0 10px 8px 0;">';
                    $subTable .= $label;

                    if (!empty($children)) {
                        $subTable .= '<div class="skill-user-tracking-children" style="margin-top:4px;">'.$children.'</div>';
                    }

                    $subTable .= '</div>';
                }
            }

            if ($isHierarchicalTable) {
                $subTable .= '</ul>';
            }
        }

        return $subTable;
    }

    public function getUserSkillsTable(int $userId, int $courseId = 0, int $sessionId = 0, bool $addTitle = true): array
    {
        $skills = $this->getUserSkills($userId, true, $courseId, $sessionId);
        $courseTempList = [];
        $tableRows = [];
        $skillParents = [];
        foreach ($skills as $resultData) {
            $parents = $this->get_parents($resultData['id']);
            foreach ($parents as $parentData) {
                $parentId = (int) $parentData['id'];
                $parentData['passed'] = isset($skills[$parentId]);

                if ($parentData['passed']) {
                    // Keep url if available
                    if (isset($skills[$parentId]['url'])) {
                        $parentData['data']['url'] = $skills[$parentId]['url'];
                    }
                    if (isset($skills[$parentId]['asset_id'])) {
                        $parentData['data']['asset_id'] = $skills[$parentId]['asset_id'];
                    }
                    if (isset($skills[$parentId]['title'])) {
                        $parentData['data']['title'] = $skills[$parentId]['title'];
                    }
                    if (isset($skills[$parentId]['short_code'])) {
                        $parentData['data']['short_code'] = $skills[$parentId]['short_code'];
                    }
                }
                $skillParents[$resultData['id']][$parentId] = $parentData;
            }
        }

        $assetRepo = Container::getAssetRepository();
        foreach ($skills as $resultData) {
            $courseId = $resultData['course_id'];
            if (!empty($courseId)) {
                if (isset($courseTempList[$courseId])) {
                    $courseInfo = $courseTempList[$courseId];
                } else {
                    $courseInfo = api_get_course_info_by_id($courseId);
                    $courseTempList[$courseId] = $courseInfo;
                }
            } else {
                $courseInfo = [];
            }

            $asset = null;
            if (!empty($resultData['asset_id'])) {
                $asset = $assetRepo->find($resultData['asset_id']);
            }

            $image = $asset ? $assetRepo->getAssetUrl($asset) : '/img/icons/32/badges-default.png';
            $badgeImage = Display::img(
                $image,
                $resultData['title'],
                ['width' => '40'],
                false
            );
            $tableRow = [
                'skill_id' => $resultData['id'],
                'asset_id' => $resultData['asset_id'],
                'skill_badge' => $badgeImage,
                'skill_title' => $resultData['title'],
                'short_code' => $resultData['short_code'],
                'skill_url' => $resultData['url'],
                'achieved_at' => api_get_local_time($resultData['acquired_skill_at']),
                'course_image' => '',
                'course_name' => '',
            ];

            if (!empty($courseInfo)) {
                $tableRow['course_image'] = $courseInfo['course_image'];
                $tableRow['course_name'] = $courseInfo['title'];
            }
            $tableRows[] = $tableRow;
        }

        $isHierarchicalTable = ('true' === api_get_setting('skill.skills_hierarchical_view_in_user_tracking'));
        $allowLevels = api_get_setting('skill.skill_levels_names', true);

        $tableResult = '<div id="skillList" class="text-start">';
        if ($isHierarchicalTable) {
            $tableResult = '<div class="table-responsive">';
        }

        if ($addTitle) {
            $tableResult .= Display::page_subheader(get_lang('Achieved skills'));
            $wrapperClass = $isHierarchicalTable ? 'skills-badges skills-badges--tree' : 'skill-user-tracking';
            $tableResult .= '<div class="'.$wrapperClass.'">';
        }

        if (!empty($skillParents)) {
            if (empty($allowLevels)) {
                $tableResult .= $this->processSkillListSimple($skills);
            } else {
                $graph = new Graph();
                $graph->setAttribute('graphviz.graph.rankdir', 'LR');
                foreach ($skillParents as $parentList) {
                    $old = null;
                    foreach ($parentList as $parent) {
                        if ($graph->hasVertex($parent['id'])) {
                            $current = $graph->getVertex($parent['id']);
                        } else {
                            $current = $graph->createVertex($parent['id']);
                            $current->setAttribute('graphviz.data', $parent['data']);
                        }

                        if (!empty($old)) {
                            if ($graph->hasVertex($old['id'])) {
                                $nextVertex = $graph->getVertex($old['id']);
                            } else {
                                $nextVertex = $graph->createVertex($old['id']);
                                $nextVertex->setAttribute('graphviz.data', $old['data']);
                            }

                            if (!$nextVertex->hasEdgeTo($current)) {
                                $nextVertex->createEdgeTo($current);
                            }
                        }
                        $old = $parent;
                    }
                }

                if ($isHierarchicalTable) {
                    $table = '<table class ="table table-bordered">';
                    // Getting "root" vertex
                    $root = $graph->getVertex(1);
                    $table .= '<tr>';

                    /** @var Vertex $vertex */
                    foreach ($root->getVerticesEdgeTo() as $vertex) {
                        $data = $vertex->getAttribute('graphviz.data');

                        $passed = isset($skills[(int) $data['id']]);
                        $transparency = '';
                        if (false === $passed) {
                            // @todo use a css class
                            $transparency = 'opacity: 0.4; filter: alpha(opacity=40);';
                        }

                        $label = $this->processSkillListSimple([$data], 'mini', $transparency);

                        $table .= '<td>';
                        $table .= '<div class="skills_chart"><ul><li>'.$label;
                        $table .= $this->processVertex($vertex, $skills);
                        $table .= '</li></ul></div>';
                        $table .= '</td>';
                    }
                    $table .= '</tr></table>';
                } else {
                    // Getting "root" vertex
                    $root = $graph->getVertex(1);
                    $table = '';

                    /** @var Vertex $vertex */
                    foreach ($root->getVerticesEdgeTo() as $vertex) {
                        $data = $vertex->getAttribute('graphviz.data');

                        $label = htmlspecialchars((string) ($data['title'] ?? ''), \ENT_QUOTES, 'UTF-8');
                        $skillTable = $this->processVertex($vertex, $skills, 2);

                        $table .= '<div class="skill-user-tracking-category" style="clear:both; margin-bottom:8px;">';
                        $table .= '<h3 style="clear:both; margin:8px 0 4px;">'.$label.'</h3>';

                        if (!empty($skillTable)) {
                            $table .= '<div class="skill-user-tracking-category-items">'.$skillTable.'</div>';
                        }

                        $table .= '</div>';
                    }
                }

                $tableResult .= $table;
            }
        } else {
            $tableResult .= get_lang('Without achieved skills');
        }

        if ($addTitle) {
            $tableResult .= '</div>';
        }
        $tableResult .= '</div>';

        return [
            'skills' => $tableRows,
            'table' => $tableResult,
        ];
    }

    /**
     * @param int  $user_id
     * @param int  $skill_id
     * @param bool $return_flat_array
     * @param bool $add_root
     *
     * @return array|null
     */
    public function getSkillsTree(
        $user_id = null,
        $skill_id = null,
        $return_flat_array = false,
        $add_root = false
    ) {
        if (1 == $skill_id) {
            $skill_id = 0;
        }
        if (isset($user_id) && !empty($user_id)) {
            $skills = $this->getAllSkills(true, $user_id, null, $skill_id);
        } else {
            $skills = $this->getAllSkills(false, false, null, $skill_id);
        }

        $original_skill = $this->list = $skills;

        // Show 1 item
        if (!empty($skill_id)) {
            if ($add_root) {
                if (!empty($skill_id)) {
                    // Default root node
                    $skills[1] = [
                        'id' => '1',
                        'title' => get_lang('Root'),
                        'parent_id' => 0,
                        'status' => 1,
                    ];
                    $skillInfo = $this->getSkillInfo($skill_id);

                    // 2nd node
                    $skills[$skill_id] = $skillInfo;
                    // Uncomment code below to hide the searched skill
                    $skills[$skill_id]['data']['parent_id'] = $skillInfo['extra']['parent_id'];
                    $skills[$skill_id]['parent_id'] = 1;
                }
            }
        }

        $refs = [];
        $skills_tree = null;

        // Create references for all nodes
        $flat_array = [];
        $family = [];
        if (!empty($skills)) {
            foreach ($skills as &$skill) {
                if (0 == $skill['parent_id']) {
                    $skill['parent_id'] = '-1';
                }

                // because except main keys (id, title, children) others keys
                // are not saved while in the space tree
                $skill['data'] = ['parent_id' => $skill['parent_id']];

                // If a short code was defined, send the short code to replace
                // skill title (to shorten the text in the wheel)
                if (!empty($skill['short_code'])
                    && 'false' === api_get_setting('show_full_skill_name_on_skill_wheel')
                ) {
                    $skill['data']['short_code'] = $skill['short_code'];
                }

                $skill['data']['title'] = $skill['title'];
                $skill['data']['status'] = $skill['status'];

                // In order to paint all members of a family with the same color
                if (empty($skill_id)) {
                    if (1 == $skill['parent_id']) {
                        $family[$skill['id']] = $this->getAllChildren($skill['id']);
                    }
                } else {
                    if ($skill['parent_id'] == $skill_id) {
                        $family[$skill['id']] = $this->getAllChildren($skill['id']);
                    }
                    /*if ($skill_id == $skill['id']) {
                        $skill['parent_id'] = 1;
                    }*/
                }

                if (!isset($skill['data']['real_parent_id'])) {
                    $skill['data']['real_parent_id'] = $skill['parent_id'];
                }

                // User achieved the skill (depends in the gradebook with certification)
                $skill['data']['achieved'] = false;
                if ($user_id) {
                    $skill['data']['achieved'] = $this->userHasSkill(
                        $user_id,
                        $skill['id']
                    );
                }

                // Check if the skill has related gradebooks
                $skill['data']['skill_has_gradebook'] = false;
                if (!empty($skill['gradebooks'])) {
                    $skill['data']['skill_has_gradebook'] = true;
                }
                $refs[$skill['id']] = &$skill;
                $flat_array[$skill['id']] = &$skill;
            }

            // Checking family value

            $family_id = 1;
            $new_family_array = [];
            foreach ($family as $main_family_id => $family_items) {
                if (!empty($family_items)) {
                    foreach ($family_items as $item) {
                        $new_family_array[$item['id']] = $family_id;
                    }
                }
                $new_family_array[$main_family_id] = $family_id;
                $family_id++;
            }

            if (empty($original_skill)) {
                $refs[1]['children'][0] = $skills[1];
                $skills[$skill_id]['data']['family_id'] = 1;
                $refs[1]['children'][0]['children'][0] = $skills[$skill_id];
                $flat_array[$skill_id] = $skills[$skill_id];
            } else {
                // Moving node to the children index of their parents
                foreach ($skills as $my_skill_id => &$skill) {
                    if (isset($new_family_array[$skill['id']])) {
                        $skill['data']['family_id'] = $new_family_array[$skill['id']];
                    }
                    $refs[$skill['parent_id']]['children'][] = &$skill;
                    $flat_array[$my_skill_id] = $skill;
                }
            }

            $skills_tree = [
                'title' => get_lang('Absolute skill'),
                'id' => 1,
                'children' => $refs[1]['children'],
                'data' => [],
            ];
        }

        if ($return_flat_array) {
            return $flat_array;
        }
        unset($skills);

        return $skills_tree;
    }

    /**
     * Get skills tree as a simplified JSON structure.
     *
     * @param int user id
     * @param int skill id
     * @param bool return a flat array or not
     * @param int depth of the skills
     * @param null|mixed $user_id
     * @param null|mixed $skill_id
     * @param mixed      $return_flat_array
     * @param mixed      $main_depth
     *
     * @return string json
     */
    public function getSkillsTreeToJson(
        $user_id = null,
        $skill_id = null,
        $return_flat_array = false,
        $main_depth = 2
    ) {
        $tree = $this->getSkillsTree(
            $user_id,
            $skill_id,
            $return_flat_array,
            true
        );
        $simple_tree = [];
        if (!empty($tree['children'])) {
            foreach ($tree['children'] as $element) {
                $children = [];
                if (isset($element['children'])) {
                    $children = $this->getSkillToJson($element['children'], 1, $main_depth);
                }
                $simple_tree[] = [
                    'title' => $element['title'],
                    'children' => $children,
                ];
            }
        }

        return json_encode($simple_tree);
    }

    /**
     * Get JSON element.
     *
     * @param array $subtree
     * @param int   $depth
     * @param int   $max_depth
     *
     * @return array|null
     */
    public function getSkillToJson($subtree, $depth = 1, $max_depth = 2)
    {
        $simple_sub_tree = [];
        if (!is_array($subtree)) {
            return null;
        }

        // Stop early to avoid traversing the whole tree when a small depth is requested.
        if ($depth > $max_depth) {
            return $simple_sub_tree;
        }

        $counter = 1;
        foreach ($subtree as $elem) {
            $tmp = [];
            $tmp['title'] = $elem['title'];
            $tmp['id'] = $elem['id'];
            $tmp['isSearched'] = self::isSearched($elem['id']);

            // Only go deeper when we are still below the requested depth.
            if ($depth < $max_depth && isset($elem['children']) && is_array($elem['children'])) {
                $tmp['children'] = $this->getSkillToJson(
                    $elem['children'],
                    $depth + 1,
                    $max_depth
                );
            } else {
                $tmp['children'] = [];
            }

            $tmp['depth'] = $depth;
            $tmp['counter'] = $counter;
            $counter++;

            if (isset($elem['data']) && is_array($elem['data'])) {
                foreach ($elem['data'] as $key => $item) {
                    $tmp[$key] = $item;
                }
            }

            $simple_sub_tree[] = $tmp;
        }

        return $simple_sub_tree;
    }

    /**
     * @param int $user_id
     *
     * @return bool
     */
    public function getUserSkillRanking($user_id)
    {
        $user_id = (int) $user_id;

        return (int) Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(su.id)')
            ->from(SkillRelUser::class, 'su')
            ->innerJoin('su.skill', 's')
            ->where('IDENTITY(su.user) = :userId')
            ->andWhere('su.status = :status')
            ->setParameter('userId', $user_id)
            ->setParameter('status', SkillRelUser::STATUS_ACQUIRED)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * @param int $skillId
     *
     * @return array
     */
    public function getCoursesBySkill($skillId)
    {
        $skillId = (int) $skillId;

        return Container::getEntityManager()->createQueryBuilder()
            ->select('c.title AS title', 'c.code AS code')
            ->from(SkillRelGradebook::class, 'sg')
            ->innerJoin('sg.gradeBookCategory', 'g')
            ->innerJoin('g.course', 'c')
            ->where('IDENTITY(sg.skill) = :skillId')
            ->andWhere('(g.session IS NULL OR IDENTITY(g.session) = 0)')
            ->setParameter('skillId', $skillId)
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * Check if the user has the skill.
     *
     * @param int $userId    The user id
     * @param int $skillId   The skill id
     * @param int $courseId  Optional. The course id
     * @param int $sessionId Optional. The session id
     *
     * @return bool Whether the user has the skill return true. Otherwise return false
     */
    public function userHasSkill($userId, $skillId, $courseId = 0, $sessionId = 0)
    {
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;

        $whereConditions = [
            'user_id = ? ' => (int) $userId,
            'AND skill_id = ? ' => (int) $skillId,
            'AND status = ? ' => SkillRelUser::STATUS_ACQUIRED,
        ];

        if ($courseId > 0) {
            $whereConditions['AND course_id = ? '] = $courseId;
            if ($sessionId > 0) {
                $whereConditions['AND session_id = ? '] = $sessionId ?: null;
            } else {
                $whereConditions['AND session_id IS NULL'] = null;
            }
        }

        $result = Database::select(
            'COUNT(1) AS qty',
            $this->table_skill_rel_user,
            [
                'where' => $whereConditions,
            ],
            'first'
        );

        if (false != $result) {
            if ($result['qty'] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a skill is searched.
     *
     * @param int $id The skill id
     *
     * @return bool Whether el skill is searched return true. Otherwise return false
     */
    public static function isSearched($id)
    {
        $id = (int) $id;

        if (empty($id)) {
            return false;
        }

        $skillRelProfileTable = Database::get_main_table(TABLE_MAIN_SKILL_REL_PROFILE);

        $result = Database::select(
            'COUNT( DISTINCT skill_id) AS qty',
            $skillRelProfileTable,
            [
                'where' => [
                    'skill_id = ?' => $id,
                ],
            ],
            'first'
        );

        if (empty($result)) {
            return false;
        }

        if ($result['qty'] > 0) {
            return true;
        }

        return false;
    }

    /**
     * Get the achieved skills by course.
     *
     * @param int $courseId The course id
     *
     * @return array The skills list
     */
    public function listAchievedByCourse($courseId)
    {
        $courseId = (int) $courseId;

        if (0 == $courseId) {
            return [];
        }

        $em = Database::getManager();

        $list = [];

        $rows = $em->createQueryBuilder()
            ->select(
                'c.id AS c_id',
                'c.title AS c_name',
                'c.directory AS c_directory',
                'u.id AS user_id',
                'u.lastname AS lastname',
                'u.firstname AS firstname',
                'u.username AS username',
                'skill.id AS skill_id',
                'sru.acquiredSkillAt AS acquired_skill_at'
            )
            ->from(SkillRelUser::class, 'sru')
            ->innerJoin('sru.course', 'c')
            ->innerJoin('sru.user', 'u')
            ->innerJoin('sru.skill', 'skill')
            ->where('c.id = :courseId')
            ->andWhere('sru.status = :status')
            ->setParameter('courseId', $courseId)
            ->setParameter('status', SkillRelUser::STATUS_ACQUIRED)
            ->getQuery()
            ->getArrayResult()
        ;

        foreach ($rows as $row) {
            // The raw table row held the date as a string.
            $row['acquired_skill_at'] = $row['acquired_skill_at']->format('Y-m-d H:i:s');
            $skill = $em->find(Skill::class, $row['skill_id']);
            $row['skill_title'] = $skill->getTitle();
            $list[] = $row;
        }

        return $list;
    }

    /**
     * Get the users list who achieved a skill.
     *
     * @param int $skillId The skill id
     *
     * @return array The users list
     */
    public function listUsersWhoAchieved($skillId)
    {
        $skillId = (int) $skillId;

        if (0 == $skillId) {
            return [];
        }

        $em = Database::getManager();

        $list = [];
        $rows = $em->createQueryBuilder()
            ->select(
                'c.id AS c_id',
                'c.title AS c_name',
                'c.directory AS c_directory',
                'u.id AS user_id',
                'u.lastname AS lastname',
                'u.firstname AS firstname',
                'u.username AS username',
                'skill.id AS skill_id',
                'sru.acquiredSkillAt AS acquired_skill_at'
            )
            ->from(SkillRelUser::class, 'sru')
            ->innerJoin('sru.course', 'c')
            ->innerJoin('sru.user', 'u')
            ->innerJoin('sru.skill', 'skill')
            ->where('skill.id = :skillId')
            ->andWhere('sru.status = :status')
            ->setParameter('skillId', $skillId)
            ->setParameter('status', SkillRelUser::STATUS_ACQUIRED)
            ->getQuery()
            ->getArrayResult()
        ;

        foreach ($rows as $row) {
            // The raw table row held the date as a string.
            $row['acquired_skill_at'] = $row['acquired_skill_at']->format('Y-m-d H:i:s');
            $skill = $em->find(Skill::class, $row['skill_id']);
            $row['skill_title'] = $skill->getTitle();
            $list[] = $row;
        }

        return $list;
    }

    /**
     * Skills a user has acquired, with the course they were acquired in (null when acquired outside any course),
     * oldest relation first.
     *
     * @return array<int, array{skill_id: int, skill_title: string, acquired_skill_at: string, title: ?string, course_id: ?int}>
     */
    public function listAcquiredByUser(int $userId): array
    {
        $rows = Database::getManager()->createQueryBuilder()
            ->select(
                'skill.id AS skill_id',
                'skill.title AS skill_title',
                'sru.acquiredSkillAt AS acquired_skill_at',
                'c.title AS title',
                'c.id AS course_id'
            )
            ->from(SkillRelUser::class, 'sru')
            ->innerJoin('sru.skill', 'skill')
            ->leftJoin('sru.course', 'c')
            ->where('IDENTITY(sru.user) = :userId')
            ->andWhere('sru.status = :status')
            ->orderBy('sru.id', 'ASC')
            ->setParameter('userId', $userId)
            ->setParameter('status', SkillRelUser::STATUS_ACQUIRED)
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(
            static fn (array $row): array => [
                'skill_id' => (int) $row['skill_id'],
                'skill_title' => (string) $row['skill_title'],
                'acquired_skill_at' => $row['acquired_skill_at']->format('Y-m-d H:i:s'),
                'title' => null === $row['title'] ? null : (string) $row['title'],
                'course_id' => null === $row['course_id'] ? null : (int) $row['course_id'],
            ],
            $rows
        );
    }

    /**
     * Get the session list where the user can achieve a skill.
     *
     * @param int $skillId The skill id
     *
     * @return array
     */
    public function getSessionsBySkill($skillId)
    {
        $skillId = (int) $skillId;

        return Container::getEntityManager()->createQueryBuilder()
            ->select('s.id AS id', 's.title AS title')
            ->from(SkillRelGradebook::class, 'sg')
            ->innerJoin('sg.gradeBookCategory', 'g')
            ->innerJoin('g.session', 's')
            ->where('IDENTITY(sg.skill) = :skillId')
            ->andWhere('s.id > 0')
            ->setParameter('skillId', $skillId)
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * Check if the $fromUser can comment the $toUser skill issue.
     *
     * @param User $fromUser
     * @param User $toUser
     *
     * @return bool
     */
    public static function userCanAddFeedbackToUser($fromUser, $toUser)
    {
        if (api_is_platform_admin()) {
            return true;
        }

        $fromUserStatus = $fromUser->getStatus();

        switch ($fromUserStatus) {
            case SESSIONADMIN:
                if ('true' === api_get_setting('allow_session_admins_to_manage_all_sessions')) {
                    if ($toUser->getCreatorId() === $fromUser->getId()) {
                        return true;
                    }
                }

                $sessionAdmins = Container::getUserRepository()->getSessionAdmins($toUser);

                foreach ($sessionAdmins as $sessionAdmin) {
                    if ($sessionAdmin->getId() !== $fromUser->getId()) {
                        continue;
                    }

                    return true;
                }

                break;

            case STUDENT_BOSS:
                $studentBosses = $toUser->getFriendsByRelationType(UserRelUser::USER_RELATION_TYPE_BOSS);
                // $studentBosses = $userRepo->getStudentBosses($toUser);
                foreach ($studentBosses as $studentBoss) {
                    if ($studentBoss->getFriend()->getId() !== $fromUser->getId()) {
                        continue;
                    }

                    return true;
                }

                break;

            case DRH:
                return UserManager::is_user_followed_by_hrm(
                    $toUser->getId(),
                    $fromUser->getId()
                );
        }

        return false;
    }

    /**
     * If $studentId is set then check if current user has the right to see
     * the page.
     *
     * @param int  $studentId check if current user has access to see $studentId
     * @param bool $blockPage raise a api_not_allowed()
     *
     * @return bool
     */
    public static function isAllowed($studentId = 0, $blockPage = true)
    {
        $allowHR = 'true' === api_get_setting('allow_hr_skills_management');

        if (self::isToolAvailable()) {
            if (api_is_platform_admin(false, $allowHR)) {
                return true;
            }

            if (!empty($studentId)) {
                $currentUserId = api_get_user_id();
                if ((int) $currentUserId === (int) $studentId) {
                    return true;
                }

                $haveAccess = self::hasAccessToUserSkill(
                    $currentUserId,
                    $studentId
                );

                if ($haveAccess) {
                    return true;
                }
            }
        }

        if ($blockPage) {
            api_not_allowed(true);
        }

        return false;
    }

    /**
     * @return bool
     */
    public static function isToolAvailable()
    {
        $allowTool = api_get_setting('allow_skills_tool');

        if ('true' === $allowTool) {
            return true;
        }

        return false;
    }

    /**
     * @param int $currentUserId
     * @param int $studentId
     *
     * @return bool
     */
    public static function hasAccessToUserSkill($currentUserId, $studentId)
    {
        if (self::isToolAvailable()) {
            if (api_is_platform_admin()) {
                return true;
            }

            $currentUserId = (int) $currentUserId;
            $studentId = (int) $studentId;

            if ($currentUserId === $studentId) {
                return true;
            }

            if (api_is_student_boss()) {
                $isBoss = UserManager::userIsBossOfStudent($currentUserId, $studentId);
                if ($isBoss) {
                    return true;
                }
            }

            $allow = ('true' === api_get_setting('skill.allow_private_skills'));
            if (true === $allow) {
                if (api_is_teacher()) {
                    return UserManager::isTeacherOfStudent(
                        $currentUserId,
                        $studentId
                    );
                }

                if (api_is_hrm()) {
                    return UserManager::is_user_followed_by_hrm(
                        $studentId,
                        $currentUserId
                    );
                }
            }
        }

        return false;
    }

    /**
     * Get skills.
     *
     * @param int $userId
     * @param int level
     * @param mixed $level
     *
     * @return array
     */
    public function getStudentSkills($userId, $level = 0)
    {
        $achievedSkills = api_get_user_entity($userId)->getAchievedSkills();
        $skills = [];

        foreach ($achievedSkills as $achievedSkill) {
            if (!$achievedSkill->isAcquired()) {
                continue;
            }

            $skill = $achievedSkill->getSkill();

            if (empty($level)) {
                $skills[] = [
                    'title' => $skill->getTitle(),
                    'acquired_skill_at' => $achievedSkill->getAcquiredSkillAt()->format('Y-m-d H:i:s'),
                ];
            } else {
                $parents = self::get_parents($skill->getId());
                // +2 because it takes into account the root
                if (count($parents) == $level + 1) {
                    $skills[] = [
                        'title' => $skill->getTitle(),
                        'acquired_skill_at' => $achievedSkill->getAcquiredSkillAt()->format('Y-m-d H:i:s'),
                    ];
                }
            }
        }

        return $skills;
    }

    /**
     * Collect all descendant skill IDs for a given skill using the flat
     * skills list returned by getAllSkills() (each entry has a parent_id key).
     *
     * @return int[]
     */
    private function getDescendantIds(int $skillId, array $allSkills): array
    {
        $descendants = [];
        foreach ($allSkills as $skill) {
            if ((int) $skill['parent_id'] === $skillId) {
                $childId = (int) $skill['id'];
                $descendants[] = $childId;
                $descendants = array_merge($descendants, $this->getDescendantIds($childId, $allSkills));
            }
        }

        return $descendants;
    }

    /**
     * @param array $skillInfo
     *
     * @return array
     */
    public function setForm(FormValidator &$form, $skillInfo = [])
    {
        $allSkills = $this->getAllSkills();
        $objGradebook = new Gradebook();

        // Collect the current skill and all its descendants so they cannot
        // be selected as parent (which would create a cycle).
        $excludeIds = [];
        if (!empty($skillInfo['id'])) {
            $excludeIds = $this->getDescendantIds((int) $skillInfo['id'], $allSkills);
            $excludeIds[] = (int) $skillInfo['id'];
        }

        $skillList = [0 => get_lang('None')];

        foreach ($allSkills as $skill) {
            if (in_array((int) $skill['id'], $excludeIds, true)) {
                continue;
            }

            $skillList[$skill['id']] = $skill['title'];
        }

        $allGradeBooks = $objGradebook->find('all');

        // Resolve course names in one query so categories with identical titles remain distinguishable.
        $courseIds = [];
        foreach ($allGradeBooks as $gradebook) {
            $courseId = (int) ($gradebook['c_id'] ?? 0);
            if ($courseId > 0) {
                $courseIds[$courseId] = $courseId;
            }
        }

        $courseTitles = [];
        if (!empty($courseIds)) {
            $courses = Database::getManager()
                ->getRepository(Course::class)
                ->findBy(['id' => array_values($courseIds)])
            ;
            foreach ($courses as $course) {
                $courseTitles[(int) $course->getId()] = $course->getTitle();
            }
        }

        $gradeBookList = [];
        foreach ($allGradeBooks as $gradebook) {
            $gradebookId = (int) $gradebook['id'];
            $courseId = (int) ($gradebook['c_id'] ?? 0);
            $courseTitle = $courseTitles[$courseId] ?? '';
            $categoryTitle = trim((string) ($gradebook['title'] ?? ''));
            if ('' === $categoryTitle) {
                $categoryTitle = (string) $gradebookId;
            }

            $gradeBookList[$gradebookId] = ('' !== $courseTitle ? $courseTitle.' — ' : '')
                .$categoryTitle.' (#'.$gradebookId.')';
        }
        natcasesort($gradeBookList);

        $translateUrl = api_get_path(WEB_CODE_PATH).'skills/skill_translate.php?';
        $translateNameButton = '';
        $translateCodeButton = '';
        $skillId = null;
        if (!empty($skillInfo)) {
            $skillId = $skillInfo['id'];
            $translateNameUrl = $translateUrl.http_build_query(['skill' => $skillId, 'action' => 'name']);
            $translateCodeUrl = $translateUrl.http_build_query(['skill' => $skillId, 'action' => 'code']);
            $translateNameButton = Display::toolbarButton(
                get_lang('Translate this term'),
                $translateNameUrl,
                'language',
                'link'
            );
            $translateCodeButton = Display::toolbarButton(
                get_lang('Translate this term'),
                $translateCodeUrl,
                'language',
                'link'
            );
        }

        $form->addText('title', [get_lang('Name'), $translateNameButton], true, ['id' => 'title']);
        $form->addText('short_code', [get_lang('Short code'), $translateCodeButton], false, ['id' => 'short_code']);

        // Cannot change parent of root
        if (1 != $skillId) {
            $form->addSelect('parent_id', get_lang('Parent'), $skillList, ['id' => 'parent_id']);
        }

        $form->addSelect(
            'gradebook_id',
            get_lang('Assessments'),
            $gradeBookList,
            [
                'id' => 'gradebook_id',
                'multiple' => 'multiple',
                'class' => 'w-full',
                'data-placeholder' => get_lang('Please select an option'),
                'size' => 10,
            ]
        );
        $form->addTextarea('description', get_lang('Description'), ['id' => 'description', 'rows' => 7]);
        $form->addCheckBox('acquirable', get_lang('Acquirable'), get_lang('Yes'));
        $form->addTextarea('criteria', get_lang('Criteria to earn the badge'), ['id' => 'criteria', 'rows' => 7]);

        // EXTRA FIELDS
        $extraField = new ExtraField('skill');
        $returnParams = $extraField->addElements($form, $skillId);

        // Both legacy skill forms already render this code on document ready.
        $returnParams['jquery_ready_content'] = ($returnParams['jquery_ready_content'] ?? '').'
            var $gradebookSelect = $("#gradebook_id");
            if ($gradebookSelect.length && $.fn.select2 && !$gradebookSelect.data("select2")) {
                $gradebookSelect.select2({
                    width: "100%",
                    closeOnSelect: false,
                    placeholder: $gradebookSelect.attr("data-placeholder")
                });
            }
        ';

        if (empty($skillInfo)) {
            $form->addButtonCreate(get_lang('Add'));
        } else {
            $form->addButtonUpdate(get_lang('Update'));
            $form->addHidden('id', $skillInfo['id']);
        }

        return $returnParams;
    }

    /**
     * @return string
     */
    public function getToolBar()
    {
        $toolbar = Display::url(
            Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Manage skills')),
            api_get_path(WEB_CODE_PATH).'skills/skill_list.php'
        );

        return Display::toolbarAction('skills_toolbar', [$toolbar]);
    }

    /**
     * @param SkillRelItem        $skillRelItem
     * @param SkillRelItemRelUser $skillRelItemRelUser
     * @param bool                $addHeader
     *
     * @return string
     */
    public static function getUserSkillStatusLabel($skillRelItem, $skillRelItemRelUser, $addHeader = true)
    {
        if (empty($skillRelItem)) {
            return '';
        }
        $type = 'success';
        if (empty($skillRelItemRelUser)) {
            $type = 'danger';
        }
        $label = '';
        $skill = $skillRelItem->getSkill();
        if ($addHeader) {
            $label .= '<span id="'.$skill->getId().'" class="user_skill" style="cursor:pointer">';
        }
        $label .= Display::label($skill->getTitle(), $type);
        if ($addHeader) {
            $label .= '</span>&nbsp;';
        }

        return $label;
    }

    /**
     * Assign a user with a SkilRelItem object.
     *
     * @param int   $typeId    see ITEM_TYPE_* constants
     * @param int   $itemId
     * @param int   $userId
     * @param mixed $resultId
     * @param mixed $addHeader
     */
    public static function addSkillsToUserForm(
        FormValidator $form,
        $typeId,
        $itemId,
        $userId,
        $resultId = 0,
        $addHeader = false
    ): void {
        $allowSkillInTools = ('true' === api_get_setting('skill.allow_skill_rel_items'));
        if ($allowSkillInTools && !empty($typeId) && !empty($itemId) && !empty($userId)) {
            $em = Database::getManager();
            $items = $em->getRepository(SkillRelItem::class)->findBy(
                ['itemId' => $itemId, 'itemType' => $typeId]
            );

            $skillRelUser = new SkillRelUserModel();
            $skillUserList = $skillRelUser->getUserSkills($userId);
            if (!empty($skillUserList)) {
                $skillUserList = array_column($skillUserList, 'skill_id');
            }

            $skills = '';

            /** @var SkillRelItem $skillRelItem */
            foreach ($items as $skillRelItem) {
                $criteria = [
                    'user' => $userId,
                    'skillRelItem' => $skillRelItem,
                ];
                $skillRelItemRelUser = $em->getRepository(SkillRelItemRelUser::class)->findOneBy($criteria);
                $skills .= self::getUserSkillStatusLabel($skillRelItem, $skillRelItemRelUser);
            }

            if (!empty($skills)) {
                $url = api_get_path(WEB_AJAX_PATH).'skill.ajax.php?a=update_skill_rel_user&'.api_get_cidreq().'&sec_token='.Security::get_existing_token();
                $params = [
                    'item_id' => $itemId,
                    'type_id' => $typeId,
                    'user_id' => $userId,
                    'course_id' => api_get_course_int_id(),
                    'session_id' => api_get_session_id(),
                    'result_id' => $resultId,
                ];
                $params = json_encode($params);
                if ($addHeader) {
                    $form->addHtml(Display::page_subheader2(get_lang('Skills')));
                }
                $html = '
                <script>
                    $(function() {
                        $(".user_skill").on("click", function() {
                            var skillId = this.id;
                            var params = '.$params.';
                            $.ajax({
                                type: "GET",
                                async: false,
                                data: params,
                                url: "'.$url.'&skill_id="+skillId,
                                success: function(result) {
                                    $("#" +skillId+ ".user_skill").html(result);
                                }
                            });
                        });
                    });
                </script>
                ';
                $form->addHtml($html);
                $form->addLabel(get_lang('Skills'), $skills);
                if ($addHeader) {
                    $form->addHtml('<br />');
                }
            }
        }
    }

    /**
     * Add skills select ajax for an item (exercise, lp).
     *
     * @param int $typeId see ITEM_TYPE_* constants
     * @param int $itemId
     *
     * @return array
     *
     * @throws Exception
     */
    public static function addSkillsToForm(FormValidator $form, $typeId, $itemId = 0)
    {
        $allowSkillInTools = ('true' === api_get_setting('skill.allow_skill_rel_items'));
        if (!$allowSkillInTools) {
            return [];
        }

        $skillList = [];
        if (!empty($itemId)) {
            $em = Database::getManager();
            $items = $em->getRepository(SkillRelItem::class)->findBy(
                ['itemId' => $itemId, 'itemType' => $typeId]
            );

            /** @var SkillRelItem $skillRelItem */
            foreach ($items as $skillRelItem) {
                $skillList[$skillRelItem->getSkill()->getId()] = $skillRelItem->getSkill()->getTitle();
            }
        }

        $courseId = api_get_course_int_id();
        $sessionId = api_get_session_id();

        $url = api_get_path(WEB_AJAX_PATH).
            'skill.ajax.php?a=search_skills_in_course&course_id='.$courseId.'&session_id='.$sessionId;
        $form->addSelectAjax(
            'skills',
            get_lang('Skills'),
            $skillList,
            [
                'url' => $url,
                'multiple' => 'multiple',
            ]
        );

        return $skillList;
    }

    /**
     * @param int $courseId
     * @param int $sessionId
     *
     * @return array
     */
    public static function getSkillRelItemsPerCourse($courseId, $sessionId = null)
    {
        $allowSkillInTools = ('true' === api_get_setting('skill.allow_skill_rel_items'));
        $skills = [];

        if (empty($sessionId)) {
            $sessionId = null;
        }

        if ($allowSkillInTools) {
            $em = Database::getManager();
            $skills = $em->getRepository(SkillRelItem::class)->findBy(
                ['courseId' => $courseId, 'sessionId' => $sessionId]
            );
        }

        return $skills;
    }

    /**
     * Whether a teacher of $course (in $session) may award or revoke $skill for $user there:
     * the user belongs to that course and the skill is linked to one of its items.
     */
    public static function canAssignCourseSkill(Skill $skill, User $user, Course $course, ?CoreSession $session): bool
    {
        if (!self::isCourseMember($user, $course, $session)) {
            return false;
        }

        $items = self::getSkillRelItemsPerCourse($course->getId(), $session?->getId());

        /** @var SkillRelItem $item */
        foreach ($items as $item) {
            if ($item->getSkill()->getId() === $skill->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a teacher of $course (in $session) may change the status of $user on $item. An item of
     * the base course stays usable from its sessions.
     */
    public static function canAssignCourseSkillItem(
        SkillRelItem $item,
        User $user,
        Course $course,
        ?CoreSession $session
    ): bool {
        if ((int) $item->getCourseId() !== (int) $course->getId()) {
            return false;
        }

        $itemSessionId = (int) $item->getSessionId();
        if (0 !== $itemSessionId && $itemSessionId !== (int) $session?->getId()) {
            return false;
        }

        return self::isCourseMember($user, $course, $session);
    }

    private static function isCourseMember(User $user, Course $course, ?CoreSession $session): bool
    {
        if (null !== $session) {
            return $session->hasUserInCourse($user, $course);
        }

        return $course->hasSubscriptionByUser($user);
    }

    /**
     * @param int $itemId
     * @param int $itemType
     *
     * @return array
     */
    public static function getItemInfo($itemId, $itemType)
    {
        $itemInfo = [];
        $itemId = (int) $itemId;
        $itemType = (int) $itemType;
        $em = Database::getManager();

        switch ($itemType) {
            case ITEM_TYPE_EXERCISE:
                /** @var CQuiz $item */
                $item = $em->getRepository(CQuiz::class)->find($itemId);
                if ($item) {
                    $itemInfo['name'] = $item->getTitle();
                }

                break;

            case ITEM_TYPE_HOTPOTATOES:
                break;

            case ITEM_TYPE_LINK:
                /** @var CLink $item */
                $item = $em->getRepository(CLink::class)->find($itemId);
                if ($item) {
                    $itemInfo['name'] = $item->getTitle();
                }

                break;

            case ITEM_TYPE_LEARNPATH:
                /** @var CLp $item */
                $item = $em->getRepository(CLp::class)->find($itemId);
                if ($item) {
                    $itemInfo['name'] = $item->getTitle();
                }

                break;

            case ITEM_TYPE_GRADEBOOK:
                break;

            case ITEM_TYPE_ASSIGNMENT:
                /** @var CAssignment $item */
                $item = $em->getRepository(CAssignment::class)->find($itemId);
                if ($item) {
                    $itemInfo['name'] = $item->getTitle();
                }

                break;

                // ITEM_TYPE_FORUM', 7);
            case ITEM_TYPE_ATTENDANCE:
                /** @var CAttendance $item */
                $item = $em->getRepository(CAttendance::class)->find($itemId);
                if ($item) {
                    $itemInfo['name'] = $item->getTitle();
                }

                break;

            case ITEM_TYPE_SURVEY:
                /** @var CSurvey $item */
                $item = $em->getRepository(CSurvey::class)->find($itemId);
                if ($item) {
                    $itemInfo['name'] = strip_tags($item->getTitle());
                }

                break;

            case ITEM_TYPE_FORUM_THREAD:
                /** @var CForumThread $item */
                $item = $em->getRepository(CForumThread::class)->find($itemId);
                if ($item) {
                    $itemInfo['name'] = $item->getTitle();
                }

                break;
        }

        return $itemInfo;
    }

    /**
     * @param int $typeId
     * @param int $itemId
     *
     * @return array
     */
    public static function getSkillRelItems($typeId, $itemId)
    {
        $allowSkillInTools = ('true' === api_get_setting('skill.allow_skill_rel_items'));
        $skills = [];
        if ($allowSkillInTools) {
            $em = Database::getManager();
            $skills = $em->getRepository(SkillRelItem::class)->findBy(
                ['itemId' => $itemId, 'itemType' => $typeId]
            );
        }

        return $skills;
    }

    /**
     * @param int $typeId
     * @param int $itemId
     *
     * @return string
     */
    public static function getSkillRelItemsToString($typeId, $itemId)
    {
        $skills = self::getSkillRelItems($typeId, $itemId);
        $skillToString = '';
        if (!empty($skills)) {
            /** @var SkillRelItem $skillRelItem */
            $skillList = [];
            foreach ($skills as $skillRelItem) {
                $skillList[] = Display::label($skillRelItem->getSkill()->getTitle(), 'success');
            }
            $skillToString = '&nbsp;'.implode(' ', $skillList);
        }

        return $skillToString;
    }

    /**
     * @param int $itemId
     * @param int $typeId
     */
    public static function deleteSkillsFromItem($itemId, $typeId): void
    {
        $allowSkillInTools = ('true' === api_get_setting('skill.allow_skill_rel_items'));
        if ($allowSkillInTools) {
            $itemId = (int) $itemId;
            $typeId = (int) $typeId;

            $em = Database::getManager();
            // Delete old ones
            $items = $em->getRepository(SkillRelItem::class)->findBy(
                ['itemId' => $itemId, 'itemType' => $typeId]
            );

            /** @var SkillRelItem $skillRelItem */
            foreach ($items as $skillRelItem) {
                $em->remove($skillRelItem);
            }
            $em->flush();
        }
    }

    /**
     * Relate skill with an item (exercise, gradebook, lp, etc).
     *
     * @param FormValidator $form
     * @param int           $typeId
     * @param int           $itemId
     *
     * @throws OptimisticLockException
     */
    public static function saveSkills($form, $typeId, $itemId): void
    {
        $allowSkillInTools = ('true' === api_get_setting('skill.allow_skill_rel_items'));
        if ($allowSkillInTools) {
            $userId = api_get_user_id();
            $courseId = api_get_course_int_id();
            if (empty($courseId)) {
                $courseId = null;
            }
            $sessionId = api_get_session_id();
            if (empty($sessionId)) {
                $sessionId = null;
            }

            $em = Database::getManager();
            $skills = (array) $form->getSubmitValue('skills');

            // Delete old ones
            $items = $em->getRepository(SkillRelItem::class)->findBy(
                ['itemId' => $itemId, 'itemType' => $typeId]
            );
            if (!empty($items)) {
                /** @var SkillRelItem $skillRelItem */
                foreach ($items as $skillRelItem) {
                    if (!in_array($skillRelItem->getSkill()->getId(), $skills)) {
                        $em->remove($skillRelItem);
                    }
                }
                $em->flush();
            }

            // Add new one
            if (!empty($skills)) {
                foreach ($skills as $skillId) {
                    /** @var Skill $skill */
                    $skill = $em->getRepository(Skill::class)->find($skillId);
                    if ($skill instanceof Skill && $skill->isAcquirable()) {
                        if (!$skill->hasItem($typeId, $itemId)) {
                            $skillRelItem = new SkillRelItem();
                            $skillRelItem
                                ->setItemType($typeId)
                                ->setItemId($itemId)
                                ->setCourseId($courseId)
                                ->setSessionId($sessionId)
                                ->setCreatedBy($userId)
                                ->setUpdatedBy($userId)
                            ;
                            $skill->addItem($skillRelItem);
                            $em->persist($skill);
                            $em->flush();
                        }
                    }
                }
            }
        }
    }

    /**
     * Relate skill with an item (exercise, gradebook, lp, etc).
     *
     * @return bool
     */
    public static function saveSkillsToCourseFromForm(FormValidator $form)
    {
        $skills = (array) $form->getSubmitValue('skills');
        $courseId = (int) $form->getSubmitValue('course_id');
        $sessionId = $form->getSubmitValue('session_id');

        return self::saveSkillsToCourse($skills, $courseId, $sessionId);
    }

    /**
     * @param array $skills
     * @param int   $courseId
     * @param int   $sessionId
     *
     * @return bool
     *
     * @throws OptimisticLockException
     */
    public static function saveSkillsToCourse($skills, $courseId, $sessionId)
    {
        $allowSkillInTools = ('true' === api_get_setting('skill.allow_skill_rel_items'));
        if (!$allowSkillInTools) {
            return false;
        }

        $em = Database::getManager();
        $sessionId = empty($sessionId) ? null : (int) $sessionId;

        $course = api_get_course_entity($courseId);
        if (empty($course)) {
            return false;
        }
        $session = null;
        if (!empty($sessionId)) {
            $session = api_get_session_entity($sessionId);
            $courseExistsInSession = SessionManager::sessionHasCourse($sessionId, $course->getCode());
            if (!$courseExistsInSession) {
                return false;
            }
        }

        // Delete old ones
        $items = $em->getRepository(SkillRelCourse::class)->findBy(
            ['course' => $courseId, 'session' => $sessionId]
        );

        if (!empty($items)) {
            /** @var SkillRelCourse $item */
            foreach ($items as $item) {
                if (!in_array($item->getSkill()->getId(), $skills)) {
                    $em->remove($item);
                }
            }
            $em->flush();
        }

        // Add new one
        if (!empty($skills)) {
            foreach ($skills as $skillId) {
                $item = new SkillRelCourse();
                $item->setCourse($course);
                $item->setSession($session);

                /** @var Skill $skill */
                $skill = $em->getRepository(Skill::class)->find($skillId);
                if ($skill instanceof Skill && $skill->isAcquirable()) {
                    if (!$skill->hasCourseAndSession($item)) {
                        $skill->addToCourse($item);
                        $em->persist($skill);
                    }
                }
            }
            $em->flush();
        }

        return true;
    }

    /**
     * Get the icon (badge image) URL.
     */
    public static function getWebIconPath(?Skill $skill): string
    {
        $default = api_get_path(WEB_PATH).'img/icons/32/badges-default.png';

        if (null === $skill) {
            return $default;
        }

        if (!$skill->hasAsset()) {
            return $default;
        }

        $asset = $skill->getAsset();
        if (null === $asset) {
            return $default;
        }

        $assetRepo = Container::getAssetRepository();

        // If the physical file is missing, fallback to default.
        if (!$assetRepo->assetFileExists($asset)) {
            return $default;
        }

        $url = (string) $assetRepo->getAssetUrl($asset);
        if ('' === trim($url)) {
            return $default;
        }

        return $url;
    }

    /**
     * @throws ORMException
     * @throws OptimisticLockException
     */
    public function addSkillToUserBadge(
        User $user,
        Skill $skill,
        int $levelId,
        string $argumentation,
        int $authorId
    ): ?SkillRelUser {
        if (!$skill->isAcquirable()) {
            return null;
        }

        $showLevels = ('false' === api_get_setting('skill.hide_skill_levels'));

        $entityManager = Database::getManager();

        $skillUserRepo = $entityManager->getRepository(SkillRelUser::class);

        $activeAssignment = $skillUserRepo->findOneBy([
            'user' => $user,
            'skill' => $skill,
            'status' => SkillRelUser::STATUS_ACQUIRED,
        ]);

        if ($activeAssignment instanceof SkillRelUser) {
            return null;
        }

        $skillLevelRepo = $entityManager->getRepository(Level::class);

        $skillUser = $skillUserRepo->findOneBy(
            [
                'user' => $user,
                'skill' => $skill,
                'course' => null,
                'session' => null,
                'status' => SkillRelUser::STATUS_REMOVED,
            ],
            ['id' => 'DESC']
        );

        if (!$skillUser instanceof SkillRelUser) {
            $skillUser = (new SkillRelUser())
                ->setUser($user)
                ->setSkill($skill)
            ;
        }

        $skillUser
            ->setStatus(SkillRelUser::STATUS_ACQUIRED)
            ->setArgumentation($argumentation)
            ->setArgumentationAuthorId($authorId)
        ;

        $skillUser->setLastStatusUpdateUserId($authorId);

        if ($showLevels && !empty($levelId)) {
            $level = $skillLevelRepo->find($levelId);
            if ($level instanceof Level) {
                $skillUser->setAcquiredLevel($level);
            }
        }

        $entityManager->persist($skillUser);
        $entityManager->flush();

        $this->notifySkillAssignedToUser($user, $skill, $authorId);

        return $skillUser;
    }

    private function notifySkillAssignedToUser(User $user, Skill $skill, int $senderId = 0): void
    {
        if (!$this->isSkillAssignmentNotificationEnabled()) {
            return;
        }

        $userId = (int) $user->getId();
        $skillId = (int) $skill->getId();

        if ($userId <= 0 || $skillId <= 0) {
            return;
        }

        $skillTitle = trim((string) $skill->getTitle());

        if ('' === $skillTitle) {
            return;
        }

        if ($senderId <= 0) {
            $senderId = api_get_user_id();
        }

        if ($senderId <= 0) {
            $senderId = 1;
        }

        $safeSkillTitle = Security::remove_XSS($skillTitle);
        $issuedUrl = api_get_path(WEB_CODE_PATH).'skills/issued_all.php?skill='.$skillId.'&user='.$userId;
        $issuedLink = Display::url($issuedUrl, $issuedUrl);

        $subject = sprintf(
            get_lang('You have acquired the skill %s'),
            $safeSkillTitle
        );

        $content = sprintf(
            get_lang('You have acquired the skill %s.'),
            $safeSkillTitle
        );
        $content .= '<br /><br />'.$issuedLink;

        MessageManager::send_message_simple(
            $userId,
            $subject,
            $content,
            $senderId
        );
    }

    private function isSkillAssignmentNotificationEnabled(): bool
    {
        $value = api_get_setting('skill.badge_assignation_notification');

        if (true === $value || 1 === $value) {
            return true;
        }

        $normalized = strtolower(trim((string) $value));

        return 'true' === $normalized || '1' === $normalized;
    }

    public static function setBackPackJs(&$htmlHeadXtra): void
    {
        $backpack = 'https://backpack.openbadges.org/';
        $configBackpack = api_get_setting('skill.openbadges_backpack');

        if (0 !== strcmp($backpack, $configBackpack)) {
            $backpack = $configBackpack;
            if ('/' !== substr($backpack, -1)) {
                $backpack .= '/';
            }
        }
        $htmlHeadXtra[] = '<script src="'.$backpack.'issuer.js"></script>';
    }

    public static function exportBadge(Skill $skill, SkillRelUser $skillRelUser, string $urlToRedirect, int $version = 2): void
    {
        $currentUser = api_get_user_entity();
        if (null === $currentUser
            || ($currentUser->getId() !== $skillRelUser->getUser()->getId() && !api_is_platform_admin())
            || $skill->getId() !== $skillRelUser->getSkill()?->getId()
            || !$skillRelUser->isAcquired()
        ) {
            api_not_allowed(true);

            return;
        }

        try {
            $output = (new OpenBadgeExportPolicy(Database::getManager()))->bakeLegacy($skillRelUser, (int) api_get_current_access_url_id(), $version);
        } catch (Throwable $exception) {
            error_log('[OpenBadges] Export failed: '.$exception->getMessage());
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
            echo 'Unable to export this badge. Check its metadata and PNG image configuration.';

            exit;
        }

        // Build a friendly filename
        $base = $skill->getShortCode() ?: ('skill-'.$skill->getId());
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $base);
        $filename = $base.'-v'.$version.'.png';

        header('Content-Type: image/png');
        header('Content-Disposition: attachment; filename="'.$filename.'"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');

        echo $output;

        exit;
    }

    /**
     * Allow only internal relative URLs (no protocol, no host).
     */
    public static function sanitizeInternalUrl(?string $url): ?string
    {
        if (empty($url)) {
            return null;
        }

        $url = trim($url);

        // Block protocols/hosts and javascript URLs
        if (preg_match('#^(https?:)?//#i', $url) || preg_match('#^\s*javascript:#i', $url)) {
            return null;
        }

        // Block control chars / header injection
        if (preg_match('#[\x00-\x1F\x7F]#', $url)) {
            return null;
        }

        // Force it to be a path
        if ('/' !== $url[0]) {
            $url = '/'.$url;
        }

        return $url;
    }
}
