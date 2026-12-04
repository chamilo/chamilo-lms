<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\CourseToolAccess;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Security\CourseToolAccess\CourseToolAccessFieldTrust;
use Chamilo\CoreBundle\Security\CourseToolAccess\CourseToolAccessRules;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CourseToolAccessRulesTest extends TestCase
{
    public function testDisabledAndBoundaryValues(): void
    {
        self::assertSame([], CourseToolAccessRules::parse(null));
        self::assertSame([], CourseToolAccessRules::parse('[]'));
        $rule = CourseToolAccessRules::parse('[{"course_id":13,"tool":"forum","field":"tool_access_age","operator":"gte","value":18}]')[0];
        self::assertFalse(CourseToolAccessRules::matches($rule, '17'));
        self::assertTrue(CourseToolAccessRules::matches($rule, '18'));
        self::assertTrue(CourseToolAccessRules::matches($rule, '19'));
        self::assertFalse(CourseToolAccessRules::matches($rule, null));
        self::assertFalse(CourseToolAccessRules::matches($rule, '18 years'));
        self::assertFalse(CourseToolAccessRules::matches($rule, '18.5'));
        $rule['operator'] = 'neq';
        self::assertFalse(CourseToolAccessRules::matches($rule, ''));
        self::assertFalse(CourseToolAccessRules::matches($rule, 'unknown'));
        self::assertTrue(CourseToolAccessRules::matches($rule, '17'));
    }

    public function testUnsupportedToolAndUntrustedField(): void
    {
        foreach (['{}', 'bad json', '[{"course_id":13,"tool":"document","field":"tool_access_age","operator":"gte","value":18}]', '[{"course_id":13,"tool":"forum","field":"age","operator":"gte","value":18}]'] as $raw) {
            try {
                CourseToolAccessRules::parse($raw);
                self::fail('An invalid configuration was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $rule = ['value' => 18];
        $field = (new ExtraField())->setItemType(ExtraField::USER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_INTEGER);
        self::assertTrue(CourseToolAccessRules::supportsField($field, $rule));
        self::assertFalse(CourseToolAccessRules::supportsField($field->setChangeable(true), $rule));
        self::assertFalse(CourseToolAccessRules::supportsField($field->setChangeable(false)->setVisibleToSelf(true), $rule));
        self::assertTrue(CourseToolAccessFieldTrust::containsVariable('{"tool_access_\u0061ge":true}', 'tool_access_age'));
        self::assertFalse(CourseToolAccessFieldTrust::containsVariable('["department"]', 'tool_access_age'));
    }
}
