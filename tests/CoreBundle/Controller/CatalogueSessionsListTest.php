<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class CatalogueSessionsListTest extends WebTestCase
{
    use ChamiloTestTrait;

    /**
     * The session catalogue holds the same data as the course catalogue, so an anonymous visitor only reads it
     * when the catalogue is published.
     */
    public function testAnonymousIsDeniedWhenCatalogueIsNotPublished(): void
    {
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)->updateSetting('catalog.course_catalog_published', 'false');

        $client->request('GET', '/catalogue/sessions-list');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Only the sessions of the current access URL are listed, and never one an administrator hid from the catalogue.
     */
    public function testListsOnlyCatalogueSessionsOfTheCurrentUrl(): void
    {
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)->updateSetting('catalog.course_catalog_published', 'true');

        $listedId = (int) $this->createSession('Catalogue listed '.uniqid())->getId();
        $hiddenId = (int) $this->createSession('Catalogue hidden '.uniqid())->getId();

        $outsideUrlId = (int) $this->createSession('Catalogue outside URL '.uniqid())->getId();

        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        // The ORM requires an access URL on a session: detach it afterwards, as a session of another URL.
        $connection->delete('access_url_rel_session', ['session_id' => $outsideUrlId]);

        $now = (new DateTime())->format('Y-m-d H:i:s');
        $fieldId = $connection->fetchOne(
            'SELECT id FROM extra_field WHERE item_type = ? AND variable = ?',
            [ExtraField::SESSION_FIELD_TYPE, 'hide_from_catalog']
        );
        if (false === $fieldId) {
            $connection->insert('extra_field', [
                'item_type' => ExtraField::SESSION_FIELD_TYPE,
                'value_type' => ExtraField::FIELD_TYPE_CHECKBOX,
                'variable' => 'hide_from_catalog',
                'display_text' => 'Hide from catalog',
                'visible_to_self' => 1,
                'visible_to_others' => 0,
                'changeable' => 1,
                'filter' => 0,
                'created_at' => $now,
                'auto_remove' => 0,
            ]);
            $fieldId = $connection->lastInsertId();
        }
        $connection->insert('extra_field_values', [
            'field_id' => (int) $fieldId,
            'field_value' => '1',
            'item_id' => $hiddenId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $client->request('GET', '/catalogue/sessions-list');

        self::assertResponseIsSuccessful();
        $ids = array_column(json_decode((string) $client->getResponse()->getContent(), true), 'id');

        self::assertContains($listedId, $ids);
        self::assertNotContains($hiddenId, $ids, 'A session hidden from the catalogue must not be listed.');
        self::assertNotContains($outsideUrlId, $ids, 'A session outside the current access URL must not be listed.');
    }
}
