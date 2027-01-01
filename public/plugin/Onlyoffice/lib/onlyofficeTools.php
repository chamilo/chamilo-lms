<?php
/**
 * (c) Copyright Ascensio System SIA 2025.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\SessionVisibilityHelper;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;

class OnlyofficeTools
{
    /**
     * Return button-link to onlyoffice editor for file.
     */
    public static function getButtonEdit(array $document_data): string
    {
        $plugin = OnlyofficePlugin::create();

        $appSettings = new OnlyofficeAppsettings($plugin);
        $documentManager = new OnlyofficeDocumentManager($appSettings, []);
        $isEnable = $plugin->isEnabledForCurrentAccessUrl();
        if (!$isEnable) {
            return '';
        }

        $urlToEdit = api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/editor.php';

        $extension = strtolower(pathinfo($document_data['title'], PATHINFO_EXTENSION));

        $canEdit = null !== $documentManager->getFormatInfo($extension) ? $documentManager->getFormatInfo($extension)->isEditable() : false;
        $canView = null !== $documentManager->getFormatInfo($extension) ? $documentManager->getFormatInfo($extension)->isViewable() : false;

        $groupId = api_get_group_id();
        if (!empty($groupId)) {
            $urlToEdit = $urlToEdit.'?groupId='.$groupId.'&';
        } else {
            $urlToEdit = $urlToEdit.'?';
        }

        $documentId = $document_data['id'];
        $urlToEdit = $urlToEdit.'docId='.$documentId;

        if ($canEdit || $canView) {
            $tooltip = $plugin->get_lang('openByOnlyoffice');
            if ('pdf' === $extension) {
                $tooltip = $plugin->get_lang('fillInFormInOnlyoffice');
            }

            return Display::url(
                Display::return_icon(
                    '../../plugin/Onlyoffice/resources/onlyoffice_edit.png',
                    $tooltip
                ),
                $urlToEdit
            );
        }

        return '';
    }

    /**
     * Return button-link to onlyoffice editor for view file.
     */
    public static function getButtonView(array $document_data): string
    {
        $plugin = OnlyofficePlugin::create();
        $appSettings = new OnlyofficeAppsettings($plugin);
        $documentManager = new OnlyofficeDocumentManager($appSettings, []);

        $isEnable = $plugin->isEnabledForCurrentAccessUrl();
        if (!$isEnable) {
            return '';
        }

        $urlToEdit = api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/editor.php';

        $sessionId = api_get_session_id();
        $courseInfo = api_get_course_info();
        $documentId = $document_data['id'];
        $userId = api_get_user_id();

        $docInfo = DocumentManager::get_document_data_by_id($documentId, $courseInfo['code'], false, $sessionId);

        $extension = strtolower(pathinfo($document_data['title'], PATHINFO_EXTENSION));
        $canView = null !== $documentManager->getFormatInfo($extension) ? $documentManager->getFormatInfo($extension)->isViewable() : false;

        $isGroupAccess = false;
        $groupId = api_get_group_id();
        if (!empty($groupId)) {
            $groupProperties = GroupManager::get_group_properties($groupId);
            $docInfoGroup = api_get_item_property_info(api_get_course_int_id(), 'document', $documentId, $sessionId);
            $isGroupAccess = GroupManager::allowUploadEditDocument($userId, $courseInfo['code'], $groupProperties, $docInfoGroup);

            $urlToEdit = $urlToEdit.'?groupId='.$groupId.'&';
        } else {
            $urlToEdit = $urlToEdit.'?';
        }

        $isAllowToEdit = api_is_allowed_to_edit(true, true);
        $isMyDir = DocumentManager::is_my_shared_folder($userId, $docInfo['absolute_parent_path'], $sessionId);

        $accessRights = $isAllowToEdit || $isMyDir || $isGroupAccess;

        $urlToEdit = $urlToEdit.'docId='.$documentId;

        if ($canView && !$accessRights) {
            return Display::url(Display::return_icon('../../plugin/Onlyoffice/resources/onlyoffice_view.png', $plugin->get_lang('openByOnlyoffice')), $urlToEdit, ['style' => 'float:right; margin-right:8px']);
        }

        return '';
    }

    /**
     * Return button-link to onlyoffice create new.
     */
    public static function getButtonCreateNew(): string
    {
        $plugin = OnlyofficePlugin::create();

        $isEnable = $plugin->isEnabledForCurrentAccessUrl();
        if (!$isEnable) {
            return '';
        }

        $courseId = api_get_course_int_id();
        $sessionId = api_get_session_id();
        $groupId = api_get_group_id();
        $userId = api_get_user_id();

        $urlToCreate = api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/create.php'
                                                        .'?folderId='.(empty($_GET['id']) ? '0' : (int) $_GET['id'])
                                                        .'&courseId='.$courseId
                                                        .'&groupId='.$groupId
                                                        .'&sessionId='.$sessionId
                                                        .'&userId='.$userId;

        return Display::url(
            Display::return_icon(
                '../../plugin/Onlyoffice/resources/onlyoffice_create.png',
                $plugin->get_lang('createNew')
            ),
            $urlToCreate
        );
    }

    /**
     * Return path to OnlyOffice viewer for a given file.
     */
    public static function getPathToView($fileReference, bool $showHeaders = true, ?int $exeId = null, ?int $questionId = null, bool $isReadOnly = false): string
    {
        $plugin = OnlyofficePlugin::create();
        $appSettings = new OnlyofficeAppsettings($plugin);
        $documentManager = new OnlyofficeDocumentManager($appSettings, []);

        $isEnable = $plugin->isEnabledForCurrentAccessUrl();
        if (!$isEnable) {
            return '';
        }

        $urlToEdit = api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/editor.php';
        $queryString = $_SERVER['QUERY_STRING'];
        $isExercise = str_contains($queryString, 'exerciseId=');

        if (is_numeric($fileReference)) {
            $documentId = (int) $fileReference;
            $courseInfo = api_get_course_info();
            $sessionId = api_get_session_id();
            $userId = api_get_user_id();

            $docInfo = DocumentManager::get_document_data_by_id($documentId, $courseInfo['code'], false, $sessionId);
            if (!$docInfo) {
                return '';
            }

            $extension = strtolower(pathinfo($docInfo['path'], PATHINFO_EXTENSION));
            $canView = null !== $documentManager->getFormatInfo($extension) ? $documentManager->getFormatInfo($extension)->isViewable() : false;

            $isGroupAccess = false;
            $groupId = api_get_group_id();
            if (!empty($groupId)) {
                $groupProperties = GroupManager::get_group_properties($groupId);
                $docInfoGroup = api_get_item_property_info(api_get_course_int_id(), 'document', $documentId, $sessionId);
                $isGroupAccess = GroupManager::allowUploadEditDocument($userId, $courseInfo['code'], $groupProperties, $docInfoGroup);

                $urlToEdit .= '?'.api_get_cidreq().'&';
            } else {
                $urlToEdit .= '?'.api_get_cidreq().'&';
            }

            $isMyDir = DocumentManager::is_my_shared_folder($userId, $docInfo['absolute_parent_path'], $sessionId);
            $accessRights = $isMyDir || $isGroupAccess;

            $urlToEdit .= 'docId='.$documentId;
            if (false === $showHeaders) {
                $urlToEdit .= '&nh=1';
            }

            if ($canView && !$accessRights) {
                return $urlToEdit;
            }
        } else {
            $urlToEdit .= '?'.$queryString.'&doc='.urlencode($fileReference);
            if ($isExercise) {
                $urlToEdit .= '&type=exercise';
                if ($exeId) {
                    $urlToEdit .= '&exeId='.$exeId;
                }

                if ($questionId) {
                    $urlToEdit .= '&questionId='.$questionId;
                }
            }
            if (false === $showHeaders) {
                $urlToEdit .= '&nh=1';
            }

            if (true === $isReadOnly) {
                $urlToEdit .= '&readOnly=1';
            }

            return $urlToEdit;
        }

        return '';
    }

    /**
     * Sub-directory, relative to the course directory, where the plugin is
     * allowed to address a file by its raw path: the documents attached to an
     * exercise and the answers submitted through ONLYOFFICE.
     */
    public const EXERCISE_PATH = 'exercises/onlyoffice';

    /**
     * Resolve a course-relative document path and check that it stays inside the
     * ONLYOFFICE directory of the given course.
     *
     * Raw paths reach the plugin from the request (editor) and from the signed
     * hash (callback), so they must never be used to address a file as they are.
     *
     * @return string|null the canonical course-relative path, or null when the path is not acceptable
     */
    public static function getSafeExercisePath(?string $docPath, ?array $courseInfo): ?string
    {
        if (empty($docPath) || empty($courseInfo['directory'])) {
            return null;
        }

        $docPath = str_replace('\\', '/', $docPath);
        if (false !== strpos($docPath, "\0")) {
            return null;
        }

        $coursesDir = realpath(api_get_path(SYS_COURSE_PATH));
        if (false === $coursesDir) {
            return null;
        }

        $baseDir = realpath($coursesDir.'/'.$courseInfo['directory'].'/'.self::EXERCISE_PATH);
        $realPath = realpath($coursesDir.'/'.ltrim($docPath, '/'));

        if (false === $baseDir || false === $realPath || !is_file($realPath)) {
            return null;
        }

        if (0 !== strpos($realPath, $baseDir.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return substr($realPath, strlen($coursesDir) + 1);
    }

    /**
     * Check that the given user may address a file by its raw path.
     *
     * The answers are stored in a directory named after the user who submitted
     * them, so they are only available to their author and to the course
     * managers.
     */
    public static function isAllowedToUseExercisePath(string $docPath, ?int $userId = null): bool
    {
        if (!preg_match('#/(\d+)/response_\d+\.[^/]+$#', $docPath, $matches)) {
            return true;
        }

        $userId = $userId ?? (int) api_get_user_id();

        if ((int) $matches[1] === $userId) {
            return true;
        }

        return api_is_allowed_to_edit(true, true);
    }

    /**
     * Whether an exercise attempt's OnlyOffice answer file may still be EDITED. Mirrors the same
     * "can this answer still be saved" gates ExerciseRuntimeAnswerProcessor enforces for every
     * other question type, so the OnlyOffice-specific save path cannot be used to bypass them:
     *  - the attempt must still be 'incomplete' (not yet submitted/graded);
     *  - neither the attempt's own time limit (expiredTimeControl) nor the quiz's own
     *    start/end window may have passed;
     *  - the session, if any, must not be READ_ONLY for the attempt's own user;
     *  - when $questionId is given, the "prevent backwards navigation" lock must not already be set for it.
     *
     * Shared by editor.php (whether to issue an edit-capable session) and callback.php (re-checked
     * before actually saving) - neither trusts the caller-supplied readOnly GET parameter, nor the
     * hash's own canEdit claim alone, for this decision: an attempt that was still open when the
     * hash was issued can be graded, reach its own time limit, or have its session turn read-only,
     * before the save request actually arrives.
     */
    public static function exerciseAttemptIsStillEditable(int $exeId, int $questionId = 0): bool
    {
        if ($exeId <= 0) {
            return false;
        }

        try {
            /** @var TrackEExercise|null $attempt */
            $attempt = Database::getManager()->find(TrackEExercise::class, $exeId);
            if (null === $attempt) {
                return false;
            }

            if ('incomplete' !== $attempt->getStatus()) {
                return false;
            }

            $now = new DateTime();

            $expiredTimeControl = $attempt->getExpiredTimeControl();
            if (null !== $expiredTimeControl && $expiredTimeControl < $now) {
                return false;
            }

            $quiz = $attempt->getQuiz();
            if (null === $quiz) {
                return false;
            }

            if (null !== $quiz->getStartTime() && $quiz->getStartTime() > $now) {
                return false;
            }

            if (null !== $quiz->getEndTime() && $quiz->getEndTime() < $now) {
                return false;
            }

            $session = $attempt->getSession();
            if (null !== $session) {
                $visibility = Container::$container->get(SessionVisibilityHelper::class)
                    ->getSessionVisibility($session, $attempt->getUser())
                ;
                // Allowlist: an unexpected visibility state fails closed.
                if (!in_array($visibility, [Session::AVAILABLE, Session::VISIBLE], true)) {
                    return false;
                }
            }

            if ($questionId > 0 && !self::questionStillAcceptsAnswer($attempt, $quiz, $questionId)) {
                return false;
            }

            return true;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * The per-question "prevent backwards navigation" lock of the exercise runtime - read directly from the attempt's own tracking
     * fields, no quiz-runtime service needed.
     */
    private static function questionStillAcceptsAnswer(TrackEExercise $attempt, CQuiz $quiz, int $questionId): bool
    {
        $questionIds = self::parseIdList((string) $attempt->getDataTracking());

        if (1 === $quiz->getPreventBackwards() && [] !== $questionIds) {
            $index = array_search($questionId, $questionIds, true);
            if (false !== $index && $index < $attempt->getStepsCounter()) {
                return false;
            }
        }

        $blockedCategories = self::parseIdList((string) $attempt->getBlockedCategories());
        if ([] !== $blockedCategories) {
            $question = Database::getManager()->getRepository(CQuizQuestion::class)->find($questionId);
            if ($question instanceof CQuizQuestion) {
                foreach ($question->getCategories() as $category) {
                    if ($category instanceof CQuizQuestionCategory
                        && null !== $category->getIid()
                        && in_array((int) $category->getIid(), $blockedCategories, true)
                    ) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * @return array<int, int>
     */
    private static function parseIdList(string $value): array
    {
        if ('' === trim($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $id): int => (int) trim($id),
            explode(',', $value)
        )));
    }

    /**
     * Reduce a URL to scheme://host[:port], or '' when it is not an http(s) URL.
     */
    public static function extractUrlOrigin(string $url): string
    {
        $parts = parse_url($url);

        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) $parts['scheme']);

        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        $origin = $scheme.'://'.strtolower((string) $parts['host']);

        if (!empty($parts['port'])) {
            $origin .= ':'.(int) $parts['port'];
        }

        return $origin;
    }

    /**
     * Origins allowed as a remote fetch target: the configured document server only, compared
     * as a full origin (scheme+host+port) - a different port or scheme on the same host is a
     * DIFFERENT origin and must not be trusted.
     *
     * The document server legitimately lives on a private network in most installations, so the
     * control is an origin allowlist rather than a private-range block.
     */
    public static function isAllowedDownloadUrl(string $url, $appSettings): bool
    {
        $origin = self::extractUrlOrigin($url);

        if ('' === $origin) {
            return false;
        }

        $allowed = [];

        foreach ([
            $appSettings->getDocumentServerUrl(),
            method_exists($appSettings, 'getDocumentServerInternalUrl') ? $appSettings->getDocumentServerInternalUrl() : '',
        ] as $serverUrl) {
            $serverOrigin = self::extractUrlOrigin((string) $serverUrl);

            if ('' !== $serverOrigin) {
                $allowed[] = $serverOrigin;
            }
        }

        return in_array($origin, $allowed, true);
    }

    /**
     * Fetch remote binary data from an allowed document-server origin only, never following
     * redirects (a redirect could point somewhere outside the allowlist).
     */
    public static function fetchRemoteBinary(string $url, $appSettings): ?string
    {
        if (!self::isAllowedDownloadUrl($url, $appSettings)) {
            error_log('[Onlyoffice] Rejected download URL outside the document server origin: '.self::extractUrlOrigin($url));

            return null;
        }

        $verifyPeer = !self::sslVerificationIsExplicitlyDisabled($appSettings);
        $caBundle = $verifyPeer ? self::configuredCaBundle($appSettings) : null;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);

            if (false !== $ch) {
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 20);
                curl_setopt($ch, CURLOPT_TIMEOUT, 120);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifyPeer);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verifyPeer ? 2 : 0);
                if (null !== $caBundle) {
                    curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
                }

                $content = curl_exec($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = curl_error($ch);

                curl_close($ch);

                if (false !== $content && $httpCode >= 200 && $httpCode < 300) {
                    return (string) $content;
                }

                error_log('[Onlyoffice] cURL download failed: httpCode='.$httpCode.' error='.$error);
            }
        }

        $sslContext = [
            'verify_peer' => $verifyPeer,
            'verify_peer_name' => $verifyPeer,
        ];
        if (null !== $caBundle) {
            $sslContext['cafile'] = $caBundle;
        }

        $context = stream_context_create([
            'http' => [
                'follow_location' => 0,
                'timeout' => 120,
            ],
            'ssl' => $sslContext,
        ]);

        $content = @file_get_contents($url, false, $context);

        return false !== $content ? $content : null;
    }

    /**
     * An explicit, deliberate opt-out only - absent or falsy means verification stays ON.
     */
    private static function sslVerificationIsExplicitlyDisabled($appSettings): bool
    {
        if (!method_exists($appSettings, 'getSetting')) {
            return false;
        }

        $value = $appSettings->getSetting('onlyoffice_skip_ssl_verification');

        return in_array($value, ['1', 1, 'true', true, 'yes', 'on'], true);
    }

    private static function configuredCaBundle($appSettings): ?string
    {
        if (!method_exists($appSettings, 'getSetting')) {
            return null;
        }

        $path = $appSettings->getSetting('onlyoffice_document_server_ca_bundle');

        return (is_string($path) && '' !== $path && is_readable($path)) ? $path : null;
    }

    /**
     * Check that a file uses a format handled by ONLYOFFICE, so that the plugin
     * never creates or overwrites, for instance, a PHP script.
     */
    public static function isSupportedFormat(string $fileName): bool
    {
        $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));

        if (!preg_match('/^[a-z0-9]{1,10}$/', $extension)) {
            return false;
        }

        $formatsManager = new OnlyofficeFormatsManager();

        foreach ($formatsManager->getFormatsList() as $name => $format) {
            if ($extension === (string) $name || $extension === $format->getName()) {
                return true;
            }
        }

        return false;
    }
}
