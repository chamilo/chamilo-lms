<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;

/**
 * These files are a complete rework of the forum. The database structure is
 * based on phpBB but all the code is rewritten. A lot of new functionalities
 * are added:
 * - forum categories and forums can be sorted up or down, locked or made invisible
 * - consistent and integrated forum administration
 * - forum options:     are students allowed to edit their post?
 *                      moderation of posts (approval)
 *                      reply only forums (students cannot create new threads)
 *                      multiple forums per group
 * - sticky messages
 * - new view option: nested view
 * - quoting a message.
 *
 * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
 * @copyright Ghent University
 */
require_once __DIR__.'/../inc/global.inc.php';

$cid = isset($_REQUEST['cid']) ? (int) $_REQUEST['cid'] : null;
$sid = isset($_REQUEST['sid']) ? (int) $_REQUEST['sid'] : null;

// A notice for unauthorized people.
api_protect_course_script(true, false, '', $cid);

$nameTools = get_lang('Forums');

$forumId = isset($_GET['forum']) ? (int) $_GET['forum'] : 0;
$threadId = isset($_GET['thread']) ? (int) $_GET['thread'] : 0;

$repo = Container::getForumRepository();
$forumEntity = null;
if (!empty($forumId)) {
    /** @var CForum $forumEntity */
    $forumEntity = $repo->find($forumId);
}

$repoThread = Container::getForumThreadRepository();
$threadEntity = null;
if (!empty($threadId)) {
    /** @var CForumThread $threadEntity */
    $threadEntity = $repoThread->find($threadId);
}

$courseEntity = api_get_course_entity($cid);
$sessionEntity = api_get_session_entity($sid);

// The thread has to belong to the forum, and the current user has to be allowed to read it.
if (null === $forumEntity || null === $threadEntity || null === $courseEntity
    || (int) $threadEntity->getForum()?->getIid() !== (int) $forumEntity->getIid()
    || !$forumEntity->getResourceNode()->getResourceLinks()->exists(
        static fn ($key, $link) => (int) $link->getCourse()?->getId() === (int) $courseEntity->getId()
    )
    || !Container::getAuthorizationChecker()->isGranted('VIEW', $threadEntity->getResourceNode())
) {
    api_not_allowed(false);
}

/* Is the user allowed here? */
// if the user is not a course administrator and the forum is hidden
// then the user is not allowed here.
if (!api_is_allowed_to_create_course()
    && (
        false == $forumEntity->isVisible($courseEntity)
        || false == $threadEntity->isVisible($courseEntity)
    )
) {
    api_not_allowed(false);
}

// Learners only read the visible posts (approved ones in a moderated forum) and their own.
$visibility = '';
if (!api_is_allowed_to_edit(false, true)) {
    $approved = 'posts.visible = 1';
    if ($forumEntity->isModerated()) {
        $approved .= ' AND (posts.status IS NULL OR posts.status = '.CForumPost::STATUS_VALIDATED.')';
    }
    $visibility = ' AND (('.$approved.') OR posts.poster_id = '.api_get_user_id().')';
}

$table_posts = Database::get_course_table(TABLE_FORUM_POST);
$table_users = Database::get_main_table(TABLE_MAIN_USER);

$sql = "SELECT username, firstname, lastname, u.id, post_date, title as post_title, post_text
        FROM $table_posts posts
        INNER JOIN $table_users u
        ON (posts.poster_id = u.id)
        WHERE
            posts.thread_id='".(int) $threadEntity->getIid()."'
            $visibility
        ORDER BY posts.iid ASC";
$result = Database::query($sql);

$template = new Template('', false, false);

$content = '<table width="100%" height="100%" cellspacing="5" border="0">';
while ($row = Database::fetch_array($result)) {
    $content .= '<tr>';
    $content .= '<td rowspan="2" class="forum_message_left">';
    $username = api_htmlentities(sprintf(get_lang('Login: %s'), $row['username']), \ENT_QUOTES);
    if ('0' == $row['id']) {
        $name = $row['poster_name'];
    } else {
        $name = api_get_person_name($row['firstname'], $row['lastname']);
    }
    $content .= Display::tag('span', api_htmlentities($name, \ENT_QUOTES), ['title' => $username]).'<br />';
    $content .= api_convert_and_format_date($row['post_date']).'<br /><br />';

    $content .= '</td>';
    $content .= '<td class="forum_message_post_title">'.Security::remove_XSS($row['post_title']).'</td>';
    $content .= '</tr>';

    $content .= '<tr>';
    $content .= '<td class="forum_message_post_text">'.Security::remove_XSS($row['post_text'], STUDENT).'</td>';
    $content .= '</tr>';
}
$content .= '</table>';

$template->assign('content', $content);
$template->display_no_layout_template();
