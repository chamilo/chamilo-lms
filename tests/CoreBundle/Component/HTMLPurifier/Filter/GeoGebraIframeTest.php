<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\HTMLPurifier\Filter;

use Chamilo\CoreBundle\Component\HTMLPurifier\Filter\AllowIframes;
use HTMLPurifier;
use HTMLPurifier_Config;
use PHPUnit\Framework\TestCase;

final class GeoGebraIframeTest extends TestCase
{
    private const SOURCE = 'https://www.geogebra.org/material/iframe/id/sNhPFDEd/width/800/height/500/border/888888/sdz/true';

    public function testOnlyTheCanonicalMaterialEmbedIsAllowed(): void
    {
        $html = AllowIframes::buildGeoGebraIframe(self::SOURCE);
        self::assertNotNull($html);
        self::assertStringContainsString('src="'.self::SOURCE.'"', $html);
        self::assertStringContainsString('sandbox="allow-scripts allow-same-origin"', $html);
        self::assertStringContainsString('referrerpolicy="no-referrer"', $html);
        self::assertStringNotContainsString('allow-top-navigation', $html);

        foreach ([
            str_replace('https:', 'http:', self::SOURCE),
            str_replace('www.geogebra.org', 'www.geogebra.org.example.com', self::SOURCE),
            str_replace('www.geogebra.org', 'www.geogebra.org@example.com', self::SOURCE),
            str_replace('sNhPFDEd', '../x', self::SOURCE),
            str_replace('sNhPFDEd', 'a%2Fb', self::SOURCE),
            str_replace('/width/800', '/width/8000', self::SOURCE),
            self::SOURCE.'?redirect=https://example.com',
            self::SOURCE.'" onload="alert(1)',
            'https://www.geogebra.org/m/sNhPFDEd',
            'javascript:alert(1)',
        ] as $invalid) {
            self::assertNull(AllowIframes::buildGeoGebraIframe($invalid));
        }
    }

    public function testPurifierRebuildsTheIframeWithoutForwardingUnsafeAttributes(): void
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.DefinitionImpl', null);
        $config->set('HTML.Allowed', 'p,img[class|src|title|width|height|style],a[href]');
        $config->set('Filter.Custom', [new AllowIframes()]);
        $purifier = new HTMLPurifier($config);

        $result = $purifier->purify('<p><iframe src="'.self::SOURCE.'" onload="alert(1)" srcdoc="evil" width="10"></iframe></p>');

        self::assertStringContainsString(AllowIframes::buildGeoGebraIframe(self::SOURCE), $result);
        self::assertStringNotContainsString('onload', $result);
        self::assertStringNotContainsString('srcdoc', $result);
        self::assertStringNotContainsString('width="10"', $result);
    }
}
