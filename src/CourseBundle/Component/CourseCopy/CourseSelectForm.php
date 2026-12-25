<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CourseBundle\Component\CourseCopy;

use Chamilo\CoreBundle\Framework\Container;

/**
 * Titles of the resources of a course copy.
 *
 * @author Bart Mollet <bart.mollet@hogent.be>
 * @author Julio Montoya <gugli100@gmail.com>
 */
class CourseSelectForm
{
    /**
     * @return array
     */
    public static function getResourceTitleList()
    {
        $list = [];
        $list[RESOURCE_ASSET] = Container::getTranslator()->trans('Assets');
        $list[RESOURCE_GRADEBOOK] = Container::getTranslator()->trans('Assessments');
        $list[RESOURCE_EVENT] = Container::getTranslator()->trans('Events');
        $list[RESOURCE_ANNOUNCEMENT] = Container::getTranslator()->trans('Announcements');
        $list[RESOURCE_DOCUMENT] = Container::getTranslator()->trans('Documents');
        $list[RESOURCE_LINK] = Container::getTranslator()->trans('Links');
        $list[RESOURCE_COURSEDESCRIPTION] = Container::getTranslator()->trans('Course Description');
        $list[RESOURCE_FORUM] = Container::getTranslator()->trans('Forums');
        $list[RESOURCE_FORUMCATEGORY] = Container::getTranslator()->trans('Forum category');
        $list[RESOURCE_QUIZ] = Container::getTranslator()->trans('Tests');
        $list[RESOURCE_TEST_CATEGORY] = Container::getTranslator()->trans('Questions category');
        $list[RESOURCE_LEARNPATH] = Container::getTranslator()->trans('Learning path');
        $list[RESOURCE_LEARNPATH_CATEGORY] = Container::getTranslator()->trans('Learning path categories');
        $list[RESOURCE_SCORM] = 'SCORM';
        $list[RESOURCE_TOOL_INTRO] = Container::getTranslator()->trans('Tool introduction');
        $list[RESOURCE_SURVEY] = Container::getTranslator()->trans('Survey');
        $list[RESOURCE_GLOSSARY] = Container::getTranslator()->trans('Glossary');
        $list[RESOURCE_WIKI] = Container::getTranslator()->trans('Group wiki');
        $list[RESOURCE_THEMATIC] = Container::getTranslator()->trans('Thematic');
        $list[RESOURCE_ATTENDANCE] = Container::getTranslator()->trans('Attendance');
        $list[RESOURCE_WORK] = Container::getTranslator()->trans('Assignments');

        return $list;
    }
}
