<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Session\DatabaseSessionHandlerFactory;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use SessionHandlerInterface;
use Symfony\Bridge\Doctrine\SchemaListener\PdoSessionHandlerSchemaListener;

/**
 * Adds the php_session table to the schema Doctrine generates.
 *
 * Symfony's listener asks the PDO session handler for the table, and the handler opens its own PDO connection to
 * do so. On Oracle the ORM connects through the oci8 extension, but that PDO connection needs pdo_oci as well, an
 * extension no distribution packages: the installation would stop on a server that has everything the installer
 * asked for. On Oracle the table is therefore described here, with the columns Symfony gives it for that driver,
 * and nothing is opened. Every other platform keeps Symfony's listener.
 */
final class SessionTableSchemaListener
{
    private readonly PdoSessionHandlerSchemaListener $symfonyListener;

    public function __construct(SessionHandlerInterface $sessionHandler)
    {
        $this->symfonyListener = new PdoSessionHandlerSchemaListener($sessionHandler);
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        if (!$event->getEntityManager()->getConnection()->getDatabasePlatform() instanceof OraclePlatform) {
            $this->symfonyListener->postGenerateSchema($event);

            return;
        }

        $schema = $event->getSchema();
        if ($schema->hasTable(DatabaseSessionHandlerFactory::TABLE)) {
            return;
        }

        // The names of the columns are the defaults of PdoSessionHandler, which the handler of the factory keeps.
        $table = $schema->createTable(DatabaseSessionHandlerFactory::TABLE);
        $table->addColumn('sess_id', Types::STRING, ['length' => 128, 'notnull' => true]);
        $table->addColumn('sess_data', Types::BLOB, ['notnull' => true]);
        $table->addColumn('sess_lifetime', Types::INTEGER, ['notnull' => true]);
        $table->addColumn('sess_time', Types::INTEGER, ['notnull' => true]);
        $table->setPrimaryKey(['sess_id']);
        $table->addIndex(['sess_lifetime'], 'sess_lifetime_idx');
    }
}
