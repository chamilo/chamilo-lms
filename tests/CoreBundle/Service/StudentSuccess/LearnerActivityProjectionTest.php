<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\StudentSuccess;

use Chamilo\CoreBundle\Service\StudentSuccess\LearnerActivityProjection;
use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;

final class LearnerActivityProjectionTest extends TestCase
{
    public function testOnlyAllowlistedAggregatesCrossProviderBoundary(): void
    {
        $activity = [
            'course' => ['id' => 12345, 'title' => 'PRIVATE_COURSE_TITLE'],
            'context' => ['sessionId' => 98765],
            'student' => ['name' => 'PRIVATE_NAME', 'id' => 56789],
            'teacherPrompt' => 'PRIVATE_TEACHER_INSTRUCTIONS',
            'sections' => [
                'learningPaths' => ['available' => true, 'items' => [
                    ['learningPathId' => 91234, 'progress' => 100, 'title' => 'PRIVATE_TITLE'],
                    ['progress' => 25], ['progress' => 0], ['progress' => null], ['progress' => 'PRIVATE_TEXT'],
                ]],
                'exercises' => ['available' => true, 'items' => [[
                    'attemptId' => 123456, 'score' => 99, 'questions' => [[
                        'studentAnswer' => 'PRIVATE_ANSWER', 'possibleAnswers' => [['correct' => true, 'title' => 'PRIVATE_KEY']],
                    ]],
                ]]],
                'forums' => ['available' => true, 'items' => [['post' => ['message' => 'PRIVATE_POST']]]],
                'assignments' => ['available' => true, 'items' => []],
                'surveys' => ['available' => true, 'items' => [['answers' => ['PRIVATE_SURVEY']]]],
                'attendance' => ['available' => false, 'items' => [['date' => 'PRIVATE_DATE']]],
                'gradebook' => ['available' => true, 'items' => [['score' => 91]]],
                'unexpectedSection' => ['available' => true, 'items' => [['text' => 'PRIVATE_NEW_FIELD']]],
            ],
        ];
        $result = LearnerActivityProjection::project($activity, true);
        self::assertSame([
            'learningPaths' => ['available' => true, 'recordCount' => 5, 'progress' => ['notStarted' => 1, 'inProgress' => 1, 'completed' => 1, 'unknown' => 2]],
            'exercises' => ['available' => true, 'recordCount' => 1],
            'forums' => ['available' => true, 'recordCount' => 1],
            'assignments' => ['available' => true, 'recordCount' => 0],
            'surveys' => ['available' => true, 'recordCount' => 1],
            'attendance' => ['available' => false, 'recordCount' => null],
        ], $result['studentActivity']['sections']);
        self::assertSame(['available' => true], $result['courseAnalysis']);
        self::assertSame('learner', $result['profile']);
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('PRIVATE_', $json);
        self::assertStringNotContainsString('123456', $json);
        self::assertStringNotContainsString('98765', $json);
        self::assertArrayNotHasKey('teacherPrompt', $result);
        self::assertFalse($result['privacy']['answerKeysIncluded']);
        self::assertFalse($result['privacy']['scoresIncluded']);
    }

    public function testMissingSectionsAreNotReportedAsZeroActivity(): void
    {
        $result = LearnerActivityProjection::project([], false);
        self::assertFalse($result['courseAnalysis']['available']);
        foreach ($result['studentActivity']['sections'] as $section) {
            self::assertSame(['available' => false, 'recordCount' => null], $section);
        }
    }
}
