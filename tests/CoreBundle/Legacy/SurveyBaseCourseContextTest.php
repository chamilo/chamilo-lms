<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * From a session, the surveys of the base course are only changed by its teachers.
 */
final class SurveyBaseCourseContextTest extends TestCase
{
    public function testEveryLegacyPageThatChangesASurveyChecksTheContext(): void
    {
        foreach (['survey.php', 'question.php', 'create_new_survey.php', 'survey_list.php'] as $page) {
            $this->assertStringContainsString(
                'SurveyManager::canModifyInContext(',
                (string) file_get_contents(__DIR__.'/../../../public/main/survey/'.$page),
                $page
            );
        }
    }
}
