<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\PluginBundle\ExerciseMonitoring\Entity\Log;
use Doctrine\DBAL\ParameterType;
use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Doctrine\ORM\Tools\ToolsException;

class ExerciseMonitoringPlugin extends Plugin
{
    public const SETTING_TOOL_ENABLE = 'tool_enable';
    public const SETTING_INSTRUCTIONS = 'intructions';
    public const SETTING_INSTRUCTION_AGE_DISTINCTION_ENABLE = 'age_distinction_enable';
    public const SETTING_INSTRUCTION_LEGAL_AGE = 'legal_age';
    public const SETTING_EXTRAFIELD_BIRTHDATE = 'extrafield_birtdate';
    public const SETTING_INSTRUCTIONS_ADULTS = 'instructions_adults';
    public const SETTING_INSTRUCTIONS_MINORS = 'instructions_minors';
    public const SETTING_SNAPSHOTS_LIFETIME = 'snapshots_lifetime';
    public const SNAPSHOT_MIME_TYPES = ['image/jpeg', 'image/png'];

    public const FIELD_SELECTED = 'exercisemonitoring_selected';

    private const TABLE_LOG = 'plugin_exercisemonitoring_log';

    protected function __construct()
    {
        $version = '0.1';

        $settings = [
            self::SETTING_TOOL_ENABLE => 'boolean',
            self::SETTING_INSTRUCTIONS => 'wysiwyg',
            self::SETTING_INSTRUCTION_AGE_DISTINCTION_ENABLE => 'boolean',
            self::SETTING_INSTRUCTION_LEGAL_AGE => 'text',
            self::SETTING_EXTRAFIELD_BIRTHDATE => 'text',
            self::SETTING_INSTRUCTIONS_ADULTS => 'wysiwyg',
            self::SETTING_INSTRUCTIONS_MINORS => 'wysiwyg',
            self::SETTING_SNAPSHOTS_LIFETIME => 'text',
        ];

        parent::__construct(
            $version,
            "Angel Fernando Quiroz Campos <angel.quiroz@beeznest.com>",
            $settings
        );
    }

    public static function create(): self
    {
        static $result = null;

        return $result ?: $result = new self();
    }

    /**
     * Snapshots taken at or before the limit that are still stored, with the attempt they belong to.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findLogsBeforeThan(DateTime $timeLimit): array
    {
        return Database::getConnection()->createQueryBuilder()
            ->select('tee.exe_id', 'l.id AS log_id', 'l.image_filename', 'l.created_at', 'tee.exe_user_id')
            ->from('plugin_exercisemonitoring_log', 'l')
            ->innerJoin('l', Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES), 'tee', 'l.exe_id = tee.exe_id')
            ->where('l.created_at <= :limit')
            ->andWhere('l.removed = :removed')
            ->orderBy('l.id', 'ASC')
            ->setParameter('limit', $timeLimit->format('Y-m-d H:i:s'))
            ->setParameter('removed', false, ParameterType::BOOLEAN)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @throws ToolsException
     * @throws \Doctrine\DBAL\Exception
     */
    public function install(): void
    {
        $em = Database::getManager();

        if ($em->getConnection()->createSchemaManager()->tablesExist([self::TABLE_LOG])) {
            return;
        }

        PluginSchemaHelper::create($em, [
            $em->getClassMetadata(Log::class),
        ]);

        $fs = Container::getPluginsFileSystem();

        if (!$fs->directoryExists('ExerciseMonitoring')) {
            $fs->createDirectory('ExerciseMonitoring');
        }

        $objField = new ExtraField('exercise');
        $objField->save([
            'variable' => self::FIELD_SELECTED,
            'value_type' => ExtraField::FIELD_TYPE_CHECKBOX,
            'display_text' => $this->get_title(),
            'visible_to_self' => true,
            'changeable' => true,
            'filter' => 0,
        ]);
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function uninstall(): void
    {
        $em = Database::getManager();

        if (!$em->getConnection()->createSchemaManager()->tablesExist([self::TABLE_LOG])) {
            return;
        }

        PluginSchemaHelper::drop($em, [
            $em->getClassMetadata(Log::class),
        ]);

        $objField = new ExtraField('exercise');
        $extraFieldInfo = $objField->get_handler_field_info_by_field_variable(self::FIELD_SELECTED);

        if ($extraFieldInfo) {
            $objField->delete($extraFieldInfo['id']);
        }
    }

    public function getAdminUrl(): string
    {
        $name = $this->get_name();
        $webPath = api_get_path(WEB_PLUGIN_PATH).$name;

        return "$webPath/admin.php";
    }

    public function generateDetailLink(int $exeId, int $userId): string
    {
        $title = $this->get_lang('ExerciseMonitored');
        $webcamIcon = Display::getMdiIcon(ActionIcon::WEBCAM);
        $webcamNaIcon = Display::getMdiIcon(ActionIcon::WEBCAM_OFF);

        $monitoringDetailUrl = api_get_path(WEB_PLUGIN_PATH).'ExerciseMonitoring/pages/detail.php?'.api_get_cidreq()
            .'&'.http_build_query(['id' => $exeId]);

        $url = Display::url(
            $webcamIcon,
            $monitoringDetailUrl,
            [
                'class' => 'ajax btn btn--secondary btn--secondary-outline btn--sm',
                'data-title' => $title,
                'data-size' => 'lg',
            ]
        );

        $showLink = true;

        if ('true' === $this->get(self::SETTING_INSTRUCTION_AGE_DISTINCTION_ENABLE) && !$this->isAdult($userId)) {
            $showLink = false;
        }

        return $showLink ? $url : $webcamNaIcon;
    }

    /**
     * @throws Exception
     */
    public function isAdult(int $userId = 0): bool
    {
        $userId = $userId ?: api_get_user_id();
        $fieldVariable = $this->get(self::SETTING_EXTRAFIELD_BIRTHDATE);
        $legalAge = (int) $this->get(self::SETTING_INSTRUCTION_LEGAL_AGE);

        $value = UserManager::get_extra_user_data_by_field($userId, $fieldVariable);

        if (empty($value)) {
            return false;
        }

        if (empty($value[$fieldVariable])) {
            return false;
        }

        $birthdate = new DateTime($value[$fieldVariable]);
        $now = new DateTime();
        $diff = $birthdate->diff($now);

        return !$diff->invert && $diff->y >= $legalAge;
    }

    /**
     * A snapshot comes from the webcam of the learner: its content, whatever its name, must be an image.
     */
    public static function getSnapshotMimeType(string $content): ?string
    {
        $mimeType = (new finfo(\FILEINFO_MIME_TYPE))->buffer($content);

        return in_array($mimeType, self::SNAPSHOT_MIME_TYPES, true) ? $mimeType : null;
    }
}
