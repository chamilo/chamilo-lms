<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelColorTheme;
use Chamilo\CoreBundle\Entity\ColorTheme;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\ThemeHelper;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class ThemeHelperTest extends TestCase
{
    /**
     * A portal must not offer the themes of another one.
     */
    public function testSelectableThemesComeFromTheCurrentUrl(): void
    {
        $current = $this->urlWithThemes(['ocean' => 'ocean blue', 'forest' => 'Forest']);
        $first = $this->urlWithThemes(['chamilo' => 'Chamilo']);

        $this->assertSame(['forest' => 'Forest', 'ocean' => 'ocean blue'], $this->themeHelper($current, $first)->getSelectableThemes());
    }

    public function testSelectableThemesFallBackToTheFirstUrl(): void
    {
        $first = $this->urlWithThemes(['chamilo' => 'Chamilo']);

        $this->assertSame(['chamilo' => 'Chamilo'], $this->themeHelper(new AccessUrl(), $first)->getSelectableThemes());
    }

    /**
     * The title is free text and two themes may share it: both must stay in the list.
     */
    public function testThemesWithTheSameTitleAreBothSelectable(): void
    {
        $url = $this->urlWithThemes(['school' => 'School', 'school-1' => 'School']);

        $this->assertSame(['school', 'school-1'], array_keys($this->themeHelper($url, $url)->getSelectableThemes()));
    }

    /**
     * @param array<string, string> $themes slug => title
     */
    private function urlWithThemes(array $themes): AccessUrl
    {
        $url = new AccessUrl();
        foreach ($themes as $slug => $title) {
            $url->addColorTheme((new AccessUrlRelColorTheme())->setColorTheme((new ColorTheme())->setTitle($title)->setSlug($slug)));
        }

        return $url;
    }

    /**
     * Only the access URL matters here, and the class is final with a dozen services.
     */
    private function themeHelper(AccessUrl $current, AccessUrl $first): ThemeHelper
    {
        $accessUrlHelper = $this->createStub(AccessUrlHelper::class);
        $accessUrlHelper->method('getCurrent')->willReturn($current);
        $accessUrlHelper->method('getFirstAccessUrl')->willReturn($first);

        $helper = (new ReflectionClass(ThemeHelper::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(ThemeHelper::class, 'accessUrlHelper'))->setValue($helper, $accessUrlHelper);

        return $helper;
    }
}
