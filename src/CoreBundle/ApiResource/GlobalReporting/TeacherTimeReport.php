<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\GlobalReporting;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Chamilo\CoreBundle\State\GlobalReporting\TeacherTimeProvider;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/admin/teacher-time',
            name: 'get_admin_teacher_time',
            provider: TeacherTimeProvider::class,
            cacheHeaders: ['public' => false, 'max_age' => 0, 'shared_max_age' => 0],
            security: "is_granted('ROLE_ADMIN')",
        ),
        new Get(
            uriTemplate: '/global-reporting/teacher-time',
            name: 'get_session_teacher_time',
            provider: TeacherTimeProvider::class,
            cacheHeaders: ['public' => false, 'max_age' => 0, 'shared_max_age' => 0],
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_SESSION_MANAGER') or is_granted('ROLE_TEACHER')",
        ),
    ],
)]
final class TeacherTimeReport
{
    #[ApiProperty(identifier: true)]
    public string $id = 'teacher_time';
    public string $title = '';
    public string $subtitle = '';
    public array $options = [];
    public array $filters = [];
    public array $headers = [];
    public array $rows = [];
}
