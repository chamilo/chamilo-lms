<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;

class ExerciseSignaturePlugin extends Plugin
{
    private const FIELD_SIGNATURE_ACTIVATED = 'signature_activated';
    private const FIELD_SIGNATURE_MANDATORY = 'signature_mandatory';
    private const FIELD_SIGNATURE = 'signature';

    private const HANDLER_EXERCISE = 'exercise';
    private const HANDLER_TRACK_EXERCISE = 'track_exercise';

    private const VALUE_TYPE_CHECKBOX = 13;
    private const VALUE_TYPE_TEXTAREA = 2;

    private const MAX_SIGNATURE_SIZE = 2000000;

    public function __construct()
    {
        parent::__construct(
            '0.1',
            'Julio Montoya',
            []
        );

        $this->isAdminPlugin = true;
    }

    /**
     * @return ExerciseSignaturePlugin
     */
    public static function create()
    {
        static $instance = null;

        return $instance ? $instance : $instance = new self();
    }

    public static function exerciseHasSignatureActivated(Exercise $exercise)
    {
        if (!self::isPluginEnabled()) {
            return false;
        }

        $exerciseId = self::getExerciseId($exercise);
        if ($exerciseId <= 0) {
            return false;
        }

        return self::getBooleanExtraFieldValue(
            self::HANDLER_EXERCISE,
            $exerciseId,
            self::FIELD_SIGNATURE_ACTIVATED
        );
    }

    public static function exerciseHasSignatureMandatory(Exercise $exercise)
    {
        if (!self::isPluginEnabled()) {
            return false;
        }

        $exerciseId = self::getExerciseId($exercise);
        if ($exerciseId <= 0) {
            return false;
        }

        return self::getBooleanExtraFieldValue(
            self::HANDLER_EXERCISE,
            $exerciseId,
            self::FIELD_SIGNATURE_MANDATORY
        );
    }

    public static function saveSignature($userId, $trackInfo, $file)
    {
        $result = self::saveSignatureWithReason($userId, $trackInfo, $file);

        return !empty($result['success']);
    }

    public static function saveSignatureWithReason($userId, $trackInfo, $file)
    {
        if (!self::isPluginEnabled()) {
            return self::getSaveResult(false, 'Exercise signature is not available.');
        }

        if (!is_array($trackInfo) || empty($trackInfo['exe_id'])) {
            return self::getSaveResult(false, 'Exercise attempt was not found.');
        }

        $exeId = (int) $trackInfo['exe_id'];
        $exerciseId = isset($trackInfo['exe_exo_id']) ? (int) $trackInfo['exe_exo_id'] : 0;
        $attemptUserId = isset($trackInfo['exe_user_id']) ? (int) $trackInfo['exe_user_id'] : 0;
        $userId = (int) $userId;

        if ($exeId <= 0) {
            return self::getSaveResult(false, 'Missing exercise attempt id.');
        }

        if ($attemptUserId <= 0 || $userId !== $attemptUserId) {
            return self::getSaveResult(false, 'You are not allowed to sign this attempt.');
        }

        if (!empty($trackInfo['status']) && 'incomplete' === $trackInfo['status']) {
            return self::getSaveResult(false, 'Incomplete attempts cannot be signed.');
        }

        if ($exerciseId <= 0 || !self::isSignatureActivatedForExercise($exerciseId)) {
            return self::getSaveResult(false, 'Signature is not activated for this exercise.');
        }

        $currentSignature = self::getSignatureValueDirectly($exeId);
        if (self::isSignatureDataUrl($currentSignature)) {
            return self::getSaveResult(false, 'This attempt is already signed.');
        }

        $file = self::normalizeSignatureFile($file);
        if ('' === $file) {
            return self::getSaveResult(false, 'Missing signature image.');
        }

        if (!self::saveSignatureValueDirectly($exeId, $file)) {
            return self::getSaveResult(false, 'The signature could not be saved.');
        }

        $savedSignature = self::getSignatureValueDirectly($exeId);
        if (!self::isSignatureDataUrl($savedSignature)) {
            return self::getSaveResult(false, 'The signature was written but could not be read back.');
        }

        return self::getSaveResult(true, 'Saved.');
    }

    /**
     * Tells whether a user can see the signature of an attempt: the learner who owns the attempt, and the users who
     * can review it (platform admins, and teachers, tutors and coaches of the course of the attempt).
     * Unfinished attempts have no signature to show.
     *
     * @param int   $userId    the user who wants to see the signature
     * @param array $trackInfo the attempt, as returned by ExerciseLib::get_exercise_track_exercise_info()
     */
    public static function validateSignatureAccess($userId, $trackInfo)
    {
        $userId = (int) $userId;

        if (
            $userId <= 0
            || !is_array($trackInfo)
            || empty($trackInfo['exe_id'])
            || empty($trackInfo['exe_user_id'])
        ) {
            return false;
        }

        // The status of a finished attempt is empty when it was closed by the original test player,
        // so only an unfinished attempt is refused.
        if ('incomplete' === ($trackInfo['status'] ?? '')) {
            return false;
        }

        if ($userId === (int) $trackInfo['exe_user_id']) {
            return true;
        }

        return self::canReviewAttempt($userId, $trackInfo);
    }

    public static function getSignature($userId, $trackInfo)
    {
        if (false === self::validateSignatureAccess($userId, $trackInfo)) {
            return false;
        }

        $exeId = (int) $trackInfo['exe_id'];
        $directValue = self::getSignatureValueDirectly($exeId);

        if (self::isSignatureDataUrl($directValue)) {
            return self::normalizeSignatureFile($directValue);
        }

        $extraFieldValue = new ExtraFieldValue(self::HANDLER_TRACK_EXERCISE);
        $result = $extraFieldValue->get_values_by_handler_and_field_variable($exeId, self::FIELD_SIGNATURE);
        $value = self::extractExtraFieldValue($result);

        return self::isSignatureDataUrl($value) ? self::normalizeSignatureFile($value) : false;
    }

    /**
     * Creates this plugin's related extra fields.
     */
    public function install()
    {
        $this->createExtraField(
            self::HANDLER_EXERCISE,
            self::FIELD_SIGNATURE_ACTIVATED,
            get_plugin_lang('SignatureActivated', 'ExerciseSignaturePlugin'),
            self::VALUE_TYPE_CHECKBOX,
            '0',
            true
        );

        $this->createExtraField(
            self::HANDLER_EXERCISE,
            self::FIELD_SIGNATURE_MANDATORY,
            get_plugin_lang('SignatureMandatory', 'ExerciseSignaturePlugin'),
            self::VALUE_TYPE_CHECKBOX,
            '0',
            true
        );

        $this->createExtraField(
            self::HANDLER_TRACK_EXERCISE,
            self::FIELD_SIGNATURE,
            get_plugin_lang('Signature', 'ExerciseSignaturePlugin'),
            self::VALUE_TYPE_TEXTAREA,
            '',
            false
        );

        $this->ensureSignatureStorageCanHoldDataUrl();
    }

    /**
     * Removes this plugin's extra fields.
     */
    public function uninstall()
    {
        $this->deleteExtraField(self::HANDLER_EXERCISE, self::FIELD_SIGNATURE_ACTIVATED);
        $this->deleteExtraField(self::HANDLER_EXERCISE, self::FIELD_SIGNATURE_MANDATORY);
        $this->deleteExtraField(self::HANDLER_TRACK_EXERCISE, self::FIELD_SIGNATURE);
    }

    private static function isPluginEnabled()
    {
        try {
            return self::create()->isEnabled();
        } catch (Throwable $exception) {
            error_log('[ExerciseSignature] Failed to check plugin status: '.$exception->getMessage());

            return false;
        }
    }

    private static function getExerciseId(Exercise $exercise)
    {
        if (method_exists($exercise, 'getId')) {
            $exerciseId = (int) $exercise->getId();
            if ($exerciseId > 0) {
                return $exerciseId;
            }
        }

        if (property_exists($exercise, 'iId')) {
            return (int) $exercise->iId;
        }

        return 0;
    }

    private static function getBooleanExtraFieldValue($handler, $itemId, $variable)
    {
        $value = self::getExtraFieldValueDirectly($handler, (int) $itemId, $variable);

        if (null === $value) {
            $extraFieldValue = new ExtraFieldValue($handler);
            $result = $extraFieldValue->get_values_by_handler_and_field_variable((int) $itemId, $variable);
            $value = self::extractExtraFieldValue($result);
        }

        return in_array((string) $value, ['1', 'true', 'on', 'yes'], true);
    }

    private static function extractExtraFieldValue($result)
    {
        if (empty($result) || !is_array($result)) {
            return '';
        }

        if (array_key_exists('field_value', $result)) {
            return (string) $result['field_value'];
        }

        if (array_key_exists('value', $result)) {
            return (string) $result['value'];
        }

        return '';
    }

    /**
     * Only the current user can be checked, as the teacher, tutor and coach roles are read from the course
     * that the page was opened in, which has to be the course of the attempt.
     */
    private static function canReviewAttempt($userId, $trackInfo)
    {
        if ($userId !== (int) api_get_user_id()) {
            return false;
        }

        if (api_is_platform_admin()) {
            return true;
        }

        $courseId = (int) ($trackInfo['c_id'] ?? 0);
        if ($courseId <= 0 || $courseId !== (int) api_get_course_int_id()) {
            return false;
        }

        return api_is_allowed_to_edit(null, true) || (bool) api_is_course_tutor();
    }

    private static function attemptBelongsToSignatureExercise($trackInfo)
    {
        if (empty($trackInfo['exe_exo_id'])) {
            return false;
        }

        return self::isSignatureActivatedForExercise((int) $trackInfo['exe_exo_id']);
    }

    private static function isSignatureActivatedForExercise($exerciseId)
    {
        $exerciseId = (int) $exerciseId;
        if ($exerciseId <= 0) {
            return false;
        }

        return self::getBooleanExtraFieldValue(
            self::HANDLER_EXERCISE,
            $exerciseId,
            self::FIELD_SIGNATURE_ACTIVATED
        );
    }

    private static function getSaveResult($success, $message)
    {
        return [
            'success' => (bool) $success,
            'message' => (string) $message,
        ];
    }

    private static function normalizeSignatureFile($file)
    {
        if (!is_string($file)) {
            return '';
        }

        $file = trim(str_replace(' ', '+', $file));
        if ('' === $file || strlen($file) > self::MAX_SIGNATURE_SIZE) {
            return '';
        }

        return self::isSignatureDataUrl($file) ? $file : '';
    }

    private static function isSignatureDataUrl($file)
    {
        if (!is_string($file)) {
            return false;
        }

        $file = trim(str_replace(' ', '+', $file));
        if ('' === $file || strlen($file) > self::MAX_SIGNATURE_SIZE) {
            return false;
        }

        if (!preg_match('#^data:image/(png|jpeg|jpg);base64,#i', $file)) {
            return false;
        }

        $base64 = preg_replace('#^data:image/(png|jpeg|jpg);base64,#i', '', $file);
        if (null === $base64 || '' === $base64) {
            return false;
        }

        $decoded = base64_decode($base64, true);

        return false !== $decoded && '' !== $decoded;
    }

    private static function saveSignatureValueDirectly($exeId, $file)
    {
        $fieldId = self::getExtraFieldId(self::HANDLER_TRACK_EXERCISE, self::FIELD_SIGNATURE);
        if ($fieldId <= 0) {
            return false;
        }

        $columns = self::getExtraFieldValueColumns();
        if (empty($columns['field_value'])) {
            return false;
        }

        $table = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $exeId = (int) $exeId;
        $file = (string) $file;
        $now = api_get_utc_datetime();
        $connection = Database::getManager()->getConnection();

        $id = $connection->createQueryBuilder()
            ->select('id')
            ->from($table)
            ->where('field_id = :fieldId')
            ->andWhere('item_id = :exeId')
            ->orderBy('id', 'DESC')
            ->setMaxResults(1)
            ->setParameter('fieldId', $fieldId)
            ->setParameter('exeId', $exeId)
            ->executeQuery()
            ->fetchOne();

        if (!empty($id)) {
            $update = $connection->createQueryBuilder()
                ->update($table)
                ->set('field_value', ':file')
                ->where('id = :id')
                ->setParameter('file', $file)
                ->setParameter('id', (int) $id);

            if (!empty($columns['updated_at'])) {
                $update->set('updated_at', ':now')->setParameter('now', $now);
            }

            $update->executeStatement();

            return self::isSignatureDataUrl(self::getSignatureValueDirectly($exeId));
        }

        $insertValues = [
            'field_id' => $fieldId,
            'item_id' => $exeId,
            'field_value' => $file,
        ];

        if (!empty($columns['created_at'])) {
            $insertValues['created_at'] = $now;
        }

        if (!empty($columns['updated_at'])) {
            $insertValues['updated_at'] = $now;
        }

        foreach ($columns as $columnName => $columnInfo) {
            if (isset($insertValues[$columnName])) {
                continue;
            }

            if (self::isAutoIncrementColumn($columnInfo)) {
                continue;
            }

            if (self::columnAllowsMissingValue($columnInfo)) {
                continue;
            }

            $insertValues[$columnName] = self::getDefaultValueForRequiredColumn($columnInfo);
        }

        $insert = $connection->createQueryBuilder()->insert($table);
        $position = 0;
        foreach ($insertValues as $columnName => $value) {
            $insert->setValue($columnName, ':v'.$position)->setParameter('v'.$position, $value);
            $position++;
        }
        $insert->executeStatement();

        return self::isSignatureDataUrl(self::getSignatureValueDirectly($exeId));
    }

    private static function getSignatureValueDirectly($exeId)
    {
        $value = self::getExtraFieldValueDirectly(self::HANDLER_TRACK_EXERCISE, (int) $exeId, self::FIELD_SIGNATURE);

        return null === $value ? '' : (string) $value;
    }

    private static function getExtraFieldValueDirectly($handler, $itemId, $variable)
    {
        $fieldId = self::getExtraFieldId($handler, $variable);
        if ($fieldId <= 0 || $itemId <= 0) {
            return null;
        }

        $columns = self::getExtraFieldValueColumns();
        $selectParts = [];

        if (!empty($columns['field_value'])) {
            $selectParts[] = 'field_value';
        }
        if (!empty($columns['value'])) {
            $selectParts[] = 'value';
        }

        if (empty($selectParts)) {
            return null;
        }

        $table = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $itemId = (int) $itemId;
        $row = Database::getManager()->getConnection()->createQueryBuilder()
            ->select(...$selectParts)
            ->from($table)
            ->where('field_id = :fieldId')
            ->andWhere('item_id = :itemId')
            ->orderBy('id', 'DESC')
            ->setMaxResults(1)
            ->setParameter('fieldId', $fieldId)
            ->setParameter('itemId', $itemId)
            ->executeQuery()
            ->fetchAssociative();

        if (empty($row)) {
            return null;
        }

        if (array_key_exists('field_value', $row) && '' !== (string) $row['field_value']) {
            return (string) $row['field_value'];
        }

        if (array_key_exists('value', $row)) {
            return (string) $row['value'];
        }

        return null;
    }

    /**
     * @return array<string, Column> the columns of extra_field_values, by name
     */
    private static function getExtraFieldValueColumns()
    {
        static $columns = null;

        if (null !== $columns) {
            return $columns;
        }

        $table = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $columns = Database::getManager()->getConnection()->createSchemaManager()->introspectTable($table)->getColumns();

        return $columns;
    }

    private static function isAutoIncrementColumn(Column $column)
    {
        return $column->getAutoincrement();
    }

    private static function columnAllowsMissingValue(Column $column)
    {
        return !$column->getNotnull() || null !== $column->getDefault();
    }

    private static function getDefaultValueForRequiredColumn(Column $column)
    {
        $type = Type::lookupName($column->getType());

        if (in_array($type, [Types::INTEGER, Types::SMALLINT, Types::BIGINT, Types::DECIMAL, Types::FLOAT, Types::BOOLEAN], true)) {
            return 0;
        }

        if (in_array($type, [
            Types::DATE_MUTABLE,
            Types::DATE_IMMUTABLE,
            Types::DATETIME_MUTABLE,
            Types::DATETIME_IMMUTABLE,
            Types::DATETIMETZ_MUTABLE,
            Types::DATETIMETZ_IMMUTABLE,
            Types::TIME_MUTABLE,
            Types::TIME_IMMUTABLE,
        ], true)) {
            return api_get_utc_datetime();
        }

        return '';
    }

    private static function getExtraFieldId($handler, $variable)
    {
        $extraField = new ExtraField($handler);
        $fieldInfo = $extraField->get_handler_field_info_by_field_variable($variable);

        if (empty($fieldInfo['id'])) {
            return 0;
        }

        return (int) $fieldInfo['id'];
    }

    private function ensureSignatureStorageCanHoldDataUrl()
    {
        $table = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        $currentTable = $schemaManager->introspectTable($table);
        // A data URL does not fit in a short text column (a length above 16 MB is a LONGTEXT on MySQL).
        $newTable = clone $currentTable;
        $newTable->modifyColumn('field_value', ['type' => Type::getType(Types::TEXT), 'length' => 4294967295, 'notnull' => false, 'default' => null]);
        $diff = $schemaManager->createComparator()->compareTables($currentTable, $newTable);
        if (!$diff->isEmpty()) {
            PluginSchemaHelper::alterTable(Database::getManager()->getConnection(), $diff);
        }
    }

    private function createExtraField($handler, $variable, $displayText, $valueType, $defaultValue, $visibleToSelf)
    {
        $extraField = new ExtraField($handler);
        $fieldInfo = $extraField->get_handler_field_info_by_field_variable($variable);

        if (false !== $fieldInfo) {
            return;
        }

        $extraField->save(
            [
                'field_type' => (int) $valueType,
                'value_type' => (int) $valueType,
                'variable' => $variable,
                'display_text' => $displayText,
                'default_value' => $defaultValue,
                'field_order' => 0,
                'visible_to_self' => $visibleToSelf ? 1 : 0,
                'changeable' => 1,
                'filter' => 0,
                'visible' => 1,
            ]
        );
    }

    private function deleteExtraField($handler, $variable)
    {
        $extraField = new ExtraField($handler);
        $fieldInfo = $extraField->get_handler_field_info_by_field_variable($variable);

        if (!empty($fieldInfo['id'])) {
            $extraField->delete((int) $fieldInfo['id']);
        }
    }
}
