<?php

/* For licensing terms, see /license.txt */

/**
 * This page is used to launch an event when a user clicks
 * on a page linked in a course.
 * - It gets name of URL
 * - It calls the event function
 * - It redirects the user to the linked page.
 *
 * Need the liens.id, user.user_id et cours.code when called
 * ?link_id=$myrow[0]&link_url=$myrow[1]
 * url is given to avoid a new select
 *
 * @author Thomas Depraetere, Hugues Peeters, Christophe Gesch� - original versions
 */
use Chamilo\CoreBundle\Framework\Container;

require_once __DIR__.'/../inc/global.inc.php';
$this_section = SECTION_COURSES;
api_protect_course_script(true);

$linkId = isset($_GET['link_id']) ? (int) $_GET['link_id'] : 0;
$linkInfo = Link::getLinkInfo($linkId);

// The link must be one of the current course.
if ($linkInfo) {
    $link = Container::getLinkRepository()->find($linkId);
    if (null === $link || null === $link->getFirstResourceLinkFromCourseSession(api_get_course_entity())) {
        api_not_allowed(true);
    }
}
if ($linkInfo) {
    $linkUrl = html_entity_decode(Security::remove_XSS($linkInfo['url']));
    // Launch event
    Event::event_link($linkId);

    header('Cache-Control: no-store, no-cache, must-revalidate'); // HTTP/1.1
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache'); // HTTP/1.0
    header("Location: $linkUrl");
    exit;
}
