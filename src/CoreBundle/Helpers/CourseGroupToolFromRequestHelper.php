<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Tool\ToolChain;
use Symfony\Component\HttpFoundation\Request;

/**
 * The group tool a request works in, read from its route and path, never from its query string.
 */
final class CourseGroupToolFromRequestHelper
{
    /**
     * Pages that are not API Platform operations nor resource routes: the legacy scripts and
     * the Vue routes of each tool.
     */
    private const array PATH_PREFIXES = [
        '/main/forum/' => CourseGroupTool::FORUM,
        '/resources/forum/' => CourseGroupTool::FORUM,
        '/resources/document/' => CourseGroupTool::DOCUMENTS,
        '/main/calendar/' => CourseGroupTool::CALENDAR,
        '/resources/ccalendarevent' => CourseGroupTool::CALENDAR,
        '/main/announcements/' => CourseGroupTool::ANNOUNCEMENTS,
        '/resources/announcement/' => CourseGroupTool::ANNOUNCEMENTS,
        '/main/work/' => CourseGroupTool::WORK,
        '/resources/assignment/' => CourseGroupTool::WORK,
        '/assignments/' => CourseGroupTool::WORK,
        '/main/wiki/' => CourseGroupTool::WIKI,
        '/resources/wiki/' => CourseGroupTool::WIKI,
        '/main/chat/' => CourseGroupTool::CHAT,
        '/resources/chat' => CourseGroupTool::CHAT,
    ];

    public function __construct(
        private readonly ToolChain $toolChain,
    ) {}

    public function getTool(Request $request): ?CourseGroupTool
    {
        // API Platform operations: the tool owning the resource class.
        $resourceClass = $request->attributes->get('_api_resource_class');
        if (\is_string($resourceClass)) {
            $toolAndType = $this->toolChain->getResourceTypeList()[$resourceClass] ?? null;

            return \is_string($toolAndType) ? CourseGroupTool::tryFrom(explode('::', $toolAndType)[0]) : null;
        }

        // Resource routes (/r/{tool}/{type}/...).
        $routeTool = $request->attributes->get('tool');
        if (\is_string($routeTool) && str_starts_with((string) $request->attributes->get('_route'), 'chamilo_core_resource_')) {
            return CourseGroupTool::tryFrom($routeTool);
        }

        $path = $request->getBaseUrl().$request->getPathInfo();
        foreach (self::PATH_PREFIXES as $prefix => $tool) {
            if (str_starts_with($path, $prefix)) {
                return $tool;
            }
        }

        return null;
    }
}
