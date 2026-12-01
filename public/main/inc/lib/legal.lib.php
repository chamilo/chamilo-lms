<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Controller\LegalAgreementController;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\Legal;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Class LegalManager.
 */
class LegalManager
{
    public function __construct() {}

    /**
     * Add a new Term and Condition.
     *
     * @param int    $language               language id
     * @param string $content                content
     * @param int    $type                   term and condition type (0 for HTML text or 1 for link to another page)
     * @param string $changes                explain changes
     * @param array  $extraFieldValuesToSave
     *
     * @return int
     */
    public static function add($language, $content, $type, $changes, $extraFieldValuesToSave = [])
    {
        $legalTable = Database::get_main_table(TABLE_MAIN_LEGAL);
        $last = self::get_last_condition($language);

        if (false === $last) {
            return 0;
        }

        $type = (int) $type;
        $time = time();

        $changeList = [];

        if (isset($last['id'])) {
            $id = $last['id'];

            // Check if extra fields changed
            $extraFieldValue = new ExtraFieldValue('terms_and_condition');
            $values = $extraFieldValue->getAllValuesByItem($id);
            $oldValues = array_column($values, 'value', 'variable');
            foreach ($extraFieldValuesToSave as $key => $value) {
                if (is_numeric(strpos($key, 'extra_'))) {
                    $replace = str_replace('extra_', '', $key);
                    if (isset($oldValues[$replace])) {
                        if ($value != $oldValues[$replace]) {
                            $changeList[] = $replace;
                        }
                    } else {
                        // It means there's a new extra field that was not included before.
                        $changeList[] = $replace;
                    }
                }
            }
        }

        if ((isset($last['content']) && $last['content'] != $content) || !empty($changeList) || empty($last)) {
            $version = self::getLastVersion($language);
            $version++;
            $params = [
                'language_id' => $language,
                'content' => $content,
                'changes' => $changes,
                'type' => $type,
                'version' => $version,
                'date' => $time,
            ];

            $id = Database::insert($legalTable, $params);

            self::updateExtraFields($id, $extraFieldValuesToSave);

            return $id;
        }
        if ($last['type'] != $type && $language == $last['language_id']) {
            // Update
            $id = $last['id'];
            $params = [
                'changes' => $changes,
                'type' => $type,
                'date' => $time,
            ];
            Database::update($legalTable, $params, ['id = ?' => $id]);
            self::updateExtraFields($id, $extraFieldValuesToSave);

            return $id;
        }

        return 0;
    }

    /**
     * @param int   $itemId
     * @param array $values
     *
     * @return bool
     */
    public static function updateExtraFields($itemId, $values)
    {
        if (empty($itemId)) {
            return false;
        }
        $extraFieldValues = new ExtraFieldValue('terms_and_condition');
        $values['item_id'] = $itemId;
        $extraFieldValues->saveFieldValues($values);

        return true;
    }

    /**
     * @param int $id
     */
    public static function delete($id): void
    {
        /*
        $legalTable = Database::get_main_table(TABLE_MAIN_LEGAL);
        $id = (int) $id;
        $sql = "DELETE FROM $legalTable WHERE id = '".$id."'";
        */
    }

    /**
     * Gets the last version of a Term and condition by language.
     *
     * @param int $language language id
     *
     * @return int
     */
    public static function getLastVersion($language)
    {
        $rows = self::legalQueryBuilder()
            ->select('l.version AS version')
            ->where('l.languageId = :language')
            ->orderBy('l.id', 'DESC')
            ->setMaxResults(1)
            ->setParameter('language', (int) $language)
            ->getQuery()
            ->getArrayResult()
        ;

        if (count($rows) > 0) {
            return (int) $rows[0]['version'];
        }

        return 0;
    }

    private static function legalQueryBuilder(): QueryBuilder
    {
        return Container::getEntityManager()->createQueryBuilder()->from(Legal::class, 'l');
    }

    /**
     * Gets the data of a Term and condition by language.
     *
     * @param int $language language id
     *
     * @return array all the info of a Term and condition
     */
    public static function get_last_condition($language)
    {
        $rows = self::legalQueryBuilder()
            ->select(
                'l.id AS id',
                'l.date AS date',
                'l.content AS content',
                'l.type AS type',
                'l.changes AS changes',
                'l.version AS version',
                'l.languageId AS language_id'
            )
            ->where('l.languageId = :language')
            ->orderBy('l.version', 'DESC')
            ->setMaxResults(1)
            ->setParameter('language', (int) $language)
            ->getQuery()
            ->getArrayResult()
        ;
        $result = $rows[0] ?? false;

        if (isset($result['content'])) {
            $result['content'] = self::replaceTags($result['content']);
        }

        return $result;
    }

    /**
     * Check if an specific version of an agreement exists.
     *
     * @param int $language
     * @param int $version
     *
     * @return bool
     */
    public static function hasVersion($language, $version)
    {
        $language = (int) $language;
        $version = (int) $version;

        if (empty($language)) {
            return false;
        }

        $rows = self::legalQueryBuilder()
            ->select('l.version AS version')
            ->where('l.languageId = :language')
            ->andWhere('l.version = :version')
            ->setMaxResults(1)
            ->setParameter('language', $language)
            ->setParameter('version', $version)
            ->getQuery()
            ->getArrayResult()
        ;

        return count($rows) > 0;
    }

    /**
     * @param string $content
     *
     * @return string
     */
    public static function replaceTags($content)
    {
        if (strpos($content, '{{sessions}}')) {
            $sessionListToString = '';
            $sessionList = SessionManager::get_sessions_by_user(api_get_user_id());
            if ($sessionList) {
                $sessionListToString = get_lang('Session list').'<ul>';
                foreach ($sessionList as $session) {
                    $sessionListToString .= '<li>'.$session['session_name'].'</li>';
                }
                $sessionListToString .= '<ul>';
            }
            $content = str_replace('{{sessions}}', $sessionListToString, $content);
        }

        return $content;
    }

    /**
     * Gets the last version of a Term and condition by language.
     *
     * @param int $language language id
     *
     * @return bool | int the version or false if does not exist
     */
    public static function get_last_version($language)
    {
        $rows = self::legalQueryBuilder()
            ->select('l.version AS version')
            ->where('l.languageId = :language')
            ->orderBy('l.version', 'DESC')
            ->setMaxResults(1)
            ->setParameter('language', (int) $language)
            ->getQuery()
            ->getArrayResult()
        ;
        if (count($rows) > 0) {
            $version = explode(':', (string) $rows[0]['version']);

            return $version[0];
        }

        return false;
    }

    /**
     * Show the last condition.
     *
     * @param array $term_preview with type and content i.e array('type'=>'1', 'content'=>'hola');
     *
     * @return string html preview
     */
    public static function show_last_condition($term_preview)
    {
        $preview = '';

        switch ($term_preview['type']) {
            case 0:
                if (!empty($term_preview['content'])) {
                    $preview = '<div class="terms-conditions">
                    <div id="legal-terms" class="scrollbar-inner">'.$term_preview['content'].'</div>
                    </div>';
                }
                $preview .= get_lang('By clicking on \'Register\' below you are agreeing to the Terms and Conditions');

                break;

                // Page link
            case 1:
                $preview = '<fieldset>
                             <legend>'.get_lang('Terms and Conditions').'</legend>';
                $preview .= '<div id="legal-accept-wrapper" class="form-item">
                <label class="option" for="legal-accept">
                <input id="legal-accept" type="checkbox" value="1" name="legal_accept"/>
                '.get_lang('I have read and agree to the').'
                <a href="#">'.get_lang('Terms and Conditions').'</a>
                </label>
                </div>
                </fieldset>';

                break;

            default:
                break;
        }

        return $preview;
    }

    /**
     * Get the terms and condition table (only for maintenance).
     *
     * @param int $from
     * @param int $number_of_items
     * @param int $column
     *
     * @return array
     */
    public static function get_legal_data($from, $number_of_items, $column)
    {
        $from = (int) $from;
        $number_of_items = (int) $number_of_items;

        $rows = self::legalQueryBuilder()
            ->select(
                'l.version AS version',
                'lang.originalName AS language',
                'l.content AS content',
                'l.changes AS changes',
                'l.type AS type',
                'l.date AS date'
            )
            ->innerJoin(Language::class, 'lang', 'WITH', 'l.languageId = lang.id')
            ->orderBy('lang.originalName', 'ASC')
            ->addOrderBy('l.version', 'ASC')
            ->setFirstResult($from)
            ->setMaxResults($number_of_items)
            ->getQuery()
            ->getArrayResult()
        ;

        $legals = [];
        foreach ($rows as $row) {
            // Numeric keys are kept alongside the named ones: SortableTable reads the cells by position.
            $legal = array_values($row);
            // Formatted in UTC in PHP (was FROM_UNIXTIME(), which used the MySQL session time zone).
            $legal[5] = gmdate('Y-m-d H:i:s', (int) $legal[5]);
            // max 2000 chars
            if (strlen((string) $legal[2]) > 2000) {
                $legal[2] = substr(strip_tags((string) $legal[2]), 0, 2000).' ... ';
            }
            if (0 == $legal[4]) {
                $legal[4] = get_lang('HTML');
            } elseif (1 == $legal[4]) {
                $legal[4] = get_lang('Page Link');
            }
            $legals[] = array_merge(array_combine(array_keys($row), $legal), $legal);
        }

        return $legals;
    }

    /**
     * Gets the number of terms and conditions available.
     *
     * @return int
     */
    public static function count()
    {
        return (int) self::legalQueryBuilder()
            ->select('COUNT(l.id)')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * Get type of terms and conditions.
     * Type 0 is HTML Text
     * Type 1 is a link to a different terms and conditions page.
     *
     * @param int $legal_id
     * @param int $language_id
     *
     * @return mixed The current type of terms and conditions (int) or false on error
     */
    public static function get_type_of_terms_and_conditions($legal_id, $language_id)
    {
        $rows = self::legalQueryBuilder()
            ->select('l.type AS type')
            ->where('l.id = :id')
            ->andWhere('l.languageId = :language')
            ->setParameter('id', (int) $legal_id)
            ->setParameter('language', (int) $language_id)
            ->getQuery()
            ->getArrayResult()
        ;

        return count($rows) > 0 ? $rows[0]['type'] : null;
    }

    /**
     * Send a message to a student with the legal terms link to validate.
     *
     * @param int $userId  The user to send legal terms to
     * @param int $coachId The user who sends the legal terms
     */
    public static function sendLegal(int $userId, int $coachId): void
    {
        $subject = get_lang('Your terms and conditions are ready to be signed');
        $studentDetails = api_get_user_info($userId);
        $coachDetails = api_get_user_info($coachId);
        $link = trim(api_get_setting('course_validation_terms_and_conditions_url'));
        $completeLink = '<a href="'.$link.'">'.$link.'</a>';

        $content = sprintf(
            get_lang('Hello %s,<br />Your tutor sent you your terms and conditions. You can sign it following this URL: %s<br /><br />%s'),
            $studentDetails['firstname'],
            $completeLink,
            $coachDetails['complete_name']
        );
        MessageManager::send_message_simple($userId, $subject, $content);

        $extraFieldValue = new ExtraFieldValue('user');
        $value = $extraFieldValue->get_values_by_handler_and_field_variable($userId, 'termactivated');
        if (false === $value || 1 !== (int) ($value['value'] ?? 0)) {
            $extraFieldInfo = $extraFieldValue->getExtraField()->get_handler_field_info_by_field_variable('termactivated');
            if ($extraFieldInfo) {
                $extraFieldValue->save([
                    'item_id' => $userId,
                    'field_id' => $extraFieldInfo['id'],
                    'field_value' => 1,
                    'comment' => '',
                ]);
            }
        }

        $enforceProfileCompleted = 'true' === api_get_setting('profile.show_terms_if_profile_completed');

        if ($enforceProfileCompleted) {
            $allValues = $extraFieldValue->getAllValuesByItem($userId);
            $justTermResults = [];
            foreach ($allValues as $row) {
                $var = $row['field_variable'] ?? $row['variable'] ?? null;
                if (null !== $var && str_starts_with($var, 'terms_')) {
                    $val = $row['value'] ?? null;
                    $justTermResults[$var] = !empty($val) && '0' !== $val;
                }
            }

            $profileCompleted = 1;
            if (in_array(false, $justTermResults, true)) {
                $profileCompleted = 0;
            }

            Container::getEntityManager()->createQueryBuilder()
                ->update(User::class, 'u')
                ->set('u.profileCompleted', ':completed')
                ->where('u.id = :id')
                ->setParameter('completed', (bool) $profileCompleted)
                ->setParameter('id', $userId)
                ->getQuery()
                ->execute()
            ;

            ChamiloSession::write('profile_completed_result', $justTermResults);
        }
    }

    /**
     * @param int $userId
     */
    public static function deleteLegal($userId): void
    {
        $extraFieldValue = new ExtraFieldValue('user');
        $value = $extraFieldValue->get_values_by_handler_and_field_variable($userId, 'legal_accept');
        if ($value) {
            $extraFieldValue->delete($value['id']);
        }

        $value = $extraFieldValue->get_values_by_handler_and_field_variable(
            $userId,
            'termactivated'
        );
        if ($value) {
            $extraFieldValue->delete($value['id']);
        }
    }

    /**
     * Button sending the terms and conditions to a user, or deleting their acceptance, through
     * LegalAgreementController. A form rather than a link, so the action needs a CSRF token;
     * the controller redirects back to $returnTo, a path on this site.
     */
    public static function getAgreementActionForm(int $userId, bool $accepted, string $returnTo, string $sizeClass = ''): string
    {
        $route = $accepted ? 'chamilo_core_legal_agreement_delete' : 'chamilo_core_legal_agreement_send';
        $action = Container::getRouter()->generate($route, ['userId' => $userId]);
        $token = Container::$container->get(CsrfTokenManagerInterface::class)
            ->getToken(LegalAgreementController::CSRF_INTENT)
            ->getValue()
        ;

        $label = $accepted ? get_lang('Delete legal agreement') : get_lang('Send legal agreement');
        $class = trim(($accepted ? 'btn btn--danger ' : 'btn btn--primary ').$sizeClass);

        return '<form method="post" action="'.htmlspecialchars($action, \ENT_QUOTES).'" style="display:inline">'
            .'<input type="hidden" name="_token" value="'.htmlspecialchars($token, \ENT_QUOTES).'">'
            .'<input type="hidden" name="returnTo" value="'.htmlspecialchars($returnTo, \ENT_QUOTES).'">'
            .'<button type="submit" class="'.$class.'">'.htmlspecialchars($label, \ENT_QUOTES).'</button>'
            .'</form>';
    }

    /**
     * @return array
     */
    public static function getTreatmentTypeList()
    {
        return [
            'privacy_terms_collection' => 'collection',
            'privacy_terms_recording' => 'recording',
            'privacy_terms_organization' => 'organization',
            'privacy_terms_structure' => 'structure',
            'privacy_terms_conservation' => 'conservation',
            'privacy_terms_adaptation' => 'adaptation',
            'privacy_terms_extraction' => 'extraction',
            'privacy_terms_consultation' => 'consultation',
            'privacy_terms_usage' => 'usage',
            'privacy_terms_communication' => 'communication',
            'privacy_terms_interconnection' => 'interconnection',
            'privacy_terms_limitation' => 'limitation',
            'privacy_terms_deletion' => 'deletion',
            'privacy_terms_destruction' => 'destruction',
            'privacy_terms_profiling' => 'profiling',
        ];
    }
}
