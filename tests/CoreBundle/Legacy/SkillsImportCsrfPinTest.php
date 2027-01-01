<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * The skills importer inserts rows from an uploaded file, so a POST that does not come from its own form must import
 * nothing: legacy pages under public/main/ run without a resolved route, so CsrfProtectionListener does not guard
 * them and the form carries its own token. It is a source pin: the page cannot be run by PHPUnit, and it was checked
 * on a live site (no token, a forged one and another session's token import nothing; the real one does, twice in a row).
 */
final class SkillsImportCsrfPinTest extends TestCase
{
    public function testTheFormCarriesTheTokenAndTheImportChecksIt(): void
    {
        $source = $this->source();

        self::assertStringContainsString('$form->protect();', $source, 'The upload form must carry the session token.');
        self::assertMatchesRegularExpression(
            '/if \(\$importSent && !Security::check_token\(\'form\', \$form\)\) \{.*?\$importSent = false;/s',
            $source,
            'A request without the right token must not reach the import.'
        );
        self::assertLessThan(
            strpos($source, 'if ($importSent && 0 !== $_FILES'),
            strpos($source, "Security::check_token('form', \$form)"),
            'The token is checked before the import block.'
        );
    }

    /**
     * The page is displayed again after an import, with the token of the session: clearing or regenerating it in the
     * page left the form with a token that the next submit refused.
     */
    public function testThePageDoesNotConsumeTheTokenItDisplaysAgain(): void
    {
        $source = $this->source();

        self::assertStringNotContainsString('Security::clear_token()', $source);
        self::assertStringNotContainsString('Security::get_token()', $source);
        self::assertStringNotContainsString('$form->validate()', $source, 'validate() consumes the token.');
    }

    private function source(): string
    {
        return (string) file_get_contents(__DIR__.'/../../../public/main/skills/skills_import.php');
    }
}
