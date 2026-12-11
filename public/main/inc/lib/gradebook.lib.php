<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Chamilo\CoreBundle\Entity\SkillRelGradebook;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CTool;

/**
 * Class Gradebook.
 * This class provides methods for the notebook management.
 * Include/require it in your code to use its features.
 */
class Gradebook extends Model
{
    public string $table_skill = '';
    public string $table_skill_rel_gradebook = '';

    public $columns = [
        'id',
        'name',
        'description',
        'course_code',
        'parent_id',
        'grade_model_id',
        'session_id',
        'weight',
        'user_id',
    ];

    /**
     * Constructor.
     */
    public function __construct()
    {
        parent::__construct();
        $this->table = Database::get_main_table(TABLE_MAIN_GRADEBOOK_CATEGORY);
        $this->table_skill = Database::get_main_table(TABLE_MAIN_SKILL);
        $this->table_skill_rel_gradebook = Database::get_main_table(TABLE_MAIN_SKILL_REL_GRADEBOOK);
    }

    /**
     * Returns true if the gradebook is active and visible in a course, false
     * otherwise.
     *
     * @param int $c_id Course integer id, defaults to the current course
     *
     * @return bool
     */
    public static function is_active($c_id = null)
    {
        $name = 'gradebook';
        $em = Container::getEntityManager();
        $setting = $em->createQueryBuilder()
            ->select('s.selectedValue')
            ->from(SettingsCurrent::class, 's')
            ->where('s.variable = :variable')
            ->andWhere('s.subkey = :subkey')
            ->setParameter('variable', 'course_hide_tools')
            ->setParameter('subkey', $name)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;
        if ('true' === ($setting[0]['selectedValue'] ?? null)) {
            return false;
        }

        $c_id = $c_id ? (int) $c_id : api_get_course_int_id();
        $item = $em->createQueryBuilder()
            ->select('IDENTITY(t.resourceNode) AS resourceNodeId', 'IDENTITY(t.session) AS sessionId')
            ->from(CTool::class, 't')
            ->where('IDENTITY(t.course) = :courseId')
            ->andWhere('t.title = :name')
            ->setParameter('courseId', $c_id)
            ->setParameter('name', $name)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;
        $item = $item[0] ?? null;
        if (empty($item)) {
            return true;
        }

        $nodeId = (int) ($item['resourceNodeId'] ?? 0);
        if ($nodeId <= 0) {
            return true;
        }

        // Visibility is now stored in resource_link.visibility
        $sessionId = (int) ($item['sessionId'] ?? 0);
        $qb = $em->createQueryBuilder()
            ->select('rl.visibility')
            ->from(ResourceLink::class, 'rl')
            ->where('IDENTITY(rl.resourceNode) = :nodeId')
            ->andWhere('IDENTITY(rl.course) = :courseId')
            ->andWhere('rl.user IS NULL')
            ->andWhere('rl.userGroup IS NULL')
            ->andWhere('rl.group IS NULL')
            ->andWhere('rl.deletedAt IS NULL')
            ->setParameter('nodeId', $nodeId)
            ->setParameter('courseId', $c_id)
            ->orderBy('rl.id', 'DESC')
            ->setMaxResults(1)
        ;
        if ($sessionId > 0) {
            $qb->andWhere('IDENTITY(rl.session) = :sessionId')->setParameter('sessionId', $sessionId);
        } else {
            $qb->andWhere('rl.session IS NULL');
        }
        $link = $qb->getQuery()->getArrayResult();
        $link = $link[0] ?? null;

        if (empty($link) || !isset($link['visibility'])) {
            return true;
        }

        return (int) $link['visibility'] === 2;
    }

    public function get_all(array $options = []): array
    {
        $gradebooks = parent::get_all($options);
        foreach ($gradebooks as &$gradebook) {
            if (empty($gradebook['name'])) {
                $gradebook['name'] = $gradebook['course_code'];
            }
        }

        return $gradebooks;
    }

    /**
     * @param int   $gradebook_id
     * @param array $skill_list
     * @param bool  $deleteSkillNotInList
     *
     * @return bool
     */
    public function updateSkillsToGradeBook(
        $gradebook_id,
        $skill_list,
        $deleteSkillNotInList = true
    ) {
        $skill_gradebook = new SkillRelGradebookModel();
        $skill_gradebooks_source = $skill_gradebook->get_all(
            ['where' => ['gradebook_id = ?' => $gradebook_id]]
        );
        $clean_gradebook = [];

        if (!empty($skill_gradebooks_source)) {
            foreach ($skill_gradebooks_source as $source) {
                $clean_gradebook[] = $source['skill_id'];
            }
        }

        //Cleaning skills
        if (!empty($skill_list)) {
            $skill_list = array_map('intval', $skill_list);
            $skill_list = array_filter($skill_list);
        }

        if (!empty($skill_list)) {
            if (!empty($clean_gradebook)) {
                $skill_to_remove = array_diff($clean_gradebook, $skill_list);
            }

            foreach ($skill_list as $skill_id) {
                $params = [];
                $params['gradebook_id'] = $gradebook_id;
                $params['skill_id'] = $skill_id;
                $params['type'] = "";
                if (!$skill_gradebook->existsGradeBookSkill($gradebook_id, $skill_id)) {
                    $skill_gradebook->save($params);
                }
            }
        } else {
            $skill_to_remove = $clean_gradebook;
        }

        if ($deleteSkillNotInList) {
            if (!empty($skill_to_remove)) {
                foreach ($skill_to_remove as $remove) {
                    $skill_item = $skill_gradebook->getSkillInfo(
                        $remove,
                        $gradebook_id
                    );
                    $skill_gradebook->delete($skill_item['id']);
                }
            }
        }

        return false;
    }

    /**
     * Returns a Form validator Obj.
     *
     * @todo the form should be auto generated
     *
     * @param   string  url
     * @param   string  action add, edit
     *
     * @return FormValidator
     */
    public function show_skill_form($gradebook_id, $url, $header = null)
    {
        $form = new FormValidator('gradebook_add_skill', 'POST', $url);
        // Setting the form elements
        if (!isset($header)) {
            $header = get_lang('Add');
        }
        $id = isset($_GET['id']) ? intval($_GET['id']) : '';

        $form->addHeader($header);
        $form->addElement('hidden', 'id', $id);

        $skill = new SkillModel();
        $skills = $skill->get_all();
        $clean_skill_list = [];
        foreach ($skills as $skill) {
            $clean_skill_list[$skill['id']] = $skill['title'];
        }
        $form->addSelect(
            'skill',
            get_lang('Skills'),
            $clean_skill_list,
            [
                'multiple' => 'multiple',
            ]
        );

        $selected_skills = $this->getSkillsByGradebook($gradebook_id);
        $clean_selected_skills = [];
        if (!empty($selected_skills)) {
            foreach ($selected_skills as $skill) {
                $clean_selected_skills[] = $skill['id'];
            }
        }

        $form->addButtonCreate(get_lang('Add'), 'submit');
        $form->setDefaults(['skill' => $clean_selected_skills]);

        return $form;
    }

    /**
     * @param int $id
     *
     * @return array|resource
     */
    public function getSkillsByGradebook($id)
    {
        return Container::getEntityManager()->createQueryBuilder()
            ->select('skill.id AS id', 'skill.title AS name')
            ->from(SkillRelGradebook::class, 'srg')
            ->innerJoin('srg.skill', 'skill')
            ->where('IDENTITY(srg.gradeBookCategory) = :id')
            ->setParameter('id', (int) $id)
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * Displays the title + grid.
     */
    public function display()
    {
        // action links
        echo $this->returnGrid();
    }

    /**
     * Displays the title + grid.
     */
    public function returnGrid()
    {
        // action links
        return Display::grid_html('gradebooks');
    }
}
