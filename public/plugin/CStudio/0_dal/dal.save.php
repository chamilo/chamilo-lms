<?php

declare(strict_types=1);

/**
 * chamidoc plugin\CStudio\0_dal\dal.save.php.
 *
 * @author Damien Renou <rxxxx.dxxxxx@gmail.com>
 *
 * @version 18/05/2024
 *
 * @param mixed $idPage
 */
function oel_tools_max_order($idPage)
{
    $idPage = (int) $idPage;
    $MaxOrder = 2;

    $VDB = new VirtualDatabase();
    $MaxOrder = $VDB->fetchValue(
        'SELECT max(order_lst) as order_max FROM plugin_oel_tools_teachdoc WHERE id_parent = :id OR id = :id',
        'order_max',
        ['id' => $idPage]
    );

    ++$MaxOrder;

    return $MaxOrder;
}

function oel_tools_insert_element($titlenew, $idTopPage, $userId, $MaxOrder, $idUrl, $typeNode)
{
    $idTopPage = (int) $idTopPage;
    $idUrl = (int) $idUrl;
    $userId = (int) $userId;
    $MaxOrder = (int) $MaxOrder;

    $objectId = 'KO';

    $date = new DateTime();
    $year = $date->format('Y');
    $month = $date->format('m');
    $day = $date->format('j');

    $dateStr = $day.'/'.$month.'/'.$year;

    $localcolors = get_local_theme($idTopPage);
    $localQuizzTheme = get_local_quizz_theme($idTopPage);

    $params = [
        'title' => $titlenew,
        'date_create' => $dateStr,
        'id_parent' => $idTopPage,
        'id_user' => $userId,
        'order_lst' => $MaxOrder,
        'type_node' => $typeNode,
        'behavior' => 2,
        'colors' => $localcolors,
        'quizztheme' => $localQuizzTheme,
        'id_url' => $idUrl,
        'recent_save' => 0,
        'lp_id' => 0,
        'type_base' => 0,
        'base_html' => '',
        'base_css' => '',
        'gpscomps' => '',
        'gpsstyle' => '',
        'local_folder' => '',
        'options' => '',
    ];

    $table = 'plugin_oel_tools_teachdoc';

    $VDB = new VirtualDatabase();
    $result = $VDB->insertRow($table, $params);

    if ($result) {
        $objectId = $result;
    } else {
        $objectId = 'KO';
    }

    return $objectId;
}

function oel_tools_update_element_compo($GpsComps, $GpsStyle, $idPage): void
{
    $idPage = (int) $idPage;

    $table = 'plugin_oel_tools_teachdoc';
    $params = [
        'gpscomps' => $GpsComps,
        'gpsstyle' => $GpsStyle,
    ];
    $VDB = new VirtualDatabase();
    $VDB->updateRows($table, $params, ['id' => $idPage]);
    echo 'Compo - Saved OK';
}

function oel_tools_save_element_compo($baseHtml, $baseCss, $idPage): void
{
    $idPage = (int) $idPage;
    $table = 'plugin_oel_tools_teachdoc';
    $params = [
        'base_html' => $baseHtml,
        'base_css' => $baseCss,
    ];
    $VDB = new VirtualDatabase();
    $VDB->updateRows($table, $params, ['id' => $idPage]);
}

function get_local_theme($idPageT)
{
    $idPageT = (int) $idPageT;
    $id_parent = 0;
    $localcolors = '';

    $VDB = new VirtualDatabase();

    $id_parent = $VDB->fetchValue('SELECT id_parent FROM plugin_oel_tools_teachdoc WHERE id = :id', 'id_parent', ['id' => $idPageT]);

    if ($id_parent > 0) {
        $localcolors = $VDB->fetchValue('SELECT colors FROM plugin_oel_tools_teachdoc WHERE id = :id', 'colors', ['id' => (int) $id_parent]);
    }

    if ('' == $localcolors) {
        $localcolors = $VDB->fetchValue(
            'SELECT colors FROM plugin_oel_tools_teachdoc WHERE id = :id AND id_parent = 0',
            'colors',
            ['id' => $idPageT]
        );
    }

    return $localcolors;
}

function get_local_quizz_theme($idPageT)
{
    $idPageT = (int) $idPageT;
    $localcolors = '';

    $VDB = new VirtualDatabase();

    return $VDB->fetchValue('SELECT quizztheme FROM plugin_oel_tools_teachdoc WHERE id = :id', 'quizztheme', ['id' => $idPageT]);
}

function get_local_folder($idPageT)
{
    $idPageT = (int) $idPageT;
    $id_parent = 0;
    $localfolder = '';

    $VDBgetlocal = new VirtualDatabase();

    $id_parent = $VDBgetlocal->fetchValue('SELECT id_parent FROM plugin_oel_tools_teachdoc WHERE id = :id', 'id_parent', ['id' => $idPageT]);

    if ($id_parent > 0) {
        $localfolder = $VDBgetlocal->fetchValue(
            'SELECT local_folder FROM plugin_oel_tools_teachdoc WHERE id = :id',
            'local_folder',
            ['id' => (int) $id_parent]
        );
    }
    if ('' == $localfolder) {
        $localfolder = $VDBgetlocal->fetchValue(
            'SELECT local_folder FROM plugin_oel_tools_teachdoc WHERE id = :id AND id_parent = 0',
            'local_folder',
            ['id' => $idPageT]
        );
    }

    return $localfolder;
}

function get_top_page_id($idPage)
{
    $idPage = (int) $idPage;
    $topPage = 0;

    $VDB = new VirtualDatabase();

    return $VDB->fetchValue('SELECT id_parent FROM plugin_oel_tools_teachdoc WHERE id = :id', 'id_parent', ['id' => $idPage]);
}

/**
 * Whether the current user may edit the project of this page in the course that owns it.
 */
function oel_can_edit_page_project($idPage): bool
{
    $idPage = (int) $idPage;
    if (0 === $idPage) {
        return false;
    }

    if (api_is_platform_admin()) {
        return true;
    }

    $VDB = new VirtualDatabase();
    $idProject = (int) get_top_page_id($idPage);
    if (0 === $idProject) {
        $idProject = $idPage;
    }

    $idLp = (int) $VDB->fetchValue(
        'SELECT lp_id FROM plugin_oel_tools_teachdoc WHERE id = :id',
        'lp_id',
        ['id' => $idProject]
    );
    if (0 === $idLp) {
        return false;
    }

    $userId = api_get_user_id();
    $links = Database::getManager()->getConnection()->fetchAllAssociative(
        'SELECT rl.c_id, rl.session_id FROM c_lp lp
        INNER JOIN resource_link rl ON rl.resource_node_id = lp.resource_node_id
        WHERE lp.iid = :lp AND rl.deleted_at IS NULL',
        ['lp' => $idLp]
    );

    foreach ($links as $link) {
        $courseId = (int) $link['c_id'];
        $sessionId = (int) ($link['session_id'] ?? 0);
        if (CourseManager::isCourseTeacher($userId, $courseId)
            || ($sessionId > 0 && api_is_coach($sessionId, $courseId, false, $userId))
        ) {
            return true;
        }
    }

    return false;
}

/**
 * Whether the current user may edit the project whose files are stored under this local folder. The caches name the
 * folder of a project in lower case.
 */
function oel_can_edit_project_folder(string $localFolder): bool
{
    if ('' === $localFolder) {
        return false;
    }

    $VDB = new VirtualDatabase();
    $idProject = (int) $VDB->fetchValue(
        'SELECT id FROM plugin_oel_tools_teachdoc WHERE LOWER(local_folder) = :folder AND id_parent = 0',
        'id',
        ['folder' => strtolower($localFolder)]
    );

    return oel_can_edit_page_project($idProject);
}

/**
 * Whether a file of the image cache ("folder/name") may be copied for the project of the page $idPage: it is in the
 * folder of that project, or in the folder of another project the current user may edit.
 */
function oel_can_use_img_cache_file(int $idPage, string $imgCachePath): bool
{
    $segments = explode('/', str_replace('\\', '/', $imgCachePath));
    if (count($segments) < 2 || [] !== array_intersect(['', '.', '..'], $segments)) {
        return false;
    }

    $ownFolder = $idPage > 0 ? (string) get_local_folder($idPage) : '';
    if ('' !== $ownFolder && 0 === strcasecmp($segments[0], $ownFolder)) {
        return true;
    }

    return oel_can_edit_project_folder($segments[0]);
}

/**
 * Whether the current user may VIEW (not necessarily edit) the project whose cached assets are
 * stored under this local folder - any member of a course or session the project's learning
 * path is linked into (student or teacher), not only its teachers/coaches. Used by img-cache.php
 * so it does not blindly serve a project's images to every logged-in user, including an admin
 * who has no relation to that project at all.
 */
function oel_can_view_page_project_by_folder(string $localFolder): bool
{
    if ('' === $localFolder) {
        return false;
    }

    if (api_is_platform_admin()) {
        return true;
    }

    $userId = api_get_user_id();
    if (0 === $userId) {
        return false;
    }

    $VDB = new VirtualDatabase();
    $idProject = (int) $VDB->fetchValue(
        'SELECT id FROM plugin_oel_tools_teachdoc WHERE local_folder = :folder AND id_parent = 0',
        'id',
        ['folder' => $localFolder]
    );
    if (0 === $idProject) {
        return false;
    }

    $idLp = (int) $VDB->fetchValue(
        'SELECT lp_id FROM plugin_oel_tools_teachdoc WHERE id = :id',
        'lp_id',
        ['id' => $idProject]
    );
    if (0 === $idLp) {
        return false;
    }

    $connection = Database::getManager()->getConnection();
    $links = $connection->fetchAllAssociative(
        'SELECT rl.c_id, rl.session_id FROM c_lp lp
        INNER JOIN resource_link rl ON rl.resource_node_id = lp.resource_node_id
        WHERE lp.iid = :lp AND rl.deleted_at IS NULL',
        ['lp' => $idLp]
    );

    foreach ($links as $link) {
        $courseId = (int) $link['c_id'];
        $sessionId = (int) ($link['session_id'] ?? 0);

        if (CourseManager::isCourseTeacher($userId, $courseId)) {
            return true;
        }

        if ($sessionId > 0) {
            if (api_is_coach($sessionId, $courseId, false, $userId)) {
                return true;
            }
            $isSessionMember = $connection->fetchOne(
                'SELECT 1 FROM session_rel_course_rel_user WHERE user_id = :u AND c_id = :c AND session_id = :s',
                ['u' => $userId, 'c' => $courseId, 's' => $sessionId]
            );
            if (false !== $isSessionMember) {
                return true;
            }
        } else {
            $isCourseMember = $connection->fetchOne(
                'SELECT 1 FROM course_rel_user WHERE user_id = :u AND c_id = :c',
                ['u' => $userId, 'c' => $courseId]
            );
            if (false !== $isCourseMember) {
                return true;
            }
        }
    }

    return false;
}

function get_top_page_by_lpid($idLudiLP)
{
    $idLudiLP = (int) $idLudiLP;
    $VDB = new VirtualDatabase();

    return $VDB->fetchValue(
        'SELECT id FROM plugin_oel_tools_teachdoc WHERE lp_id = :lp AND id_parent = 0',
        'id',
        ['lp' => $idLudiLP]
    );
}

function range_all_pages($idTopPage, $idPage, $action): void
{
    $idTopPage = (int) $idTopPage;
    $idPage = (int) $idPage;
    $action = (int) $action;

    if ($idTopPage <= 0 || $idPage <= 0 || !in_array($action, [0, 1], true)) {
        echo 'KO';

        return;
    }

    $VDB = new VirtualDatabase();
    $table = 'plugin_oel_tools_teachdoc';

    $resultSubs = $VDB->fetchAll(
        'SELECT id FROM plugin_oel_tools_teachdoc WHERE type_node <> -1 AND id_parent = :top ORDER BY order_lst, id',
        ['top' => $idTopPage]
    );
    $pageIds = [];

    foreach ($resultSubs as $PartSub) {
        $pageIds[] = (int) $PartSub['id'];
    }

    if (count($pageIds) < 2) {
        echo 'KO';

        return;
    }

    $currentPosition = array_search($idPage, $pageIds, true);

    if (false === $currentPosition) {
        echo 'KO';

        return;
    }

    $targetPosition = 0 === $action ? $currentPosition - 1 : $currentPosition + 1;

    if (!isset($pageIds[$targetPosition])) {
        echo 'KO';

        return;
    }

    $tmpPageId = $pageIds[$currentPosition];
    $pageIds[$currentPosition] = $pageIds[$targetPosition];
    $pageIds[$targetPosition] = $tmpPageId;

    $indexOrder = 1;

    foreach ($pageIds as $orderedPageId) {
        $orderedPageId = (int) $orderedPageId;
        $VDB->updateRows($table, ['order_lst' => $indexOrder], ['id' => $orderedPageId, 'id_parent' => $idTopPage]);

        ++$indexOrder;
    }

    echo 'OK';
}


function cstudio_course_project_language_default($projectLang): string
{
    $lang = str_replace('-', '_', trim((string) $projectLang));

    if ('' === $lang) {
        return 'en';
    }

    $aliases = [
        'en_US' => 'en',
        'fr_FR' => 'fr',
        'es_ES' => 'es',
        'pt_BR' => 'pt',
        'pt_PT' => 'pt',
        'zh_CN' => 'zh',
        'zh_TW' => 'zh',
        'nn_NO' => 'no',
    ];

    if (isset($aliases[$lang])) {
        return $aliases[$lang];
    }

    if (str_contains($lang, '_')) {
        return strtolower((string) strstr($lang, '_', true));
    }

    return strtolower($lang);
}

function get_oel_tools_infos($idPageTop)
{
    $VDB = new VirtualDatabase();

    $idPageTop = (int) $idPageTop;

    $defaultProjectLang = cstudio_course_project_language_default($VDB->w_api_get_course_locale());

    $arrayKeys = [
        'lp_id' => 0,
        'title' => '',
        'local_folder' => '',
        'optionsProject' => '',
        'optionsProjectImg' => '',
        'optionsProjectCheck' => '',
        'optionsProjectMessKo' => '',
        'optionsProjectLang' => $defaultProjectLang,
        'quizztheme' => '',
        'date_create' => '',
    ];

    $result = $VDB->fetchAll(
        'SELECT title, lp_id,local_folder,options,quizztheme,date_create FROM plugin_oel_tools_teachdoc WHERE id = :id',
        ['id' => $idPageTop]
    );
    foreach ($result as $key => $Part) {
        $arrayKeys['lp_id'] = $Part['lp_id'];
        $arrayKeys['title'] = $Part['title'];
        $arrayKeys['local_folder'] = $Part['local_folder'];
        $arrayKeys['optionsProject'] = $Part['options'];
        $arrayKeys['quizztheme'] = $Part['quizztheme'];
        $arrayKeys['date_create'] = $Part['date_create'];
        $arrayKeys['optionsProjectLang'] = $defaultProjectLang;
        $arrayKeys['optionsProjectMessKo'] = 'Page incomplete';
        $arrayKeys['optionsProjectImg'] = '';
        $arrayKeys['optionsProjectCheck'] = ' ';

        $optionsProject = $Part['options'];

        if ('' != $optionsProject) {
            $optionsProject .= '@@@@@';
            $optD = explode('@', $optionsProject);
            $arrayKeys['optionsProjectCheck'] = ' '.$optD[1];

            $imgSrc = $optD[0];
            $arrayKeys['optionsProjectImg'] = $imgSrc;

            if ('' != $optD[2]) {
                $arrayKeys['optionsProjectMessKo'] = $optD[2];
            } else {
                $arrayKeys['optionsProjectMessKo'] = 'Page incomplete';
            }

            if ('' != $optD[3]) {
                $arrayKeys['optionsProjectLang'] = $optD[3];
            } else {
                $arrayKeys['optionsProjectLang'] = $defaultProjectLang;
            }
        }
    }

    return $arrayKeys;
}

function get_oel_tools_options($idPage)
{
    $options = '';
    $idPage = (int) $idPage;
    $VDB = new VirtualDatabase();

    return $VDB->fetchValue('SELECT options FROM plugin_oel_tools_teachdoc WHERE id = :id', 'options', ['id' => $idPage]);
}

function get_oel_tools_editor($idPage)
{
    $idPage = (int) $idPage;

    $arrayKeys = [
        'title' => 'Empty title',
        'base_html' => '',
        'base_css' => '',
        'type_base' => 0,
        'gpscomps' => '',
        'gpsstyle' => '',
        'id_parent' => $idPage,
        'colors' => '',
        'quizztheme' => '',
        'options' => '',
        'optionsstr' => '',
        'type_node' => 1,
    ];

    $VDB = new VirtualDatabase();
    $resultParts = $VDB->fetchAll(
        'SELECT title,base_html,base_css,gpscomps,gpsstyle,type_base,id_parent,colors,quizztheme,type_node,options'
        .' FROM plugin_oel_tools_teachdoc WHERE id = :id',
        ['id' => $idPage]
    );

    foreach ($resultParts as $key => $value) {
        $Part = $value;
        $arrayKeys['title'] = $Part['title'];
        $arrayKeys['base_html'] = $Part['base_html'];
        $arrayKeys['base_css'] = $Part['base_css'];
        $arrayKeys['type_base'] = $Part['type_base'];
        $arrayKeys['gpscomps'] = $Part['gpscomps'];
        $arrayKeys['gpsstyle'] = $Part['gpsstyle'];
        $arrayKeys['id_parent'] = $Part['id_parent'];
        $arrayKeys['colors'] = $Part['colors'];
        $arrayKeys['quizztheme'] = $Part['quizztheme'];
        $arrayKeys['type_node'] = $Part['type_node'];
        $arrayKeys['optionsstr'] = $Part['options'];
        $arrayKeys['options'] = get_oel_tools_options((int) $arrayKeys['id_parent']);
    }
    if ('' == $arrayKeys['colors']) {
        $arrayKeys['colors'] = 'white-chami.css';
    }
    if ('' == $arrayKeys['quizztheme']) {
        $arrayKeys['quizztheme'] = 'white-quizz.css';
    }
    // if id_parent is null or undefined, set it to 0
    if ('' == $arrayKeys['id_parent']) {
        $arrayKeys['id_parent'] = 0;
    }
    if (0 == $arrayKeys['id_parent']) {
        $arrayKeys['id_parent'] = $idPage;
    }

    return $arrayKeys;
}

function update_oel_tools_color($idPage, $colors_data): void
{
    $idPage = (int) $idPage;

    $table = 'plugin_oel_tools_teachdoc';
    $params = ['colors' => $colors_data];
    $VDB = new VirtualDatabase();
    $VDB->updateRows($table, $params, ['id' => $idPage]);
    $VDB->updateRows($table, $params, ['id_parent' => $idPage]);
}

function update_oel_tools_quizztheme($idPage, $quizztheme_data): void
{
    $idPage = (int) $idPage;

    $table = 'plugin_oel_tools_teachdoc';
    $params = ['quizztheme' => $quizztheme_data];
    $VDB = new VirtualDatabase();
    $VDB->updateRows($table, $params, ['id' => $idPage]);
    $VDB->updateRows($table, $params, ['id_parent' => $idPage]);
}

function get_oel_main_color_quizztheme($quizztheme)
{
    $mainColor = '#b3b3b3';
    if ('eco-chami.css' == $quizztheme) {
        $mainColor = '#52BE80';
    }
    if ('hahmlet-blue.css' == $quizztheme) {
        $mainColor = '#2980B9';
    }
    if ('office-chami.css' == $quizztheme) {
        $mainColor = '#5D6D7E';
    }
    if ('orange-chami.css' == $quizztheme) {
        $mainColor = '#DC7633';
    }
    if ('paper-chami.css' == $quizztheme) {
        $mainColor = '#99A3A4';
    }
    if ('white-chami.css' == $quizztheme) {
        $mainColor = '#289FED';
    }
    if ('white-sky.css' == $quizztheme) {
        $mainColor = '#2980B9';
    }
    if ('white-road.css' == $quizztheme) {
        $mainColor = '#002060';
    }

    return $mainColor;
}

function getCollectionContents($idPage): array
{
    $idPage = (int) $idPage;
    $result = [];
    $columns = 'id, title, type_node, behavior, colors, local_folder, base_html, base_css, gpscomps, gpsstyle, options';

    $ip = 0;
    $ipReal = 0;

    $VDB = new VirtualDatabase();
    $resultOne = $VDB->fetchAll(
        'SELECT '.$columns.' FROM plugin_oel_tools_teachdoc WHERE type_node <> -1 AND id = :id',
        ['id' => $idPage]
    );

    foreach ($resultOne as $key => $row) {
        if ('' == $row['colors']) {
            $row['colors'] = 'white-chami.css';
        }
        $result[$ip] = [
            'id' => $row['id'],
            'next_id' => 0,
            'prev_id' => 0,
            'title' => $row['title'],
            'type_node' => $row['type_node'],
            'behavior' => $row['behavior'],
            'type_base' => 0,
            'colors' => $row['colors'],
            'local_folder' => $row['local_folder'],
            'base_html' => $row['base_html'],
            'base_css' => $row['base_css'],
            'gpscomps' => $row['gpscomps'],
            'gpsstyle' => $row['gpsstyle'],
            'options' => $row['options'],
            'index' => $ipReal,
        ];
    }

    ++$ip;
    ++$ipReal;
    $resultSubs = $VDB->fetchAll(
        'SELECT '.$columns.' FROM plugin_oel_tools_teachdoc WHERE type_node <> -1 AND id_parent = :id ORDER BY order_lst',
        ['id' => $idPage]
    );

    foreach ($resultSubs as $key => $rowS) {
        if ('' == $rowS['colors']) {
            $rowS['colors'] = 'white-chami.css';
        }

        $result[$ip] = [
            'id' => $rowS['id'],
            'title' => $rowS['title'],
            'type_node' => $rowS['type_node'],
            'behavior' => $rowS['behavior'],
            'type_base' => 0,
            'local_folder' => $rowS['local_folder'],
            'base_html' => $rowS['base_html'],
            'base_css' => $rowS['base_css'],
            'gpscomps' => $rowS['gpscomps'],
            'gpsstyle' => $rowS['gpsstyle'],
            'colors' => $rowS['colors'],
            'options' => $rowS['options'],
            'index' => $ipReal,
        ];
        if (3 != $rowS['type_node']) {
            ++$ipReal;
        }
        ++$ip;
    }

    return $result;
}

function oel_add_ctr_rights($idPage): void
{
    $lst_ids = '';

    if (isset($_SESSION['idsessionedition'])) {
        $lst_ids = (string) $_SESSION['idsessionedition'];
    }

    if ('' == $lst_ids) {
        $lst_ids = ';'.(string) $idPage.';';
    } else {
        if (!str_contains($lst_ids, ';'.$idPage.';')) {
            $lst_ids .= (string) $idPage.';';
        }

        $idPageTop = get_top_page_id($idPage);

        if (!str_contains($lst_ids, ';'.$idPageTop.';') && 0 != $idPageTop) {
            $lst_ids .= (string) $idPageTop.';';
        }
    }

    $_SESSION['idsessionedition'] = (string) $lst_ids;
}

function get_collection_oel_tools_logs($filter = ''): array
{
    $result = [];
    $sql = 'SELECT id, id_user, id_page, id_project, type_log, title, logs, date_create, result FROM plugin_oel_tools_logs ';

    // The filter only picks one of two fixed conditions.
    if ('admin' == $filter) {
        $sql .= " WHERE logs LIKE 'export_%' AND type_log = 2 LIMIT 20 ";
    } else {
        $sql .= ' WHERE send_xapi <> 1 ';
    }

    $ip = 0;

    $VDB = new VirtualDatabase();
    $resultOne = $VDB->fetchAll($sql);

    foreach ($resultOne as $key => $row) {
        $ip = $row['id'];
        $result[$ip] = [
            'id' => $row['id'],
            'id_user' => $row['id_user'],
            'id_page' => $row['id_page'],
            'id_project' => $row['id_project'],
            'title' => $row['title'],
            'logs' => $row['logs'],
            'date_create' => $row['date_create'],
            'result' => $row['result'],
        ];
    }

    return $result;
}

function update_collection_oel_tools_logs($idLog): void
{
    $idLog = (int) $idLog;
    $VDB = new VirtualDatabase();
    $VDB->updateRows('plugin_oel_tools_logs', ['send_xapi' => 1], ['id' => $idLog]);
}

/**
 * Stored HTML and CSS of a page; empty strings when the page does not exist.
 *
 * @return array{base_html: mixed, base_css: mixed}
 */
function get_oel_tools_page_base($idPage): array
{
    $VDB = new VirtualDatabase();
    $base = ['base_html' => '', 'base_css' => ''];
    $rows = $VDB->fetchAll(
        'SELECT base_html, base_css FROM plugin_oel_tools_teachdoc WHERE id = :id',
        ['id' => (int) $idPage]
    );
    foreach ($rows as $row) {
        $base = ['base_html' => $row['base_html'], 'base_css' => $row['base_css']];
    }

    return $base;
}

/**
 * Learning path (c_lp.iid) of a project, 0 when it has none.
 */
function get_oel_tools_project_lp_id($idPage): int
{
    return (int) (new VirtualDatabase())->fetchValue(
        'SELECT lp_id FROM plugin_oel_tools_teachdoc WHERE id = :id',
        'lp_id',
        ['id' => (int) $idPage]
    );
}

/**
 * Stores the options of a page of the project $idPageTop (or of the project itself when $idPage is 0): a page of
 * another project is never touched.
 */
function update_oel_tools_options($idPageTop, $idPage, string $options): void
{
    $VDB = new VirtualDatabase();
    if ((int) $idPage > 0) {
        $VDB->updateRows('plugin_oel_tools_teachdoc', ['options' => $options], ['id' => (int) $idPage, 'id_parent' => (int) $idPageTop]);

        return;
    }
    $VDB->updateRows('plugin_oel_tools_teachdoc', ['options' => $options], ['id' => (int) $idPageTop]);
}

/**
 * Renames a page of the project $idPageTop (or the project itself): a page of another project is never touched.
 */
function update_oel_tools_page_infos($idPage, $idPageTop, string $title, $behavior, $leveldoc): void
{
    (new VirtualDatabase())->execute(
        'UPDATE plugin_oel_tools_teachdoc SET title = :title, behavior = :behavior, leveldoc = :leveldoc'
        .' WHERE id = :page AND (id = :top OR id_parent = :top)',
        ['title' => $title, 'behavior' => (int) $behavior, 'leveldoc' => (int) $leveldoc, 'page' => (int) $idPage, 'top' => (int) $idPageTop]
    );
}

/**
 * Deletes (type_node -1) a page of the project $idPageTop, or the project itself: a page of another project is never
 * touched.
 */
function hide_oel_tools_page($idPage, $idPageTop): void
{
    (new VirtualDatabase())->execute(
        'UPDATE plugin_oel_tools_teachdoc SET type_node = -1 WHERE id = :page AND (id = :top OR id_parent = :top)',
        ['page' => (int) $idPage, 'top' => (int) $idPageTop]
    );
}

/**
 * Whether a page of this project was opened in the editor during the current session.
 */
function oel_ctr_rights_project($idPage): bool
{
    $idPage = (int) $idPage;
    if ($idPage <= 0 || empty($_SESSION['idsessionedition'])) {
        return false;
    }

    $idProject = (int) get_top_page_id($idPage);
    if (0 === $idProject) {
        $idProject = $idPage;
    }

    foreach (explode(';', (string) $_SESSION['idsessionedition']) as $id) {
        $id = (int) $id;
        if ($id > 0 && ($id === $idProject || (int) get_top_page_id($id) === $idProject)) {
            return true;
        }
    }

    return false;
}
