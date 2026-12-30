<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Doctrine\DBAL\Connection;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * The --url option of the commands that clean a multi-URL platform down to one access URL: the records of that URL
 * are kept, the ones of every other URL are deleted.
 */
trait KeepAccessUrlOptionTrait
{
    protected function addKeepUrlOption(): void
    {
        $this->addOption(
            'url',
            null,
            InputOption::VALUE_REQUIRED,
            'Access URL to keep, as listed in Administration > Multiple access URL (e.g. https://campus.example.com/).'
        );
    }

    /**
     * @throws RuntimeException when --url is missing or matches no access URL
     */
    protected function resolveKeepUrlId(InputInterface $input, Connection $connection): int
    {
        $url = trim((string) $input->getOption('url'));
        if ('' === $url) {
            throw new RuntimeException('--url is required: give the access URL to keep.');
        }

        // The trailing slash is optional on the command line, as it is not always typed.
        $ids = $connection->fetchFirstColumn(
            'SELECT id FROM access_url WHERE TRIM(TRAILING \'/\' FROM url) = :url',
            ['url' => rtrim($url, '/')]
        );

        if (1 !== \count($ids)) {
            throw new RuntimeException(\sprintf('No single access URL matches "%s".', $url));
        }

        return (int) $ids[0];
    }
}
