<?php
/**
 * (c) Copyright Ascensio System SIA 2025.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * You may not use this file except in compliance with the License.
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

require_once __DIR__.'/../../main/inc/global.inc.php';

use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\AttemptFile;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use ChamiloSession as Session;

const ONLYOFFICE_EDITOR_LOG_ENABLED = false;

api_block_anonymous_users();

$plugin = OnlyofficePlugin::create();

$isEnabled = $plugin->isEnabledForCurrentAccessUrl();
if (!$isEnabled) {
    exit('Document server is not enabled.');
}

$appSettings = new OnlyofficeAppsettings($plugin);
$documentServerUrl = $appSettings->getDocumentServerUrl();
if (empty($documentServerUrl)) {
    exit('Document server is not configured.');
}

$docApiUrl = $appSettings->getDocumentServerApiUrl();
if (empty($docApiUrl)) {
    exit('Document server API URL is not configured.');
}

$isMetaRequest = isset($_GET['meta']) && '1' === (string) $_GET['meta'];
$docId = isset($_GET['docId']) ? (int) $_GET['docId'] : null;
$resourceNodeId = isset($_GET['resourceNodeId']) ? (int) $_GET['resourceNodeId'] : null;
$docPath = isset($_GET['doc']) ? urldecode((string) $_GET['doc']) : null;

$groupId = isset($_GET['groupId']) && !empty($_GET['groupId'])
    ? (int) $_GET['groupId']
    : (!empty($_GET['gid'])
        ? (int) $_GET['gid']
        : (!empty($_GET['gidReq']) ? (int) $_GET['gidReq'] : 0));

$userId = (int) api_get_user_id();
$userInfo = api_get_user_info($userId);
$sessionId = (int) api_get_session_id();
$courseId = (int) api_get_course_int_id();
$courseInfo = api_get_course_info();

if (empty($courseInfo)) {
    api_not_allowed(true);
}

// The editor issues signed download and save hashes, so the caller must be
// allowed inside the current course before any hash is built.
api_protect_course_script(true);

$courseCode = $courseInfo['code'];
$exerciseId = isset($_GET['exerciseId']) ? (int) $_GET['exerciseId'] : null;
$exeId = isset($_GET['exeId']) ? (int) $_GET['exeId'] : null;
$questionId = isset($_GET['questionId']) ? (int) $_GET['questionId'] : null;
$isReadOnly = isset($_GET['readOnly']) ? (int) $_GET['readOnly'] : null;
$forceEdit = isset($_GET['forceEdit']) && in_array(strtolower((string) $_GET['forceEdit']), ['1', 'true', 'yes', 'on'], true);
$origin = isset($_GET['origin']) ? strtolower(trim((string) $_GET['origin'])) : '';
$isEmbedded = isset($_GET['embedded']) && in_array(strtolower((string) $_GET['embedded']), ['1', 'true', 'yes', 'on'], true);
$isExercisePreview = isset($_GET['exercisePreview'])
    && in_array(strtolower((string) $_GET['exercisePreview']), ['1', 'true', 'yes', 'on'], true);
if ($isExercisePreview) {
    $isReadOnly = 1;
    $forceEdit = false;
}
$isLearnpathEmbedded = $isEmbedded || 'learnpath' === $origin;
$rawReturnUrl = isset($_GET['returnUrl']) ? urldecode((string) $_GET['returnUrl']) : '';
$returnUrl = resolveOnlyofficeEditorReturnUrl(
    $rawReturnUrl,
    isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : ''
);
$docInfo = null;
$fileId = null;
$fileUrl = null;
$callbackUrl = null;

$saveAsCsrfToken = '';
if (!$isMetaRequest) {
    $saveAsCsrfToken = bin2hex(random_bytes(32));
    Session::write('onlyoffice_saveas_csrf_token', $saveAsCsrfToken);
}

$jwtManager = new OnlyofficeJwtManager($appSettings);

onlyofficeEditorLog('DEBUG', 'Editor entry', [
    'docId' => $docId,
    'resourceNodeId' => $resourceNodeId,
    'docPath' => $docPath,
    'courseId' => $courseId,
    'courseCode' => $courseCode,
    'sessionId' => $sessionId,
    'groupId' => $groupId,
    'userId' => $userId,
    'readOnly' => $isReadOnly,
    'forceEdit' => $forceEdit,
    'exerciseId' => $exerciseId,
    'exeId' => $exeId,
    'questionId' => $questionId,
    'meta' => $isMetaRequest,
    'returnUrl' => $returnUrl,
    'origin' => $origin,
    'embedded' => $isEmbedded,
    'exercisePreview' => $isExercisePreview,
    'learnpathEmbedded' => $isLearnpathEmbedded,
]);

if (!empty($resourceNodeId)) {
    $isOwnStudentAttemptFile = false;
    if ($isExercisePreview || empty($exeId)) {
        $canOpenResourceNode = userCanManageExerciseQuestionResourceNodeForOnlyofficeEditor(
            $resourceNodeId,
            (int) $exerciseId,
            (int) $questionId
        );
    } else {
        $canOpenResourceNode = userCanOpenExerciseResourceNodeForOnlyofficeEditor(
            $resourceNodeId,
            (int) $exerciseId,
            (int) $exeId,
            (int) $questionId,
            $userId
        );
        // The student's own attempt file: whether it may be edited is NOT the caller's call (see
        // $canEdit below), only whether it may be opened at all.
        $isOwnStudentAttemptFile = $canOpenResourceNode;

        if (!$canOpenResourceNode && !empty($isReadOnly)) {
            $canOpenResourceNode = userCanReviewExerciseResourceNodeForOnlyofficeEditor(
                $resourceNodeId,
                (int) $exerciseId,
                (int) $exeId,
                (int) $questionId
            );
        }
    }

    if (!$canOpenResourceNode) {
        onlyofficeEditorLog('ERROR', 'Resource node access was rejected for the exercise editor', [
            'resourceNodeId' => $resourceNodeId,
            'exerciseId' => $exerciseId,
            'exeId' => $exeId,
            'questionId' => $questionId,
            'userId' => $userId,
            'exercisePreview' => $isExercisePreview,
        ]);
        api_not_allowed(true);
    }

    // Access was granted above; saving needs more than viewing (the reviewer and the preview are
    // read-only). For the student's OWN attempt file, editability is derived from the attempt's
    // own state (still incomplete, still within its time window) - never from the caller-supplied
    // readOnly GET parameter, which a student could simply omit to reopen and overwrite an
    // already-graded answer file.
    $canEdit = $isOwnStudentAttemptFile
        ? OnlyofficeTools::exerciseAttemptIsStillEditable((int) $exeId)
        : (empty($isReadOnly) && !$isExercisePreview);

    $resolvedC2 = resolveResourceNodeSourceFromC2ForEditor($resourceNodeId);
    if (null !== $resolvedC2) {
        $fileId = 'rn'.$resourceNodeId;
        $versionToken = $resolvedC2['versionToken'];

        $downloadPayload = [
            'type' => 'download',
            'courseId' => $courseId,
            'userId' => $userId,
            'resourceNodeId' => $resourceNodeId,
            'sessionId' => $sessionId,
            'canEdit' => $canEdit,
        ];

        $trackPayload = [
            'type' => 'track',
            'courseId' => $courseId,
            'userId' => $userId,
            'resourceNodeId' => $resourceNodeId,
            'sessionId' => $sessionId,
            'canEdit' => $canEdit,
        ];

        if (!empty($groupId)) {
            $downloadPayload['groupId'] = $groupId;
            $trackPayload['groupId'] = $groupId;
        }

        if ($isExercisePreview) {
            $trackPayload['exercisePreview'] = 1;
        }
        if (!empty($isReadOnly)) {
            $trackPayload['readOnly'] = 1;
        }
        if ($isOwnStudentAttemptFile) {
            // So callback.php can re-check, at save time, that the attempt is STILL editable -
            // the hash's own canEdit claim only reflects the attempt's state when it was issued.
            $trackPayload['exeId'] = (int) $exeId;
        }

        $downloadHash = $jwtManager->getHash($downloadPayload);
        $trackHash = $jwtManager->getHash($trackPayload);

        $fileUrl = appendVersionTokenToUrl(
            api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/callback.php?hash='.$downloadHash,
            $versionToken
        );

        $callbackUrl = appendVersionTokenToUrl(
            api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/callback.php?hash='.$trackHash,
            $versionToken
        );

        $docInfo = [
            'iid' => null,
            'id' => null,
            'c_id' => $courseId,
            'path' => $resolvedC2['storagePath'],
            'comment' => null,
            'title' => $resolvedC2['title'],
            'filetype' => 'file',
            'size' => $resolvedC2['size'],
            'readonly' => (int) $isReadOnly,
            'session_id' => $sessionId,
            'url' => api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/editor.php?resourceNodeId='.$resourceNodeId
                .($exerciseId ? '&exerciseId='.$exerciseId : '')
                .($exeId ? '&exeId='.$exeId : '')
                .($questionId ? '&questionId='.$questionId : '')
                .($isReadOnly ? '&readOnly='.$isReadOnly : '')
                .($groupId ? '&groupId='.$groupId : '')
                .($forceEdit ? '&forceEdit=true' : '')
                .($origin ? '&origin='.rawurlencode($origin) : '')
                .($isEmbedded ? '&embedded=1' : '')
                .($isExercisePreview ? '&exercisePreview=1' : '')
                .($returnUrl ? '&returnUrl='.rawurlencode($returnUrl) : ''),
            'document_url' => $callbackUrl,
            'direct_url' => $fileUrl,
            'basename' => basename((string) $resolvedC2['title']),
            'parent_id' => 0,
            'legacy_parent_id' => 0,
            'parents' => [],
            'forceEdit' => $forceEdit,
            'exercise_id' => $exerciseId,
            'creator_id' => $resolvedC2['creatorId'],
            'resource_node_id' => $resolvedC2['resourceNodeId'],
            'resource_file_id' => $resolvedC2['resourceFileId'],
            'version_token' => $versionToken,
            'return_url' => $returnUrl,
            'origin' => $origin,
            'embedded' => $isEmbedded,
        ];

        onlyofficeEditorLog('DEBUG', 'Resolved C2 resource node for exercise', [
            'resourceNodeId' => $resourceNodeId,
            'title' => $resolvedC2['title'],
            'storagePath' => $resolvedC2['storagePath'],
            'versionToken' => $versionToken,
        ]);
    }
} elseif (!empty($docPath)) {
    $resolvedDocPath = resolveOnlyofficeEditorDocPath($docPath);
    if (null === $resolvedDocPath) {
        onlyofficeEditorLog('ERROR', 'Invalid document path', [
            'docPath' => $docPath,
        ]);
        exit('Error: Document not found.');
    }

    // The path comes from the request: it may only address a document of the ONLYOFFICE directory
    // of the current course, in a format handled by the editor, and an answer only belongs to the
    // user who submitted it.
    $safeDocPath = OnlyofficeTools::getSafeExercisePath($resolvedDocPath['relativePath'], $courseInfo);
    if (null === $safeDocPath
        || !OnlyofficeTools::isSupportedFormat($safeDocPath)
        || !OnlyofficeTools::isAllowedToUseExercisePath($safeDocPath)
    ) {
        onlyofficeEditorLog('ERROR', 'Document path not allowed', [
            'docPath' => $docPath,
        ]);
        api_not_allowed(true);
    }

    $docPath = $safeDocPath;
    $filePath = realpath(api_get_path(SYS_COURSE_PATH).$safeDocPath);

    // Without an attempt the editor opens the document attached to the question:
    // only the course managers may overwrite it.
    $canEdit = !empty($exeId) || api_is_allowed_to_edit(true, true);
    if (!$canEdit) {
        $isReadOnly = 1;
    }

    $extension = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
    $newDocPath = $docPath;
    $userFilePath = $filePath;

    if ($exeId) {
        $newDocPath = api_get_course_path()."/exercises/onlyoffice/{$exerciseId}/{$questionId}/{$userId}/response_{$exeId}.{$extension}";
        $userFilePath = api_get_path(SYS_COURSE_PATH).$newDocPath;

        if (!file_exists($userFilePath)) {
            if (!is_dir(dirname($userFilePath))) {
                mkdir(dirname($userFilePath), 0775, true);
            }

            if (!copy($filePath, $userFilePath)) {
                exit('Error: Failed to create a document copy.');
            }
        }
    }

    $fileId = basename($newDocPath);
    $versionToken = buildOnlyofficeVersionTokenFromFile($userFilePath, $newDocPath);

    $downloadPayload = [
        'type' => 'download',
        'doctype' => 'exercise',
        'docPath' => $newDocPath,
        'courseId' => $courseId,
        'userId' => $userId,
        'docId' => $fileId,
        'sessionId' => $sessionId,
        'canEdit' => $canEdit,
    ];

    $trackPayload = [
        'type' => 'track',
        'doctype' => 'exercise',
        'docPath' => $newDocPath,
        'courseId' => $courseId,
        'userId' => $userId,
        'docId' => $fileId,
        'sessionId' => $sessionId,
        'canEdit' => $canEdit,
    ];

    if (!empty($groupId)) {
        $downloadPayload['groupId'] = $groupId;
        $trackPayload['groupId'] = $groupId;
    }

    $downloadHash = $jwtManager->getHash($downloadPayload);
    $trackHash = $jwtManager->getHash($trackPayload);

    $fileUrl = appendVersionTokenToUrl(
        api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/callback.php?hash='.$downloadHash,
        $versionToken
    );

    $callbackUrl = appendVersionTokenToUrl(
        api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/callback.php?hash='.$trackHash,
        $versionToken
    );

    $docInfo = [
        'iid' => null,
        'id' => null,
        'c_id' => $courseId,
        'path' => $newDocPath,
        'comment' => null,
        'title' => basename($userFilePath),
        'filetype' => 'file',
        'size' => (int) filesize($userFilePath),
        'readonly' => (int) $isReadOnly,
        'session_id' => $sessionId,
        'url' => api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/editor.php?doc='.urlencode($newDocPath)
            .($exeId ? '&exeId='.$exeId : '')
            .($exerciseId ? '&exerciseId='.$exerciseId : '')
            .($questionId ? '&questionId='.$questionId : '')
            .($isReadOnly ? '&readOnly='.$isReadOnly : '')
            .($groupId ? '&groupId='.$groupId : '')
            .($forceEdit ? '&forceEdit=true' : '')
            .($origin ? '&origin='.rawurlencode($origin) : '')
            .($isEmbedded ? '&embedded=1' : '')
            .($returnUrl ? '&returnUrl='.rawurlencode($returnUrl) : ''),
        'document_url' => $callbackUrl,
        'direct_url' => $fileUrl,
        'basename' => basename($userFilePath),
        'parent_id' => 0,
        'parents' => [],
        'forceEdit' => $forceEdit,
        'exercise_id' => $exerciseId,
        'creator_id' => $userId,
        'version_token' => $versionToken,
        'return_url' => $returnUrl,
        'origin' => $origin,
        'embedded' => $isEmbedded,
    ];

    onlyofficeEditorLog('DEBUG', 'Resolved direct path document', [
        'fileId' => $fileId,
        'path' => $newDocPath,
        'versionToken' => $versionToken,
    ]);
} elseif (!empty($docId)) {
    // The document id comes from the request, so it must belong to the course
    // the caller was authorized for.
    if (!documentBelongsToCourseForOnlyofficeEditor($docId, $courseId)) {
        onlyofficeEditorLog('ERROR', 'Document does not belong to the current course', [
            'docId' => $docId,
            'courseId' => $courseId,
        ]);
        api_not_allowed(true);
    }

    $resolvedC2 = resolveDocumentSourceFromC2ForEditor($docId);

    if (null !== $resolvedC2) {
        // The user must be allowed to see the document, and to edit it to be given a saving hash.
        $c2Access = getOnlyofficeEditorDocumentAccess((int) $resolvedC2['resourceNodeId'], $courseId);
        if (!$c2Access['view']) {
            onlyofficeEditorLog('ERROR', 'Document not accessible', ['docId' => $docId]);
            api_not_allowed(true);
        }

        $canEdit = $c2Access['edit'];
        if (!$canEdit) {
            $isReadOnly = 1;
        }

        $fileId = $docId;
        $versionToken = $resolvedC2['versionToken'];

        $downloadPayload = [
            'type' => 'download',
            'courseId' => $courseId,
            'userId' => $userId,
            'docId' => $docId,
            'sessionId' => $sessionId,
            'canEdit' => $canEdit,
        ];

        $trackPayload = [
            'type' => 'track',
            'courseId' => $courseId,
            'userId' => $userId,
            'docId' => $docId,
            'sessionId' => $sessionId,
            'canEdit' => $canEdit,
        ];

        if (!empty($groupId)) {
            $downloadPayload['groupId'] = $groupId;
            $trackPayload['groupId'] = $groupId;
        }

        $downloadHash = $jwtManager->getHash($downloadPayload);
        $trackHash = $jwtManager->getHash($trackPayload);

        $fileUrl = appendVersionTokenToUrl(
            api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/callback.php?hash='.$downloadHash,
            $versionToken
        );

        $callbackUrl = appendVersionTokenToUrl(
            api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/callback.php?hash='.$trackHash,
            $versionToken
        );

        $docInfo = [
            'iid' => $docId,
            'id' => $docId,
            'c_id' => $courseId,
            'path' => $resolvedC2['storagePath'],
            'comment' => $resolvedC2['comment'],
            'title' => $resolvedC2['title'],
            'filetype' => 'file',
            'size' => $resolvedC2['size'],
            'readonly' => (int) $isReadOnly,
            'session_id' => $sessionId,
            'url' => api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/editor.php?docId='.$docId
                .($isReadOnly ? '&readOnly='.$isReadOnly : '')
                .($groupId ? '&groupId='.$groupId : '')
                .($forceEdit ? '&forceEdit=true' : '')
                .($origin ? '&origin='.rawurlencode($origin) : '')
                .($isEmbedded ? '&embedded=1' : '')
                .($isExercisePreview ? '&exercisePreview=1' : '')
                .($returnUrl ? '&returnUrl='.rawurlencode($returnUrl) : ''),
            'document_url' => $callbackUrl,
            'direct_url' => $fileUrl,
            'basename' => basename((string) $resolvedC2['title']),
            'parent_id' => $resolvedC2['parentId'],
            'legacy_parent_id' => 0,
            'parents' => [],
            'forceEdit' => $forceEdit,
            'exercise_id' => $exerciseId,
            'creator_id' => $resolvedC2['creatorId'],
            'resource_node_id' => $resolvedC2['resourceNodeId'],
            'resource_file_id' => $resolvedC2['resourceFileId'],
            'version_token' => $versionToken,
            'return_url' => $returnUrl,
            'origin' => $origin,
            'embedded' => $isEmbedded,
        ];

        onlyofficeEditorLog('DEBUG', 'Resolved C2 document', [
            'docId' => $docId,
            'title' => $resolvedC2['title'],
            'resourceNodeId' => $resolvedC2['resourceNodeId'],
            'resourceFileId' => $resolvedC2['resourceFileId'],
            'storagePath' => $resolvedC2['storagePath'],
            'versionToken' => $versionToken,
        ]);
    } else {
        $docInfo = DocumentManager::get_document_data_by_id($docId, $courseCode, false, $sessionId);

        if ($docInfo) {
            $canEdit = api_is_allowed_to_edit(true, true);
            if (!$canEdit) {
                $isReadOnly = 1;
            }

            $fileId = $docId;

            if (!isset($docInfo['forceEdit'])) {
                $docInfo['forceEdit'] = $forceEdit;
            }

            $versionToken = buildOnlyofficeVersionTokenFromLegacyDocInfo($docInfo, (string) $docId);

            $downloadPayload = [
                'type' => 'download',
                'courseId' => $courseId,
                'userId' => $userId,
                'docId' => $docId,
                'sessionId' => $sessionId,
                'canEdit' => $canEdit,
            ];

            $trackPayload = [
                'type' => 'track',
                'courseId' => $courseId,
                'userId' => $userId,
                'docId' => $docId,
                'sessionId' => $sessionId,
                'canEdit' => $canEdit,
            ];

            if (!empty($groupId)) {
                $downloadPayload['groupId'] = $groupId;
                $trackPayload['groupId'] = $groupId;
            }

            $downloadHash = $jwtManager->getHash($downloadPayload);
            $trackHash = $jwtManager->getHash($trackPayload);

            $fileUrl = appendVersionTokenToUrl(
                api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/callback.php?hash='.$downloadHash,
                $versionToken
            );

            $callbackUrl = appendVersionTokenToUrl(
                api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/callback.php?hash='.$trackHash,
                $versionToken
            );

            $docInfo['legacy_parent_id'] = (int) ($docInfo['parent_id'] ?? 0);
            $docInfo['parent_id'] = 0;
            $docInfo['direct_url'] = $fileUrl;
            $docInfo['document_url'] = $callbackUrl;
            $docInfo['version_token'] = $versionToken;
            $docInfo['return_url'] = $returnUrl;
            $docInfo['origin'] = $origin;
            $docInfo['embedded'] = $isEmbedded;
            $docInfo['url'] = api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/editor.php?docId='.$docId
                .($isReadOnly ? '&readOnly='.$isReadOnly : '')
                .($groupId ? '&groupId='.$groupId : '')
                .($forceEdit ? '&forceEdit=true' : '')
                .($origin ? '&origin='.rawurlencode($origin) : '')
                .($isEmbedded ? '&embedded=1' : '')
                .($returnUrl ? '&returnUrl='.rawurlencode($returnUrl) : '');

            onlyofficeEditorLog('DEBUG', 'Resolved legacy document', [
                'docId' => $docId,
                'absolutePath' => $docInfo['absolute_path'] ?? '',
                'versionToken' => $versionToken,
            ]);
        }
    }
}

if (empty($docInfo) || empty($fileId)) {
    onlyofficeEditorLog('ERROR', 'Document not found', [
        'docId' => $docId,
        'resourceNodeId' => $resourceNodeId,
        'docPath' => $docPath,
    ]);
    exit('Error: Document not found.');
}

if ($forceEdit) {
    $docInfo['forceEdit'] = true;
}

$documentManager = new OnlyofficeDocumentManager($appSettings, $docInfo);
$extension = strtolower((string) $documentManager->getExt((string) $documentManager->getDocInfo('title')));
$docType = $documentManager->getDocType($extension);

$editorReadOnly = shouldOpenOnlyofficeInReadOnlyMode(
    $extension,
    $isReadOnly,
    $forceEdit,
    $exeId
);

$fileIdentifier = $docId ? (string) $docId : (!empty($resourceNodeId) ? 'rn'.(string) $resourceNodeId : md5((string) $docPath));
$versionToken = (string) ($docInfo['version_token'] ?? buildOnlyofficeVersionTokenFromLegacyDocInfo($docInfo, $fileIdentifier));
$runtimeIdentifier = buildOnlyofficeRuntimeFileIdentifier($fileIdentifier, $versionToken);
$runtimeKey = buildOnlyofficeRuntimeDocumentKey($fileIdentifier, $courseCode, $docInfo, $versionToken);
$documentIdentity = buildOnlyofficeDocumentIdentity($courseId, $sessionId, $groupId, $fileIdentifier);
$metaUrl = buildOnlyofficeMetaUrl(
    $courseId,
    $sessionId,
    $docId,
    $resourceNodeId,
    $docPath,
    $groupId,
    $exerciseId,
    $exeId,
    $questionId,
    $isReadOnly,
    $forceEdit,
    $returnUrl,
    $origin,
    $isEmbedded,
    $isExercisePreview
);

$fileUrl = $fileUrl ?? $documentManager->getFileUrl($runtimeIdentifier);

if (!empty($appSettings->getStorageUrl()) && !empty($fileUrl)) {
    $fileUrl = str_replace(api_get_path(WEB_PATH), $appSettings->getStorageUrl(), $fileUrl);
    if (!empty($callbackUrl)) {
        $callbackUrl = str_replace(api_get_path(WEB_PATH), $appSettings->getStorageUrl(), $callbackUrl);
    }
}

$configService = new OnlyofficeConfigService($appSettings, $jwtManager, $documentManager);
$editorsMode = $configService->getEditorsMode();

$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
$config = $configService->createConfig($runtimeIdentifier, $editorsMode, $userAgent);
$config = onlyofficeEditorConfigToArray($config);

if (empty($config) || !is_array($config)) {
    onlyofficeEditorLog('ERROR', 'Failed to generate editor configuration');
    exit('Error: Failed to generate the configuration for ONLYOFFICE.');
}

if (!isset($config['document']) || !is_array($config['document'])) {
    $config['document'] = [];
}

if (!isset($config['editorConfig']) || !is_array($config['editorConfig'])) {
    $config['editorConfig'] = [];
}

if (!isset($config['document']['permissions']) || !is_array($config['document']['permissions'])) {
    $config['document']['permissions'] = [];
}

if (!isset($config['editorConfig']['customization']) || !is_array($config['editorConfig']['customization'])) {
    $config['editorConfig']['customization'] = [];
}

$config['document']['url'] = $fileUrl;
$config['document']['title'] = (string) ($docInfo['title'] ?? basename((string) ($docInfo['path'] ?? 'document')));
$config['document']['key'] = $runtimeKey;
$config['document']['fileType'] = $extension;
$config['documentType'] = $docType;

$config['editorConfig']['callbackUrl'] = $callbackUrl;
$config['editorConfig']['mode'] = $editorReadOnly ? 'view' : 'edit';

$config['document']['permissions']['edit'] = !$editorReadOnly;
$config['document']['permissions']['review'] = !$editorReadOnly;
$config['document']['permissions']['comment'] = true;
$config['document']['permissions']['download'] = true;
$config['document']['permissions']['print'] = true;
$config['document']['permissions']['copy'] = true;

$config['editorConfig']['customization']['autosave'] = true;
$config['editorConfig']['customization']['forcesave'] = true;
$config['width'] = '100%';
$config['height'] = '100%';

if ($isLearnpathEmbedded) {
    if (isset($config['editorConfig']['customization']['goback'])) {
        unset($config['editorConfig']['customization']['goback']);
    }

    $config['editorConfig']['customization']['close'] = [
        'visible' => false,
    ];
} else {
    if (!isset($config['editorConfig']['customization']['goback']) || !is_array($config['editorConfig']['customization']['goback'])) {
        $config['editorConfig']['customization']['goback'] = [];
    }

    $config['editorConfig']['customization']['close'] = [
        'visible' => true,
    ];

    if ('' !== $returnUrl) {
        $config['editorConfig']['customization']['goback']['url'] = $returnUrl;
        $config['editorConfig']['customization']['goback']['blank'] = false;
    }
}

$config = refreshOnlyofficeEditorToken($config, $jwtManager, $appSettings);

if ($isMetaRequest) {
    sendOnlyofficeEditorNoCacheHeaders();
    @header('Content-Type: application/json');

    echo json_encode([
        'status' => 'ok',
        'docId' => $docId,
        'fileIdentifier' => $fileIdentifier,
        'documentIdentity' => $documentIdentity,
        'versionToken' => $versionToken,
        'key' => $runtimeKey,
        'readonly' => $editorReadOnly,
        'extension' => $extension,
        'size' => (int) ($docInfo['size'] ?? 0),
        'config' => $config,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    exit;
}

$isMobileAgent = $configService->isMobileAgent($userAgent);
$langCode = $configService->getLang();
$editorContainerId = 'iframeEditor';
$editorShellId = 'onlyofficeEditorShell';

onlyofficeEditorLog('DEBUG', 'Final config summary', [
    'docId' => (string) ($docId ?? 0),
    'key' => $config['document']['key'] ?? '',
    'fileUrl' => $config['document']['url'] ?? '',
    'callbackUrl' => $config['editorConfig']['callbackUrl'] ?? '',
    'readonly' => $editorReadOnly,
    'versionToken' => $versionToken,
    'extension' => $extension,
    'jwtTokenPresent' => !empty($config['token']),
    'metaUrl' => $metaUrl,
    'returnUrl' => $returnUrl,
    'origin' => $origin,
    'embedded' => $isEmbedded,
    'exercisePreview' => $isExercisePreview,
    'learnpathEmbedded' => $isLearnpathEmbedded,
]);

sendOnlyofficeEditorNoCacheHeaders();

$hideChamiloLayout = $isLearnpathEmbedded
    || (isset($_GET['nh']) && '1' === (string) $_GET['nh']);

if ($hideChamiloLayout) {
    ?>
    <!DOCTYPE html>
    <html lang="<?php echo htmlspecialchars((string) $langCode, ENT_QUOTES, 'UTF-8'); ?>">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>ONLYOFFICE</title>
        <style>
            html,
            body {
                width: 100%;
                height: 100%;
                margin: 0;
                padding: 0;
            }

            #<?php echo $editorShellId; ?> {
                position: relative;
                width: 100%;
                height: 100vh;
                min-height: 100%;
                overflow: hidden;
            }

            #<?php echo $editorShellId; ?> #<?php echo $editorContainerId; ?>,
            #<?php echo $editorShellId; ?> iframe {
                display: block !important;
                width: 100% !important;
                height: 100% !important;
                min-height: 100% !important;
                max-height: none !important;
                border: 0 !important;
            }

            body {
                overflow: hidden;
                background: #ffffff;
                font-family: Arial, sans-serif;
            }
        </style>
        <script type="text/javascript" src="<?php echo htmlspecialchars((string) $docApiUrl, ENT_QUOTES, 'UTF-8'); ?>"></script>
    </head>
    <body>
    <?php
} else {
    Display::display_header($plugin->get_lang('openByOnlyoffice'));
    ?>
    <style>
        #<?php echo $editorShellId; ?> {
            position: relative;
            width: 100%;
            min-height: 760px;
            overflow: hidden;
        }

        #<?php echo $editorShellId; ?> #<?php echo $editorContainerId; ?>,
        #<?php echo $editorShellId; ?> iframe {
            display: block !important;
            width: 100% !important;
            height: 100% !important;
            min-height: 760px !important;
            max-height: none !important;
            border: 0 !important;
        }
    </style>
    <script type="text/javascript" src="<?php echo htmlspecialchars((string) $docApiUrl, ENT_QUOTES, 'UTF-8'); ?>"></script>
    <?php
}
?>
    <div id="<?php echo $editorShellId; ?>">
        <div id="<?php echo $editorContainerId; ?>"></div>
    </div>

    <script type="text/javascript">
        (function () {
            const config = <?php echo json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
            const errorPage = <?php echo json_encode(api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/error.php'); ?>;
            const saveAsUrl = <?php echo json_encode(api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/ajax/saveas.php'); ?>;
            const folderId = <?php echo json_encode((int) ($docInfo['legacy_parent_id'] ?? 0)); ?>;
            const parentResourceNodeId = <?php echo json_encode((int) ($docInfo['parent_id'] ?? 0)); ?>;
            const sessionId = <?php echo json_encode((int) $sessionId); ?>;
            const courseId = <?php echo json_encode((int) $courseId); ?>;
            const groupId = <?php echo json_encode((int) $groupId); ?>;
            const editorContainerId = <?php echo json_encode($editorContainerId); ?>;
            const editorShellId = <?php echo json_encode($editorShellId); ?>;
            const isMobileAgent = <?php echo json_encode((bool) $isMobileAgent); ?>;
            const debugEnabled = <?php echo json_encode((bool) ONLYOFFICE_EDITOR_LOG_ENABLED); ?>;
            const saveAsCsrfToken = <?php echo json_encode($saveAsCsrfToken); ?>;
            const safeReturnUrl = <?php echo json_encode($returnUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
            const isEmbeddedEditor = <?php echo json_encode((bool) $isLearnpathEmbedded); ?>;
            const fallbackHomeUrl = <?php echo json_encode(api_get_path(WEB_PATH), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
            const refreshConfigUrl = <?php echo json_encode($metaUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
            const documentIdentity = <?php echo json_encode($documentIdentity, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
            let currentDocumentKey = String(config && config.document ? config.document.key || "" : "");
            let refreshFileInProgress = false;

            const isEditableMode = !!(
                config &&
                config.editorConfig &&
                config.editorConfig.mode === "edit"
            );

            function debugLog() {
                if (!debugEnabled) {
                    return;
                }

                const args = Array.prototype.slice.call(arguments);
                console.log.apply(console, args);
            }

            function getEditorHeight() {
                const shell = document.getElementById(editorShellId);
                if (!shell) {
                    return 760;
                }

                if (isEmbeddedEditor) {
                    return Math.max(1, window.innerHeight || document.documentElement.clientHeight || 1);
                }

                const top = Math.max(0, shell.getBoundingClientRect().top);
                const remainingViewportHeight = window.innerHeight - top - 8;
                const preferredViewportHeight = Math.round(window.innerHeight * 0.86);

                return Math.max(760, remainingViewportHeight, preferredViewportHeight);
            }

            function forceEditorDimensions() {
                const shell = document.getElementById(editorShellId);
                if (!shell) {
                    return;
                }

                const editorHeight = getEditorHeight();
                const heightValue = isEmbeddedEditor ? "100%" : editorHeight + "px";

                if (isEmbeddedEditor) {
                    shell.style.setProperty("height", "100vh", "important");
                    shell.style.setProperty("min-height", "100%", "important");
                } else {
                    shell.style.setProperty("height", editorHeight + "px", "important");
                    shell.style.setProperty("min-height", "760px", "important");
                }

                shell.style.setProperty("width", "100%", "important");
                shell.style.setProperty("max-height", "none", "important");

                const elements = shell.querySelectorAll("#" + editorContainerId + ", iframe");
                elements.forEach(function (element) {
                    element.style.setProperty("display", "block", "important");
                    element.style.setProperty("width", "100%", "important");
                    element.style.setProperty("height", heightValue, "important");
                    element.style.setProperty("min-height", isEmbeddedEditor ? "100%" : "760px", "important");
                    element.style.setProperty("max-height", "none", "important");
                    element.style.setProperty("border", "0", "important");
                });
            }

            function scheduleEditorDimensionSync() {
                [0, 50, 150, 300, 750, 1500].forEach(function (delay) {
                    window.setTimeout(forceEditorDimensions, delay);
                });
            }

            function getNavigationType() {
                try {
                    const entries = performance.getEntriesByType("navigation");
                    if (entries && entries.length > 0 && entries[0].type) {
                        return entries[0].type;
                    }

                    if (performance.navigation) {
                        if (performance.navigation.type === 1) {
                            return "reload";
                        }

                        if (performance.navigation.type === 0) {
                            return "navigate";
                        }
                    }
                } catch (error) {
                    debugLog("ONLYOFFICE failed to detect navigation type", error);
                }

                return "unknown";
            }

            function leaveEditorSafely() {
                if (isEmbeddedEditor) {
                    if (safeReturnUrl && window.top && window.top !== window) {
                        window.top.location.href = safeReturnUrl;
                        return;
                    }

                    return;
                }

                if (safeReturnUrl) {
                    window.location.href = safeReturnUrl;
                    return;
                }

                if (window.history.length > 1) {
                    window.history.back();
                    return;
                }

                if (document.referrer && document.referrer !== window.location.href) {
                    window.location.href = document.referrer;
                    return;
                }

                window.location.href = fallbackHomeUrl;
            }

            function handleUnsafeReload() {
                alert("Refreshing the editor while the document session is still open is not supported. You will return to a safe page so the document can be reopened correctly.");
                leaveEditorSafely();
            }

            function onAppReady() {
                forceEditorDimensions();
                debugLog("ONLYOFFICE editor ready");
            }

            function onDocumentReady() {
                debugLog("ONLYOFFICE document ready");
            }

            function onDocumentStateChange(event) {
                debugLog("ONLYOFFICE document state changed", event);
            }

            function onError(event) {
                debugLog("ONLYOFFICE editor error", event);
            }

            function onRequestSaveAs(event) {
                const payload = {
                    title: event.data.title,
                    url: event.data.url,
                    folderId: folderId,
                    parentResourceNodeId: parentResourceNodeId,
                    sessionId: sessionId,
                    courseId: courseId,
                    groupId: groupId
                };

                fetch(saveAsUrl, {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-Onlyoffice-CSRF-Token": saveAsCsrfToken
                    },
                    body: JSON.stringify(payload)
                })
                    .then(function (response) {
                        return response.json();
                    })
                    .then(function (response) {
                        if (response && response.error) {
                            console.error("ONLYOFFICE save-as error:", response.error);
                        }
                    })
                    .catch(function (error) {
                        console.error("ONLYOFFICE save-as request failed:", error);
                    });
            }

            function onRequestEditRights() {
                const url = new URL(window.location.href);
                url.searchParams.set("forceEdit", "true");
                window.location.href = url.toString();
            }

            function onRequestClose() {
                leaveEditorSafely();
            }

            function waitForOnlyofficeRefresh(delay) {
                return new Promise(function (resolve) {
                    window.setTimeout(resolve, delay);
                });
            }

            function loadOnlyofficeRefreshConfig(attempt) {
                const maxAttempts = 8;
                const retryDelay = 500;

                return fetch(refreshConfigUrl, {
                    method: "GET",
                    credentials: "same-origin",
                    cache: "no-store",
                    headers: {
                        "Accept": "application/json",
                        "X-Requested-With": "XMLHttpRequest"
                    }
                })
                    .then(function (response) {
                        if (!response.ok) {
                            throw new Error("Refresh metadata request failed with HTTP " + response.status);
                        }

                        return response.json();
                    })
                    .then(function (payload) {
                        if (!payload || payload.status !== "ok" || !payload.config) {
                            throw new Error("Refresh metadata response is invalid");
                        }

                        if (String(payload.documentIdentity || "") !== documentIdentity) {
                            throw new Error("Refresh metadata belongs to a different document");
                        }

                        const nextKey = String(
                            payload.config && payload.config.document
                                ? payload.config.document.key || ""
                                : ""
                        );

                        if (!nextKey) {
                            throw new Error("Refresh metadata does not contain a document key");
                        }

                        if (nextKey === currentDocumentKey) {
                            if (attempt < maxAttempts - 1) {
                                return waitForOnlyofficeRefresh(retryDelay).then(function () {
                                    return loadOnlyofficeRefreshConfig(attempt + 1);
                                });
                            }

                            throw new Error("The saved document version is not available yet");
                        }

                        return {
                            config: payload.config,
                            key: nextKey
                        };
                    });
            }

            function onRequestRefreshFile() {
                if (refreshFileInProgress) {
                    return;
                }

                if (!refreshConfigUrl) {
                    console.error("ONLYOFFICE refresh configuration URL is not available.");
                    return;
                }

                refreshFileInProgress = true;

                loadOnlyofficeRefreshConfig(0)
                    .then(function (refreshData) {
                        if (!window.docEditor || typeof window.docEditor.refreshFile !== "function") {
                            throw new Error("ONLYOFFICE refreshFile API is not available");
                        }

                        window.docEditor.refreshFile(refreshData.config);
                        currentDocumentKey = refreshData.key;
                        debugLog("ONLYOFFICE document version refreshed", currentDocumentKey);
                    })
                    .catch(function (error) {
                        console.error("ONLYOFFICE document refresh failed:", error);
                        handleUnsafeReload();
                    })
                    .then(function () {
                        refreshFileInProgress = false;
                    });
            }

            function onOutdatedVersion() {
                if (window.docEditor && typeof window.docEditor.refreshFile === "function") {
                    onRequestRefreshFile();
                    return;
                }

                handleUnsafeReload();
            }

            function checkDocsVersion() {
                if (typeof DocsAPI === "undefined" || !DocsAPI.DocEditor || typeof DocsAPI.DocEditor.version !== "function") {
                    console.error("ONLYOFFICE DocsAPI is not available.");
                    return false;
                }

                const docsVersion = DocsAPI.DocEditor.version().split(".");
                const major = parseInt(docsVersion[0] || "0", 10);
                const minor = parseInt(docsVersion[1] || "0", 10);

                if ((config.document && config.document.fileType === "pdf") && major < 8) {
                    window.location.href = errorPage + "?status=1";
                    return false;
                }

                if (major < 6 || (major === 6 && minor === 0)) {
                    window.location.href = errorPage + "?status=2";
                    return false;
                }

                return true;
            }

            function connectEditor() {
                if (!checkDocsVersion()) {
                    return;
                }

                const navigationType = getNavigationType();
                debugLog("ONLYOFFICE navigation type", navigationType);

                if (isEditableMode && navigationType === "reload") {
                    handleUnsafeReload();
                    return;
                }

                config.events = {
                    onAppReady: onAppReady,
                    onDocumentReady: onDocumentReady,
                    onDocumentStateChange: onDocumentStateChange,
                    onError: onError,
                    onRequestSaveAs: onRequestSaveAs,
                    onRequestEditRights: onRequestEditRights,
                    onRequestClose: onRequestClose,
                    onRequestRefreshFile: onRequestRefreshFile,
                    onOutdatedVersion: onOutdatedVersion
                };

                forceEditorDimensions();
                window.docEditor = new DocsAPI.DocEditor(editorContainerId, config);
                scheduleEditorDimensionSync();

                const shell = document.getElementById(editorShellId);
                if (shell && typeof MutationObserver !== "undefined") {
                    const observer = new MutationObserver(function () {
                        forceEditorDimensions();
                    });
                    observer.observe(shell, { childList: true, subtree: true });
                }

                if (isMobileAgent) {
                    scheduleEditorDimensionSync();
                }
            }

            window.addEventListener("keydown", function (event) {
                if (!isEditableMode) {
                    return;
                }

                const key = String(event.key || "").toLowerCase();
                const isReloadShortcut =
                    key === "f5" ||
                    ((event.ctrlKey || event.metaKey) && key === "r");

                if (!isReloadShortcut) {
                    return;
                }

                event.preventDefault();
                handleUnsafeReload();
            });

            window.addEventListener("beforeunload", function (event) {
                if (!isEditableMode) {
                    return;
                }

                event.preventDefault();
                event.returnValue = "";
                return "";
            });

            window.addEventListener("resize", forceEditorDimensions);
            window.addEventListener("load", function () {
                forceEditorDimensions();
                connectEditor();
            });
        })();
    </script>
<?php
if ($hideChamiloLayout) {
    ?>
    </body>
    </html>
    <?php
} else {
    Display::display_footer();
}

/**
 * Check that a document is linked to the given course.
 */
function documentBelongsToCourseForOnlyofficeEditor(int $docId, int $courseId): bool
{
    if ($docId <= 0 || $courseId <= 0) {
        return false;
    }

    $entityManager = getEntityManagerForOnlyofficeEditor();
    if (null === $entityManager) {
        return false;
    }

    /** @var CDocument|null $document */
    $document = $entityManager->getRepository(CDocument::class)->find($docId);
    if (!$document instanceof CDocument) {
        return false;
    }

    $resourceNode = $document->getResourceNode();
    if (!$resourceNode instanceof ResourceNode) {
        return false;
    }

    foreach ($resourceNode->getResourceLinks() as $resourceLink) {
        $linkedCourse = $resourceLink->getCourse();

        if (null !== $linkedCourse && (int) $linkedCourse->getId() === $courseId) {
            return true;
        }
    }

    return false;
}

/**
 * Tell whether the current user may see, and edit, the document that has the
 * given resource node id in the given course.
 *
 * @return array{view: bool, edit: bool}
 */
function getOnlyofficeEditorDocumentAccess(int $resourceNodeId, int $courseId): array
{
    $denied = ['view' => false, 'edit' => false];

    $resourceNode = Container::getResourceNodeRepository()->find($resourceNodeId);
    if (!$resourceNode instanceof ResourceNode) {
        return $denied;
    }

    // The document has to be published in the course of the request.
    $inCourse = false;
    foreach ($resourceNode->getResourceLinks() as $link) {
        $linkCourse = $link->getCourse();
        if (null !== $linkCourse && (int) $linkCourse->getId() === $courseId) {
            $inCourse = true;

            break;
        }
    }

    if (!$inCourse) {
        return $denied;
    }

    // The roles of the course reach the security token too late for the resource voter to see them
    // from a legacy script: the legacy check is used for the teachers, the voter for everybody else.
    if (api_is_allowed_to_edit(true, true)) {
        return ['view' => true, 'edit' => true];
    }

    $canView = Container::getAuthorizationChecker()->isGranted(ResourceNodeVoter::VIEW, $resourceNode);

    return ['view' => $canView, 'edit' => false];
}

/**
 * Resolve a C2 document for editor usage.
 */
function resolveDocumentSourceFromC2ForEditor(int $docId): ?array
{
    $entityManager = getEntityManagerForOnlyofficeEditor();
    if (null === $entityManager) {
        onlyofficeEditorLog('ERROR', 'Entity manager could not be resolved');

        return null;
    }

    /** @var CDocument|null $document */
    $document = $entityManager->getRepository(CDocument::class)->find($docId);
    if (!$document instanceof CDocument) {
        onlyofficeEditorLog('ERROR', 'CDocument not found', [
            'docId' => $docId,
        ]);

        return null;
    }

    $resourceNode = $document->getResourceNode();
    if (!$resourceNode instanceof ResourceNode) {
        onlyofficeEditorLog('ERROR', 'Resource node not found', [
            'docId' => $docId,
        ]);

        return null;
    }

    $resourceFile = $resourceNode->getFirstResourceFile();
    if (!$resourceFile) {
        onlyofficeEditorLog('ERROR', 'Resource file not found', [
            'docId' => $docId,
            'resourceNodeId' => (int) $resourceNode->getId(),
        ]);

        return null;
    }

    $resourceNodeRepository = getResourceNodeRepositoryForOnlyofficeEditor();
    if (null === $resourceNodeRepository) {
        onlyofficeEditorLog('ERROR', 'ResourceNodeRepository could not be resolved');

        return null;
    }

    $storagePath = '';
    try {
        $storagePath = (string) $resourceNodeRepository->getFilename($resourceFile);
    } catch (\Throwable $e) {
        onlyofficeEditorLog('WARNING', 'Failed to resolve storage path', [
            'message' => $e->getMessage(),
        ]);
    }

    $title = (string) ($resourceFile->getOriginalName() ?: $document->getTitle() ?: $resourceNode->getTitle());
    $size = (int) ($resourceFile->getSize() ?? 0);

    $versionToken = buildOnlyofficeVersionTokenFromDatabase(
        $entityManager,
        (int) $resourceNode->getId(),
        (int) $resourceFile->getId(),
        $size,
        $storagePath ?: $title
    );

    return [
        'title' => $title,
        'size' => $size,
        'comment' => method_exists($document, 'getComment') ? $document->getComment() : null,
        'storagePath' => $storagePath,
        'resourceNodeId' => (int) $resourceNode->getId(),
        'resourceFileId' => (int) $resourceFile->getId(),
        'parentId' => $resourceNode->getParent() ? (int) $resourceNode->getParent()->getId() : 0,
        'creatorId' => $resourceNode->getCreator() ? (int) $resourceNode->getCreator()->getId() : (int) api_get_user_id(),
        'versionToken' => $versionToken,
    ];
}

/**
 * Resolve a C2 resource node directly. Used by exercise AttemptFile resources.
 */
function resolveResourceNodeSourceFromC2ForEditor(int $resourceNodeId): ?array
{
    $entityManager = getEntityManagerForOnlyofficeEditor();
    if (null === $entityManager) {
        onlyofficeEditorLog('ERROR', 'Entity manager could not be resolved');

        return null;
    }

    /** @var ResourceNode|null $resourceNode */
    $resourceNode = $entityManager->getRepository(ResourceNode::class)->find($resourceNodeId);
    if (!$resourceNode instanceof ResourceNode) {
        onlyofficeEditorLog('ERROR', 'ResourceNode not found', [
            'resourceNodeId' => $resourceNodeId,
        ]);

        return null;
    }

    $resourceFile = $resourceNode->getFirstResourceFile();
    if (!$resourceFile instanceof ResourceFile) {
        onlyofficeEditorLog('ERROR', 'ResourceFile not found for ResourceNode', [
            'resourceNodeId' => $resourceNodeId,
        ]);

        return null;
    }

    $resourceNodeRepository = getResourceNodeRepositoryForOnlyofficeEditor();
    if (null === $resourceNodeRepository) {
        onlyofficeEditorLog('ERROR', 'ResourceNodeRepository could not be resolved');

        return null;
    }

    $storagePath = '';
    try {
        $storagePath = (string) $resourceNodeRepository->getFilename($resourceFile);
    } catch (\Throwable $e) {
        onlyofficeEditorLog('WARNING', 'Failed to resolve storage path', [
            'message' => $e->getMessage(),
        ]);
    }

    $title = (string) ($resourceFile->getOriginalName() ?: $resourceFile->getTitle() ?: $resourceNode->getTitle());
    $size = (int) ($resourceFile->getSize() ?? 0);
    $versionToken = buildOnlyofficeVersionTokenFromDatabase(
        $entityManager,
        (int) $resourceNode->getId(),
        (int) $resourceFile->getId(),
        $size,
        $storagePath ?: $title
    );

    return [
        'title' => $title,
        'size' => $size,
        'storagePath' => $storagePath,
        'resourceNodeId' => (int) $resourceNode->getId(),
        'resourceFileId' => (int) $resourceFile->getId(),
        'creatorId' => $resourceNode->getCreator() ? (int) $resourceNode->getCreator()->getId() : (int) api_get_user_id(),
        'versionToken' => $versionToken,
    ];
}

function userCanOpenExerciseResourceNodeForOnlyofficeEditor(int $resourceNodeId, int $exerciseId, int $exeId, int $questionId, int $userId): bool
{
    if ($resourceNodeId <= 0 || $exerciseId <= 0 || $exeId <= 0 || $questionId <= 0 || $userId <= 0) {
        return false;
    }

    $entityManager = getEntityManagerForOnlyofficeEditor();
    if (null === $entityManager) {
        return false;
    }

    try {
        $row = $entityManager->createQueryBuilder()
            ->select('saved.id')
            ->from(TrackEAttempt::class, 'saved')
            ->innerJoin('saved.trackExercise', 'exerciseAttempt')
            ->innerJoin('saved.attemptFiles', 'attemptFile')
            ->andWhere('saved.questionId = :questionId')
            ->andWhere('IDENTITY(saved.trackExercise) = :exeId')
            ->andWhere('IDENTITY(exerciseAttempt.quiz) = :exerciseId')
            ->andWhere('IDENTITY(exerciseAttempt.user) = :userId')
            ->andWhere('IDENTITY(attemptFile.resourceNode) = :resourceNodeId')
            ->setParameter('questionId', $questionId)
            ->setParameter('exeId', $exeId)
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('userId', $userId)
            ->setParameter('resourceNodeId', $resourceNodeId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return null !== $row;
    } catch (\Throwable $exception) {
        onlyofficeEditorLog('ERROR', 'Failed to validate exercise resource node ownership', [
            'message' => $exception->getMessage(),
            'resourceNodeId' => $resourceNodeId,
            'exerciseId' => $exerciseId,
            'exeId' => $exeId,
            'questionId' => $questionId,
            'userId' => $userId,
        ]);

        return false;
    }
}

/**
 * Validate teacher review access to an OnlyOffice file attached to a completed exercise attempt.
 */
function userCanReviewExerciseResourceNodeForOnlyofficeEditor(
    int $resourceNodeId,
    int $exerciseId,
    int $exeId,
    int $questionId
): bool {
    if (
        $resourceNodeId <= 0
        || $exerciseId <= 0
        || $exeId <= 0
        || $questionId <= 0
        || !api_is_allowed_to_edit(true, true)
    ) {
        return false;
    }

    $courseId = (int) api_get_course_int_id();
    if ($courseId <= 0) {
        return false;
    }

    $entityManager = getEntityManagerForOnlyofficeEditor();
    if (null === $entityManager) {
        return false;
    }

    try {
        $queryBuilder = $entityManager->createQueryBuilder()
            ->select('saved.id')
            ->from(TrackEAttempt::class, 'saved')
            ->innerJoin('saved.trackExercise', 'exerciseAttempt')
            ->innerJoin('saved.attemptFiles', 'attemptFile')
            ->andWhere('saved.questionId = :questionId')
            ->andWhere('IDENTITY(saved.trackExercise) = :exeId')
            ->andWhere('IDENTITY(exerciseAttempt.quiz) = :exerciseId')
            ->andWhere('IDENTITY(exerciseAttempt.course) = :courseId')
            ->andWhere('IDENTITY(attemptFile.resourceNode) = :resourceNodeId')
            ->setParameter('questionId', $questionId)
            ->setParameter('exeId', $exeId)
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('courseId', $courseId)
            ->setParameter('resourceNodeId', $resourceNodeId)
            ->setMaxResults(1)
        ;

        $sessionId = (int) api_get_session_id();
        if ($sessionId > 0) {
            $queryBuilder
                ->andWhere('IDENTITY(exerciseAttempt.session) = :sessionId')
                ->setParameter('sessionId', $sessionId)
            ;
        } else {
            $queryBuilder->andWhere('exerciseAttempt.session IS NULL');
        }

        return null !== $queryBuilder->getQuery()->getOneOrNullResult();
    } catch (\Throwable $exception) {
        onlyofficeEditorLog('ERROR', 'Failed to validate OnlyOffice exercise review access', [
            'message' => $exception->getMessage(),
            'resourceNodeId' => $resourceNodeId,
            'exerciseId' => $exerciseId,
            'exeId' => $exeId,
            'questionId' => $questionId,
            'courseId' => $courseId,
        ]);

        return false;
    }
}

/**
 * Validate teacher access to the template attached to an OnlyOffice question.
 */
function userCanManageExerciseQuestionResourceNodeForOnlyofficeEditor(
    int $resourceNodeId,
    int $exerciseId,
    int $questionId
): bool {
    if ($resourceNodeId <= 0 || $exerciseId <= 0 || $questionId <= 0 || !api_is_allowed_to_edit(true, true)) {
        return false;
    }

    $courseId = (int) api_get_course_int_id();
    if ($courseId <= 0) {
        return false;
    }

    $entityManager = getEntityManagerForOnlyofficeEditor();
    if (null === $entityManager) {
        return false;
    }

    try {
        $question = $entityManager->getRepository(CQuizQuestion::class)->find($questionId);
        if (!$question instanceof CQuizQuestion) {
            return false;
        }

        $questionResourceNode = $question->getResourceNode();
        if (!$questionResourceNode instanceof ResourceNode || (int) $questionResourceNode->getId() !== $resourceNodeId) {
            return false;
        }

        foreach ($question->getRelQuizzes() as $relation) {
            if (!$relation instanceof CQuizRelQuestion) {
                continue;
            }

            $quiz = $relation->getQuiz();
            if ((int) ($quiz->getIid() ?? 0) !== $exerciseId) {
                continue;
            }

            $quizResourceNode = $quiz->getResourceNode();
            if (!$quizResourceNode instanceof ResourceNode) {
                return false;
            }

            foreach ($quizResourceNode->getResourceLinks() as $resourceLink) {
                $linkedCourse = $resourceLink->getCourse();
                if (null !== $linkedCourse && (int) $linkedCourse->getId() === $courseId) {
                    return true;
                }
            }
        }
    } catch (\Throwable $exception) {
        onlyofficeEditorLog('ERROR', 'Failed to validate OnlyOffice exercise template access', [
            'message' => $exception->getMessage(),
            'resourceNodeId' => $resourceNodeId,
            'exerciseId' => $exerciseId,
            'questionId' => $questionId,
            'courseId' => $courseId,
        ]);
    }

    return false;
}

/**
 * Resolve Doctrine entity manager.
 */
function getEntityManagerForOnlyofficeEditor()
{
    try {
        if (isset(Container::$container) && null !== Container::$container) {
            if (Container::$container->has('doctrine.orm.entity_manager')) {
                return Container::$container->get('doctrine.orm.entity_manager');
            }

            if (Container::$container->has('doctrine')) {
                $doctrine = Container::$container->get('doctrine');

                return $doctrine->getManager();
            }
        }
    } catch (\Throwable $e) {
        onlyofficeEditorLog('WARNING', 'Failed to resolve entity manager from container', [
            'message' => $e->getMessage(),
        ]);
    }

    if (class_exists('Database') && method_exists('Database', 'getManager')) {
        try {
            return Database::getManager();
        } catch (\Throwable $e) {
            onlyofficeEditorLog('WARNING', 'Database::getManager failed', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    return null;
}

/**
 * Resolve ResourceNodeRepository.
 */
function getResourceNodeRepositoryForOnlyofficeEditor(): ?ResourceNodeRepository
{
    try {
        if (isset(Container::$container) && null !== Container::$container) {
            if (Container::$container->has(ResourceNodeRepository::class)) {
                $repo = Container::$container->get(ResourceNodeRepository::class);

                if ($repo instanceof ResourceNodeRepository) {
                    return $repo;
                }
            }

            $serviceIds = [
                'Chamilo\\CoreBundle\\Repository\\ResourceNodeRepository',
                'chamilo.repository.resource_node',
            ];

            foreach ($serviceIds as $serviceId) {
                if (!Container::$container->has($serviceId)) {
                    continue;
                }

                $repo = Container::$container->get($serviceId);

                if ($repo instanceof ResourceNodeRepository) {
                    return $repo;
                }
            }
        }
    } catch (\Throwable $e) {
        onlyofficeEditorLog('WARNING', 'Failed to resolve ResourceNodeRepository', [
            'message' => $e->getMessage(),
        ]);
    }

    return null;
}

/**
 * Build a version token from database timestamps for C2 documents.
 */
function buildOnlyofficeVersionTokenFromDatabase($entityManager, int $resourceNodeId, int $resourceFileId, int $size, string $storagePath): string
{
    try {
        $row = $entityManager->getConnection()->fetchAssociative(
            'SELECT rf.updated_at AS resource_file_updated_at,
                    rf.size AS resource_file_size,
                    rn.updated_at AS resource_node_updated_at
             FROM resource_file rf
             INNER JOIN resource_node rn ON rn.id = :resource_node_id
             WHERE rf.id = :resource_file_id',
            [
                'resource_node_id' => $resourceNodeId,
                'resource_file_id' => $resourceFileId,
            ]
        );

        $seed = [
            'resourceNodeId' => $resourceNodeId,
            'resourceFileId' => $resourceFileId,
            'resourceFileUpdatedAt' => $row['resource_file_updated_at'] ?? '',
            'resourceNodeUpdatedAt' => $row['resource_node_updated_at'] ?? '',
            'resourceFileSize' => $row['resource_file_size'] ?? $size,
            'storagePath' => $storagePath,
        ];

        return substr(hash('sha256', (string) json_encode($seed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 20);
    } catch (\Throwable $e) {
        onlyofficeEditorLog('WARNING', 'Failed to build DB version token', [
            'message' => $e->getMessage(),
        ]);
    }

    return substr(hash('sha256', $resourceNodeId.'|'.$resourceFileId.'|'.$size.'|'.$storagePath), 0, 20);
}

/**
 * Build a version token from a real file.
 */
function buildOnlyofficeVersionTokenFromFile(string $absolutePath, string $fallbackPath = ''): string
{
    if ('' !== $absolutePath && file_exists($absolutePath)) {
        return substr(hash('sha256', implode('|', [
            $absolutePath,
            (string) filesize($absolutePath),
            (string) filemtime($absolutePath),
        ])), 0, 20);
    }

    return substr(hash('sha256', $fallbackPath), 0, 20);
}

/**
 * Build a version token from legacy document info.
 */
function buildOnlyofficeVersionTokenFromLegacyDocInfo(array $docInfo, string $fallbackIdentifier): string
{
    $absolutePath = (string) ($docInfo['absolute_path'] ?? '');

    if ('' !== $absolutePath && file_exists($absolutePath)) {
        return buildOnlyofficeVersionTokenFromFile($absolutePath, $fallbackIdentifier);
    }

    return substr(hash('sha256', implode('|', [
        $fallbackIdentifier,
        (string) ($docInfo['size'] ?? 0),
        (string) ($docInfo['path'] ?? ''),
        (string) ($docInfo['title'] ?? ''),
    ])), 0, 20);
}

/**
 * Build a runtime file identifier.
 */
function buildOnlyofficeRuntimeFileIdentifier(string $fileIdentifier, string $versionToken): string
{
    return substr(hash('sha256', $fileIdentifier.'|'.$versionToken), 0, 32);
}

/**
 * Build a runtime document key.
 */
function buildOnlyofficeRuntimeDocumentKey(string $fileIdentifier, string $courseCode, array $docInfo, string $versionToken): string
{
    $parts = [
        $courseCode,
        $fileIdentifier,
        (string) ($docInfo['iid'] ?? ''),
        (string) ($docInfo['title'] ?? ''),
        (string) ($docInfo['resource_file_id'] ?? ''),
        (string) ($docInfo['resource_node_id'] ?? ''),
        $versionToken,
    ];

    return substr(hash('sha256', implode('|', $parts)), 0, 32);
}

/**
 * Build a stable document identity for browser-side reload handling.
 */
function buildOnlyofficeDocumentIdentity(int $courseId, int $sessionId, int $groupId, string $fileIdentifier): string
{
    return implode(':', [
        'c'.$courseId,
        's'.$sessionId,
        'g'.$groupId,
        'f'.$fileIdentifier,
    ]);
}

/**
 * Build meta URL for the current editor request.
 */
function buildOnlyofficeMetaUrl(
    int $courseId,
    int $sessionId,
    ?int $docId,
    ?int $resourceNodeId,
    ?string $docPath,
    int $groupId,
    ?int $exerciseId,
    ?int $exeId,
    ?int $questionId,
    ?int $isReadOnly,
    bool $forceEdit,
    string $returnUrl = '',
    string $origin = '',
    bool $isEmbedded = false,
    bool $isExercisePreview = false
): string {
    $params = [
        'meta' => '1',
        'cid' => (string) $courseId,
        'sid' => (string) $sessionId,
    ];

    if (!empty($docId)) {
        $params['docId'] = (string) $docId;
    }

    if (!empty($resourceNodeId)) {
        $params['resourceNodeId'] = (string) $resourceNodeId;
    }

    if (empty($resourceNodeId) && !empty($docPath)) {
        $params['doc'] = $docPath;
    }

    if (!empty($groupId)) {
        $params['groupId'] = (string) $groupId;
    }

    if (!empty($exerciseId)) {
        $params['exerciseId'] = (string) $exerciseId;
    }

    if (!empty($exeId)) {
        $params['exeId'] = (string) $exeId;
    }

    if (!empty($questionId)) {
        $params['questionId'] = (string) $questionId;
    }

    if (!empty($isReadOnly)) {
        $params['readOnly'] = (string) $isReadOnly;
    }

    if ($forceEdit) {
        $params['forceEdit'] = 'true';
    }

    if ('' !== $returnUrl) {
        $params['returnUrl'] = $returnUrl;
    }

    if ('' !== $origin) {
        $params['origin'] = $origin;
    }

    if ($isEmbedded) {
        $params['embedded'] = '1';
    }

    if ($isExercisePreview) {
        $params['exercisePreview'] = '1';
    }

    return api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/editor.php?'.http_build_query($params);
}

/**
 * Append version token to URL.
 */
function appendVersionTokenToUrl(string $url, string $versionToken): string
{
    if ('' === $versionToken) {
        return $url;
    }

    $separator = str_contains($url, '?') ? '&' : '?';

    return $url.$separator.'v='.rawurlencode($versionToken);
}

/**
 * Decide if the editor must open in read-only mode.
 */
function shouldOpenOnlyofficeInReadOnlyMode(string $extension, ?int $isReadOnly, bool $forceEdit, ?int $exeId): bool
{
    if (!empty($isReadOnly)) {
        return true;
    }

    if ($forceEdit) {
        return false;
    }

    if (\in_array($extension, ['pdf'], true)) {
        return true;
    }

    if ($exeId) {
        return false;
    }

    if (api_is_allowed_to_edit(false, true, true, false)) {
        return false;
    }

    return true;
}

/**
 * Normalize config to array.
 */
function onlyofficeEditorConfigToArray(mixed $config): array
{
    if (is_array($config)) {
        return $config;
    }

    $json = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (false === $json) {
        return [];
    }

    $array = json_decode($json, true);

    return is_array($array) ? $array : [];
}

/**
 * Refresh editor token after final config changes.
 */
function refreshOnlyofficeEditorToken(array $config, $jwtManager, $appSettings): array
{
    if (!is_object($jwtManager) || !method_exists($jwtManager, 'isJwtEnabled') || !$jwtManager->isJwtEnabled()) {
        unset($config['token']);

        return $config;
    }

    $payload = $config;
    unset($payload['token']);

    $token = '';

    try {
        $token = (string) $jwtManager->encode($payload, $appSettings->getJwtKey());
    } catch (\Throwable $e) {
        try {
            $token = (string) $jwtManager->encode($payload);
        } catch (\Throwable $inner) {
            onlyofficeEditorLog('WARNING', 'Failed to refresh editor JWT token', [
                'message' => $inner->getMessage(),
            ]);
        }
    }

    if ('' !== $token) {
        $config['token'] = $token;
    } else {
        unset($config['token']);
    }

    return $config;
}

/**
 * Resolve a safe internal return URL for editor navigation.
 */
function resolveOnlyofficeEditorReturnUrl(string $rawReturnUrl, string $referrer = ''): string
{
    $candidates = [
        $rawReturnUrl,
        $referrer,
    ];

    foreach ($candidates as $candidate) {
        $normalized = normalizeOnlyofficeInternalUrl($candidate);
        if ('' === $normalized) {
            continue;
        }

        if (isOnlyofficeSafeInternalUrl($normalized)) {
            return $normalized;
        }
    }

    return '';
}

/**
 * Normalize relative internal URLs to absolute URLs.
 */
function normalizeOnlyofficeInternalUrl(string $url): string
{
    $url = trim($url);
    if ('' === $url) {
        return '';
    }

    if (str_starts_with($url, '/')) {
        if (str_starts_with($url, '//')) {
            return '';
        }

        return rtrim((string) api_get_path(WEB_PATH), '/').$url;
    }

    return $url;
}

/**
 * Check if a return URL is internal and safe to use.
 */
function isOnlyofficeSafeInternalUrl(string $url): bool
{
    $url = trim($url);
    if ('' === $url) {
        return false;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }

    // FILTER_VALIDATE_URL accepts '<', '>', '"' and '\'' in the path/query, and this URL is
    // later embedded inside an inline <script> block: reject them outright rather than relying
    // solely on the JSON encoding flags at the print site.
    if (preg_match('/[<>"\']/', $url)) {
        return false;
    }

    $webPath = rtrim((string) api_get_path(WEB_PATH), '/');
    if ('' === $webPath || !str_starts_with($url, $webPath)) {
        return false;
    }

    $editorUrl = api_get_path(WEB_PLUGIN_PATH).'Onlyoffice/editor.php';
    if (str_starts_with($url, $editorUrl)) {
        return false;
    }

    return true;
}

/**
 * Resolve and validate a document path inside the current course directory.
 */
function resolveOnlyofficeEditorDocPath(string $docPath): ?array
{
    $normalizedPath = normalizeOnlyofficeEditorDocPath($docPath);
    if ('' === $normalizedPath) {
        return null;
    }

    $courseBasePath = api_get_path(SYS_COURSE_PATH).api_get_course_path();
    $realCourseBasePath = realpath($courseBasePath);
    if (false === $realCourseBasePath || '' === $realCourseBasePath) {
        return null;
    }

    $absolutePath = realpath(api_get_path(SYS_COURSE_PATH).$normalizedPath);
    if (false === $absolutePath || '' === $absolutePath) {
        return null;
    }

    $realCourseBasePath = rtrim(str_replace('\\', '/', $realCourseBasePath), '/');
    $absolutePath = str_replace('\\', '/', $absolutePath);

    if ($absolutePath !== $realCourseBasePath && !str_starts_with($absolutePath, $realCourseBasePath.'/')) {
        return null;
    }

    return [
        'relativePath' => $normalizedPath,
        'absolutePath' => $absolutePath,
    ];
}

/**
 * Normalize a user-provided document path.
 */
function normalizeOnlyofficeEditorDocPath(string $docPath): string
{
    $docPath = trim(str_replace('\\', '/', $docPath));
    $docPath = str_replace(chr(0), '', $docPath);

    if ('' === $docPath) {
        return '';
    }

    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $docPath)) {
        return '';
    }

    $docPath = ltrim($docPath, '/');

    if ('' === $docPath || str_contains($docPath, '../') || str_starts_with($docPath, '..')) {
        return '';
    }

    return $docPath;
}

/**
 * Send anti-cache headers for editor page.
 */
function sendOnlyofficeEditorNoCacheHeaders(): void
{
    @header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    @header('Pragma: no-cache');
    @header('Expires: 0');
    @header('X-Robots-Tag: noindex');
    @header('X-Content-Type-Options: nosniff');
}

/**
 * Structured logger helper.
 */
function onlyofficeEditorLog(string $level, string $message, array $context = []): void
{
    if (!ONLYOFFICE_EDITOR_LOG_ENABLED) {
        return;
    }

    $line = 'ONLYOFFICE EDITOR: '.$level.' - '.$message;

    if (!empty($context)) {
        $json = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (false !== $json) {
            $line .= ' | '.$json;
        }
    }

    error_log($line);
}
