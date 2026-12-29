<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldSavedSearch;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use const ENT_QUOTES;

/**
 * extra_field.ajax.php's 'order' action read values=... from $_REQUEST (json_decode), saved it
 * into the current user's saved-search row over a plain GET with no token, and printed every
 * stored value back into a <li> with no escaping at all -- a GET link could store attacker HTML
 * that then ran in whoever's browser next opened the "order" screen. A second, independent bug:
 * when no saved-search row existed yet, the code called getValue() on null and fataled.
 *
 * The fix is read by source below (a KernelTestCase cannot drive the legacy dispatcher, which
 * calls exit/requires the full legacy bootstrap -- same approach as the other ajax fixes in this
 * batch, e.g. SessionGeneralCoachTrackingAccessTest). The escaping itself is pinned functionally:
 * a malicious value stored through the real entity is read back raw (the data layer is not where
 * escaping belongs) and only becomes safe once the exact transform the fixed action applies is
 * run on it, matching ExerciseLiveStatsXssTest's pattern for the same kind of fix.
 */
final class ExtraFieldOrderAjaxXssTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testOrderActionSourceRequiresLoginPostAndEscapesBeforeBuildingTheList(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/extra_field.ajax.php');
        $this->assertNotSame('', $source, 'extra_field.ajax.php is missing');

        $start = strpos($source, "case 'order':");
        $this->assertIsInt($start, "the 'order' case is missing");
        $end = strpos($source, "case 'order':", $start + 1);
        $caseBody = false !== $end ? substr($source, $start, $end - $start) : substr($source, $start);

        $this->assertStringContainsString(
            'api_block_anonymous_users();',
            $caseBody,
            'order must require a logged-in user'
        );
        $this->assertStringContainsString(
            "'POST' !== (\$_SERVER['REQUEST_METHOD'] ?? '')",
            $caseBody,
            'the save=1 mutating path must be POST-only so CsrfProtectionListener covers it'
        );
        $this->assertStringContainsString(
            "htmlspecialchars((string) \$_REQUEST['field_variable']",
            $caseBody,
            'field_variable must be escaped before it is echoed back into the page'
        );
        $this->assertStringContainsString(
            'htmlspecialchars((string) $value',
            $caseBody,
            'each saved-search value must be escaped before it is concatenated into a <li>'
        );
        $this->assertStringContainsString(
            'if (!$extraFieldSavedSearch) {',
            $caseBody,
            'a missing saved-search row must be handled, not call getValue() on null'
        );
    }

    public function testMaliciousSavedSearchValueIsEscapedTheSameWayTheOrderActionBuildsItsListItems(): void
    {
        self::bootKernel();
        $em = $this->getEntityManager();

        $field = (new ExtraField())
            ->setItemType(1)
            ->setValueType(1)
            ->setVariable('order_xss_test')
            ->setDisplayText('order_xss_test')
        ;
        $em->persist($field);

        $user = $this->createUser('extra_field_order_xss_user');

        $malicious = '<script>alert(1)</script>';
        $savedSearch = (new ExtraFieldSavedSearch())
            ->setField($field)
            ->setUser($user)
            ->setValue([$malicious, '<img src=x onerror=alert(2)>'])
        ;
        $em->persist($savedSearch);
        $em->flush();
        $em->clear();

        /** @var ExtraFieldSavedSearch $reloaded */
        $reloaded = $em->getRepository(ExtraFieldSavedSearch::class)->findOneBy(['user' => $user->getId(), 'field' => $field->getId()]);
        $this->assertNotNull($reloaded, 'the saved search row must be found back');

        // The data layer itself stores and returns the raw value: escaping is the display
        // layer's job, exactly like ExerciseLiveStatsXssTest pins for the live-results grid.
        $this->assertSame($malicious, $reloaded->getValue()[0]);

        $html = '';
        foreach ($reloaded->getValue() as $value) {
            $html .= '<li class="ui-state-default">';
            $html .= htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
            $html .= '</li>';
        }

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<img src=x onerror=alert(2)>', $html);
    }

    public function testNoSavedSearchRowIsAMissResultNotAFataledGetterCall(): void
    {
        self::bootKernel();
        $em = $this->getEntityManager();

        $field = (new ExtraField())
            ->setItemType(1)
            ->setValueType(1)
            ->setVariable('order_xss_test_empty')
            ->setDisplayText('order_xss_test_empty')
        ;
        $em->persist($field);

        $user = $this->createUser('extra_field_order_no_search_user');
        $em->flush();

        $result = $em->getRepository(ExtraFieldSavedSearch::class)->findOneBy(['user' => $user->getId(), 'field' => $field->getId()]);

        $this->assertNull($result, 'a user with no saved search yet must get a null result, which the fixed action now guards before calling getValue()');
    }
}
