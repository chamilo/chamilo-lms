<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Service\Reporting\ActivitiesAuditValue;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ActivitiesAuditValueTest extends TestCase
{
    public function testScalarMetadataAndPrivateValues(): void
    {
        self::assertSame('42', ActivitiesAuditValue::format('user_id', '42', false));
        self::assertSame('<script>alert(1)</script>', ActivitiesAuditValue::format('course_code', '<script>alert(1)</script>', false));
        self::assertNull(ActivitiesAuditValue::format('validation_token', '{"hash":"private"}', false));
        self::assertNull(ActivitiesAuditValue::format('message_data', '{"body":"private"}', false));
        self::assertNull(ActivitiesAuditValue::format('unknown_type', 'private', false));
        self::assertNull(ActivitiesAuditValue::format('path', 'https://user:secret@example.test/', false));
        self::assertNull(ActivitiesAuditValue::format('user_object', 'a:1:{invalid', false));
        self::assertNull(ActivitiesAuditValue::format('user_object', serialize(new stdClass()), false));
    }

    public function testUserObjectAllowsOnlyMetadataAndMasksIp(): void
    {
        $payload = serialize(['id' => 42, 'username' => 'test', 'password' => 'hidden-secret', 'email' => 'hidden@example.test', 'ip' => '192.0.2.1']);
        $visible = ActivitiesAuditValue::format('user_object', $payload, false);
        self::assertNotNull($visible);
        self::assertStringContainsString('192.0.2.1', $visible);
        self::assertStringNotContainsString('hidden', $visible);
        $hidden = ActivitiesAuditValue::format('user_object', $payload, true);
        self::assertSame('{"id":42,"username":"test"}', $hidden);
        self::assertSame('[...]', ActivitiesAuditValue::format('course_code', '2001:db8::1', true));
        self::assertSame('[...]', ActivitiesAuditValue::format('course_code', '192.0.2.1', true));
    }

    public function testBoundedStructuredValue(): void
    {
        $payload = serialize(['count' => 1, 'nested' => ['api_key' => 'private', 'path' => 'dir\file']]);
        $value = ActivitiesAuditValue::format('work_data_array', $payload, false);
        self::assertNotNull($value);
        self::assertSame(['count' => 1, 'nested' => ['path' => 'dir\file']], json_decode($value, true));
        self::assertNull(ActivitiesAuditValue::format('course_code', str_repeat('x', ActivitiesAuditValue::MAX_BYTES + 1), false));
        self::assertSame(2000, mb_strlen((string) ActivitiesAuditValue::format('course_code', str_repeat('x', 3000), false)));
        $cycle = [];
        $cycle['self'] = &$cycle;
        self::assertNotNull(ActivitiesAuditValue::format('work_data_array', serialize($cycle), false));
    }
}
