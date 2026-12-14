<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Class SurveyExportTxtPlugin.
 */
class SurveyExportTxtPlugin extends Plugin
{
    /**
     * SurveyExportTxtPlugin constructor.
     */
    protected function __construct()
    {
        $settings = [
            'export_incomplete' => 'boolean',
        ];

        parent::__construct('0.1', 'Angel Fernando Quiroz Campos', $settings);
    }

    /**
     * @return SurveyExportTxtPlugin|null
     */
    public static function create()
    {
        static $result = null;

        return $result ?: $result = new self();
    }

    /**
     * Installation process.
     */
    public function install()
    {
    }

    /**
     * Uninstallation process.
     */
    public function uninstall()
    {
    }

    /**
     * @param array $params
     *
     * @return string
     */
    public static function filterModify($params)
    {
        $plugin = self::create();

        if (!$plugin->isEnabled()) {
            return '';
        }

        $surveyId = isset($params['survey_id']) ? (int) $params['survey_id'] : 0;
        $iconSize = isset($params['icon_size']) ? $params['icon_size'] : ICON_SIZE_SMALL;

        if (empty($surveyId)) {
            return '';
        }

        return Display::url(
            Display::getMdiIcon(ActionIcon::EXPORT_ARCHIVE, 'ch-tool-icon', null, $iconSize, get_lang('Export')),
            api_get_path(WEB_PLUGIN_PATH).'SurveyExportTxt/export.php?survey='.$surveyId.'&'.api_get_cidreq()
        );
    }

    /**
     * Respondents of a survey (the user value of the answers, with the first answer id), first answer first.
     *
     * @param int|null $sessionId null: every session; 0: the answers out of any session; else that session
     *
     * @return array<int, array{user: string, id: string}>
     */
    public function getSurveyRespondents(int $surveyId, ?int $sessionId): array
    {
        $qb = Database::getConnection()->createQueryBuilder()
            ->select('sa.user', 'MIN(sa.iid) AS id')
            ->from(Database::get_course_table(TABLE_SURVEY_ANSWER), 'sa')
            ->where('sa.survey_id = :survey')
            ->groupBy('sa.user')
            ->orderBy('MIN(sa.iid)', 'ASC')
            ->setParameter('survey', $surveyId);
        $this->filterBySession($qb, $sessionId);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Answers of one respondent to one question with the option they chose (when the answer is an option id), in the
     * order they were given.
     *
     * @return array<int, array{option_id: string, sort: string|null, option_text: string|null}>
     */
    public function getQuestionAnswerRows(int $surveyId, int $questionId, string $user, ?int $sessionId): array
    {
        $qb = Database::getConnection()->createQueryBuilder()
            ->select('sa.option_id')
            ->from(Database::get_course_table(TABLE_SURVEY_ANSWER), 'sa')
            ->where('sa.user = :user')
            ->andWhere('sa.survey_id = :survey')
            ->andWhere('sa.question_id = :question')
            ->orderBy('sa.iid', 'ASC')
            ->setParameter('user', $user)
            ->setParameter('survey', $surveyId)
            ->setParameter('question', $questionId);
        $this->filterBySession($qb, $sessionId);

        $answers = $qb->executeQuery()->fetchAllAssociative();

        // The option id is stored in a text column: its leading number (when it has one) is the option, which is
        // looked up here instead of with a database-specific CAST in a join.
        $optionIds = [];
        foreach ($answers as $answer) {
            $optionId = (int) $answer['option_id'];
            if ($optionId > 0) {
                $optionIds[$optionId] = $optionId;
            }
        }

        $options = [];
        if ([] !== $optionIds) {
            $optionRows = Database::getConnection()->createQueryBuilder()
                ->select('sqo.iid', 'sqo.sort', 'sqo.option_text')
                ->from(Database::get_course_table(TABLE_SURVEY_QUESTION_OPTION), 'sqo')
                ->where('sqo.question_id = :question')
                ->andWhere('sqo.survey_id = :survey')
                ->andWhere('sqo.iid IN (:options)')
                ->setParameter('question', $questionId)
                ->setParameter('survey', $surveyId)
                ->setParameter('options', array_values($optionIds), ArrayParameterType::INTEGER)
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($optionRows as $optionRow) {
                $options[(int) $optionRow['iid']] = $optionRow;
            }
        }

        $rows = [];
        foreach ($answers as $answer) {
            $option = $options[(int) $answer['option_id']] ?? null;
            $rows[] = [
                'option_id' => $answer['option_id'],
                'sort' => $option['sort'] ?? null,
                'option_text' => $option['option_text'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * First answer of a respondent to a question, as it is stored (the text of an open question).
     */
    public function getFirstAnswer(int $surveyId, int $questionId, string $user, ?int $sessionId): ?string
    {
        $qb = Database::getConnection()->createQueryBuilder()
            ->select('sa.option_id')
            ->from(Database::get_course_table(TABLE_SURVEY_ANSWER), 'sa')
            ->where('sa.survey_id = :survey')
            ->andWhere('sa.question_id = :question')
            ->andWhere('sa.user = :user')
            ->orderBy('sa.iid', 'ASC')
            ->setMaxResults(1)
            ->setParameter('survey', $surveyId)
            ->setParameter('question', $questionId)
            ->setParameter('user', $user);
        $this->filterBySession($qb, $sessionId);

        $answer = $qb->executeQuery()->fetchOne();

        return false === $answer ? null : (string) $answer;
    }

    private function filterBySession(QueryBuilder $qb, ?int $sessionId): void
    {
        if (null === $sessionId) {
            return;
        }

        if ($sessionId > 0) {
            $qb->andWhere('sa.session_id = :session')->setParameter('session', $sessionId);

            return;
        }

        $qb->andWhere('(sa.session_id IS NULL OR sa.session_id = 0)');
    }

    /**
     * Create tools for all courses.
     */
    private function createLinkToCourseTools()
    {
        $result = Database::getManager()
            ->createQuery('SELECT c.id FROM Chamilo\CoreBundle\Entity\Course c')
            ->getResult();

        foreach ($result as $item) {
            $this->createLinkToCourseTool($this->get_name().':teacher', $item['id']);
        }
    }

    /**
     * Remove all course tools created by plugin.
     */
    private function removeLinkToCourseTools()
    {
        Database::getManager()
            ->createQuery('DELETE FROM Chamilo\CourseBundle\Entity\CTool t WHERE t.link LIKE :link AND t.category = :category')
            ->execute(['link' => 'SurveyExportTxt/start.php%', 'category' => 'plugin']);
    }
}
