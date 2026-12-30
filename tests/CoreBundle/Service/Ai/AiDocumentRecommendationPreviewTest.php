<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\Service\Ai\AiDocumentRecommendationPreview;
use Chamilo\CoreBundle\State\Wiki\WikiPageDiffService;
use PHPUnit\Framework\TestCase;

final class AiDocumentRecommendationPreviewTest extends TestCase
{
    public function testParagraphsAndEntitiesRemainReadable(): void
    {
        $preview = new AiDocumentRecommendationPreview(new WikiPageDiffService());
        $comparison = $preview->compare('<h1>Glossary</h1><p>Company&#039;s costs.</p><p>Second paragraph.</p>', '<h1>Glossary</h1><p>Company\'s costs.</p><p>Second paragraph.</p>');
        self::assertSame($comparison['original'], $comparison['proposed']);
        self::assertSame("Glossary\nCompany's costs.\nSecond paragraph.", implode('', array_column($comparison['original'], 'text')));
    }

    public function testChangesAreSeparatedWithoutRemovingUnchangedText(): void
    {
        $preview = new AiDocumentRecommendationPreview(new WikiPageDiffService());
        $comparison = $preview->compare('<h1>Costs</h1><p>Old definition.</p><p>Conclusion.</p>', '<h1>Costs</h1><p>New definition.</p><p>Conclusion.</p>');
        self::assertSame("Costs\nOld definition.\nConclusion.", implode('', array_column($comparison['original'], 'text')));
        self::assertSame("Costs\nNew definition.\nConclusion.", implode('', array_column($comparison['proposed'], 'text')));
        self::assertContains('deleted', array_column($comparison['original'], 'type'));
        self::assertContains('added', array_column($comparison['proposed'], 'type'));
    }

    public function testLiteralTagsAndEntitiesStayText(): void
    {
        $preview = new AiDocumentRecommendationPreview(new WikiPageDiffService());
        $comparison = $preview->compare('<p>&lt;img&gt; &amp;#039;</p><script>alert(1)</script>', '<p>&lt;img&gt; &amp;#039;</p>');
        self::assertSame([['type' => 'equal', 'text' => '<img> &#039;']], $comparison['original']);
        self::assertSame($comparison['original'], $comparison['proposed']);
    }
}
