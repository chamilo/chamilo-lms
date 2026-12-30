<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use FormValidator;
use HTML_QuickForm_Rule_UsernameAvailable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The "username_available" form rule (inc/lib/formvalidator/Rule/UsernameAvailable.php), used by the registration
 * and profile forms: true when no other account holds the username.
 */
final class W2bUsernameAvailableRuleTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function user(string $username): int
    {
        return (int) $this->createUser($username)->getId();
    }

    private function validate(mixed $username, mixed $current = null): bool
    {
        return (new HTML_QuickForm_Rule_UsernameAvailable())->validate($username, $current);
    }

    public function testAFreeUsernameIsAvailable(): void
    {
        $this->assertTrue($this->validate('w2b_free_name'));
    }

    public function testATakenUsernameIsNotAvailable(): void
    {
        $this->user('w2b_taken');

        $this->assertFalse($this->validate('w2b_taken'));
        $this->assertTrue($this->validate('w2b_taken_not'));
    }

    public function testTheMatchIsExactBesidesCaseAndTrailingSpaces(): void
    {
        $this->user('w2b_exact');

        $this->assertTrue($this->validate('w2b_exac'));
        $this->assertTrue($this->validate('w2b_exact2'));
        $this->assertTrue($this->validate('w2b%'));
        $this->assertTrue($this->validate('w2b_exac_'));
        // PINNED: the column collation ignores the case.
        $this->assertFalse($this->validate('W2B_EXACT'));
    }

    public function testTheCurrentUsernameOfTheAccountDoesNotCountAgainstItself(): void
    {
        $this->user('w2b_mine');

        $this->assertTrue($this->validate('w2b_mine', 'w2b_mine'));
        // Only that one account is excluded: another holder of a different name still counts.
        $this->user('w2b_other');
        $this->assertFalse($this->validate('w2b_other', 'w2b_mine'));
        $this->assertFalse($this->validate('w2b_mine', 'w2b_someone_else'));
    }

    public function testTheCurrentUsernameComparisonIgnoresCaseLikeTheMatch(): void
    {
        $this->user('w2b_case');

        $this->assertTrue($this->validate('w2b_case', 'W2B_CASE'));
        $this->assertTrue($this->validate('W2B_CASE', 'w2b_case'));
    }

    public function testNoCurrentUsernameExcludesNobody(): void
    {
        $this->user('w2b_nobody');

        $this->assertFalse($this->validate('w2b_nobody', null));
        $this->assertFalse($this->validate('w2b_nobody', ''));
    }

    public function testSoftDeletedAndInactiveAccountsStillHoldTheirUsername(): void
    {
        $deleted = $this->user('w2b_deleted');
        $inactive = $this->user('w2b_inactive');
        $this->conn()->executeStatement('UPDATE user SET active = -2 WHERE id = ?', [$deleted]);
        $this->conn()->executeStatement('UPDATE user SET active = 0 WHERE id = ?', [$inactive]);

        $this->assertFalse($this->validate('w2b_deleted'));
        $this->assertFalse($this->validate('w2b_inactive'));
    }

    public function testQuotesWildcardsAndInjectionAreOnlyData(): void
    {
        $this->user("w2b_o'brien");
        $this->user('w2b_back\slash');

        $this->assertFalse($this->validate("w2b_o'brien"));
        $this->assertFalse($this->validate('w2b_back\slash'));
        $this->assertTrue($this->validate("x' OR '1'='1"));
        $this->assertTrue($this->validate('w2b_free', "x' OR '1'='1"));
        $this->assertTrue($this->validate("w2b_o'brien", "w2b_o'brien"));
    }

    public function testAnEmailShapedValueIsLookedUpAsAUsername(): void
    {
        // registration.php applies the rule to the e-mail field when login_is_email is on.
        $this->user('w2b_login@example.com');

        $this->assertFalse($this->validate('w2b_login@example.com'));
        $this->assertTrue($this->validate('w2b_other@example.com'));
    }

    public function testAnEmptyUsernameIsAvailableWhenNoAccountHasAnEmptyOne(): void
    {
        $this->assertTrue($this->validate(''));
    }

    public function testAnAccountWithAnEmptyUsernameIsNeverCountedWhenNoCurrentUsernameIsGiven(): void
    {
        // PINNED QUIRK: the rule always adds "AND username != <current>", a missing current username being the
        // empty string, so an account with an empty username cannot block the empty username.
        $id = $this->user('w2b_blank');
        $this->conn()->executeStatement("UPDATE user SET username = '' WHERE id = ?", [$id]);

        $this->assertTrue($this->validate(''));
        $this->assertTrue($this->validate('', null));
        // Oracle stores the empty username as NULL, which no comparison matches: nothing blocks the empty username.
        $this->assertSame(!$this->isOracle(), !$this->validate('', 'w2b_whoever'));
    }

    public function testTrailingSpacesFollowTheColumnCollation(): void
    {
        $this->user('w2b_pad');

        // PINNED: the comparison pads with spaces (Oracle compares a VARCHAR2 without padding: the trailing spaces count).
        $this->assertSame($this->isOracle(), $this->validate('w2b_pad  '));
        $this->assertTrue($this->validate(' w2b_pad'));
    }

    public function testTheRuleWorksThroughTheFormRegistryWithItsCurrentUsernameOption(): void
    {
        $this->user('w2b_form_taken');
        $this->user('w2b_form_self');

        foreach ([
            ['w2b_form_taken', null, false],
            ['w2b_form_new', null, true],
            ['w2b_form_self', 'w2b_form_self', true],
            ['w2b_form_taken', 'w2b_form_self', false],
        ] as [$submitted, $current, $valid]) {
            $_POST = ['username' => $submitted, '_qf__w2b_form' => ''];
            $_REQUEST = $_POST;
            $form = new FormValidator('w2b_form', 'post', '', '', [], FormValidator::LAYOUT_BOX);
            $form->addText('username', 'Username', false);
            $form->addRule('username', 'In use', 'username_available', $current);
            $this->assertSame($valid, $form->validate(), $submitted.' / '.var_export($current, true));
        }
        $_POST = [];
        $_REQUEST = [];
    }

    public function testNumericValuesAreComparedAsStrings(): void
    {
        $this->user('12345');

        $this->assertFalse($this->validate('12345'));
        $this->assertFalse($this->validate(12345));
        $this->assertTrue($this->validate(1234));
    }
}
