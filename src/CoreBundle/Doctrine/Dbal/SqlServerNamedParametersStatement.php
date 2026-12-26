<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * SQL Server (beta) only: a statement whose named parameter (":courseId") is used more than once.
 *
 * MySQL, PostgreSQL and SQLite accept it; the driver of SQL Server does not ("COUNT field incorrect"). The statement was
 * rewritten with a "?" for each use (SqlServerSqlRewriter::expandRepeatedNamedParameters()), and the values the caller
 * binds by name are bound here to every position that name has.
 */
#[Exclude]
final class SqlServerNamedParametersStatement extends AbstractStatementMiddleware
{
    /**
     * @var array<string, array{0: mixed, 1: ParameterType}>
     */
    private array $values = [];

    /**
     * @param list<string> $names the name of each "?" of the statement, in order, without the colon
     */
    public function __construct(
        private readonly Statement $inner,
        private readonly array $names,
    ) {
        parent::__construct($inner);
    }

    public function bindValue($param, $value, $type = ParameterType::STRING)
    {
        $this->values[ltrim((string) $param, ':')] = [$value, $type];

        return true;
    }

    public function bindParam($param, &$variable, $type = ParameterType::STRING, $length = null)
    {
        $this->values[ltrim((string) $param, ':')] = [$variable, $type];

        return true;
    }

    public function execute($params = null): Result
    {
        if (\is_array($params)) {
            foreach ($params as $name => $value) {
                $this->values[ltrim((string) $name, ':')] = [$value, ParameterType::STRING];
            }
        }
        foreach ($this->names as $position => $name) {
            if (isset($this->values[$name])) {
                [$value, $type] = $this->values[$name];
                $this->inner->bindValue($position + 1, $value, $type);
            }
        }

        return new BufferedRowCountResult($this->inner->execute());
    }
}
