<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\DBAL\Driver\Middleware\AbstractResultMiddleware;
use Doctrine\DBAL\Driver\Result;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * SQL Server and Oracle (beta) only: the number of rows of a SELECT.
 *
 * MySQL tells it as soon as the statement ran, and the legacy code relies on it (Database::num_rows(), course_exists()).
 * The driver of SQL Server answers -1 for a SELECT, and the one of Oracle the number of rows fetched so far. When the
 * number is asked for, the rows that are left are read into memory and counted, and the next fetches are served from
 * there. A statement that returns no columns (UPDATE, DELETE) keeps the count of the driver, which is the one of the
 * rows it changed.
 */
#[Exclude]
final class BufferedRowCountResult extends AbstractResultMiddleware
{
    /**
     * The rows read from the driver before the rest were buffered.
     */
    private int $fetched = 0;

    /**
     * @var list<array<string, mixed>>|null the rows that were left when the number was asked for
     */
    private ?array $buffer = null;

    private int $position = 0;

    public function __construct(
        private readonly Result $result
    ) {
        parent::__construct($result);
    }

    public function fetchNumeric()
    {
        $row = $this->fetchAssociative();

        return false === $row ? false : array_values($row);
    }

    public function fetchAssociative()
    {
        if (null !== $this->buffer) {
            return $this->buffer[$this->position++] ?? false;
        }

        $row = $this->result->fetchAssociative();
        if (false !== $row) {
            ++$this->fetched;
        }

        return $row;
    }

    public function fetchOne()
    {
        $row = $this->fetchNumeric();

        return false === $row ? false : $row[0];
    }

    public function fetchAllNumeric(): array
    {
        $rows = [];
        while (false !== ($row = $this->fetchNumeric())) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function fetchAllAssociative(): array
    {
        $rows = [];
        while (false !== ($row = $this->fetchAssociative())) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function fetchFirstColumn(): array
    {
        $values = [];
        while (false !== ($value = $this->fetchOne())) {
            $values[] = $value;
        }

        return $values;
    }

    public function rowCount(): int
    {
        if (0 === $this->result->columnCount()) {
            return $this->result->rowCount();
        }

        if (null === $this->buffer) {
            $this->buffer = [];
            while (false !== ($row = $this->result->fetchAssociative())) {
                $this->buffer[] = $row;
            }
        }

        return $this->fetched + \count($this->buffer);
    }
}
