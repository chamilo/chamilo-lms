<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Translation;

use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Translation\SubLanguageCatalogue;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class SubLanguageCatalogueTest extends TestCase
{
    public function testCustomTermsRoundTripWithoutTouchingOtherTranslations(): void
    {
        $root = sys_get_temp_dir().'/chamilo-language-'.bin2hex(random_bytes(8));
        $fs = new Filesystem();
        $fs->mkdir([$root.'/translations', $root.'/var/translations']);

        try {
            $header = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n";
            $fs->dumpFile($root.'/translations/messages.en_US.po', $header."msgid \"Search\"\nmsgstr \"Search\"\n\nmsgid \"Search results\"\nmsgstr \"Search results\"\n");
            $fs->dumpFile($root.'/translations/messages.fr_FR.po', $header."msgid \"Search\"\nmsgstr \"Rechercher\"\n");
            $parent = (new Language())->setIsocode('fr_FR');
            $child = (new Language())->setIsocode('fr_123')->setParent($parent);
            $catalogue = new SubLanguageCatalogue($root);
            $catalogue->create($child);
            $results = $catalogue->search($child, 'Search', 0, 1);
            self::assertSame(2, $results['total']);
            self::assertSame('Rechercher', $results['items'][0]['parent']);
            self::assertSame('', $results['items'][0]['translation']);
            $translation = 'A "$1" \ value'."\nNext\tline";
            self::assertTrue($catalogue->save($child, 'Search', $translation, ''));
            self::assertTrue($catalogue->save($child, 'Search results', 'Results', ''));
            self::assertFalse($catalogue->save($child, 'Search', 'Stale', ''));
            self::assertSame($translation, $catalogue->search($child, 'Search', 0, 2)['items'][0]['translation']);
            self::assertTrue($catalogue->save($child, 'Search', '', $translation));
            $results = $catalogue->search($child, 'Search', 0, 2);
            self::assertSame('', $results['items'][0]['translation']);
            self::assertSame('Results', $results['items'][1]['translation']);
        } finally {
            $fs->remove($root);
        }
    }

    public function testSearchMatchesSourceParentAndCustomTermsBeforePagination(): void
    {
        $root = sys_get_temp_dir().'/chamilo-language-'.bin2hex(random_bytes(8));
        $fs = new Filesystem();
        $fs->mkdir([$root.'/translations', $root.'/var/translations']);

        try {
            $header = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n";
            $fs->dumpFile($root.'/translations/messages.en_US.po', $header."msgid \"Search\"\nmsgstr \"Search\"\n\nmsgid \"Find users\"\nmsgstr \"Search users\"\n\nmsgid \"Home\"\nmsgstr \"Home\"\n");
            $fs->dumpFile($root.'/translations/messages.es.po', $header."msgid \"Search\"\nmsgstr \"Buscar\"\n\nmsgid \"Find users\"\nmsgstr \"Buscar usuarios\"\n\nmsgid \"Home\"\nmsgstr \"Inicio\"\n");
            $parent = (new Language())->setIsocode('es');
            $child = (new Language())->setIsocode('es_123')->setParent($parent);
            $catalogue = new SubLanguageCatalogue($root);
            $catalogue->create($child);

            $first = $catalogue->search($child, 'BUSCAR', 0, 1);
            self::assertSame(2, $first['total']);
            self::assertSame(['Search'], array_column($first['items'], 'key'));
            $second = $catalogue->search($child, 'Buscar', 1, 1);
            self::assertSame(2, $second['total']);
            self::assertSame(['Find users'], array_column($second['items'], 'key'));
            self::assertSame(['Search', 'Find users'], array_column($catalogue->search($child, 'Search', 0, 10)['items'], 'key'));
            self::assertSame(['Find users'], array_column($catalogue->search($child, 'Find', 0, 10)['items'], 'key'));

            self::assertTrue($catalogue->save($child, 'Search', 'Búsqueda personalizada QA', ''));
            $custom = $catalogue->search($child, 'BÚSQUEDA', 0, 10);
            self::assertSame(1, $custom['total']);
            self::assertSame('Search', $custom['items'][0]['key']);
            self::assertSame('Buscar', $custom['items'][0]['parent']);
            self::assertSame('Búsqueda personalizada QA', $custom['items'][0]['translation']);
            self::assertSame(2, $catalogue->search($child, 'Buscar', 0, 10)['total']);
            self::assertTrue($catalogue->save($child, 'Search', '', 'Búsqueda personalizada QA'));
            self::assertSame(['items' => [], 'total' => 0], $catalogue->search($child, 'BÚSQUEDA', 0, 10));
            self::assertSame(['items' => [], 'total' => 0], $catalogue->search($child, 'No matching term', 0, 10));
        } finally {
            $fs->remove($root);
        }
    }

    public function testMainLanguageCannotBeUsedAsCustomFile(): void
    {
        $this->expectException(RuntimeException::class);
        (new SubLanguageCatalogue(sys_get_temp_dir()))->path((new Language())->setIsocode('en_US'));
    }

    public function testAmbiguousEntryIsNotRewritten(): void
    {
        $this->expectException(RuntimeException::class);
        SubLanguageCatalogue::replaceTerm("msgctxt \"Context\"\nmsgid \"Search\"\nmsgstr \"Original\"\n", 'Search', 'New');
    }
}
