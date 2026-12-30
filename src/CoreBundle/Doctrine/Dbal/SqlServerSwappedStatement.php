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
 * A statement whose LIMIT ? OFFSET ? was rewritten as OFFSET ? ... FETCH NEXT ? (see SqlServerSqlRewriter): the caller
 * still binds the count to the first placeholder and the offset to the second, so the two positions are exchanged on
 * their way to the driver.
 */
#[Exclude]
final class SqlServerSwappedStatement extends AbstractStatementMiddleware
{
    /**
     * @param list<int> $swaps 1-based position of the first of two adjacent placeholders to exchange
     */
    public function __construct(
        Statement $statement,
        private readonly array $swaps,
    ) {
        parent::__construct($statement);
    }

    public function bindValue($param, $value, $type = ParameterType::STRING)
    {
        return parent::bindValue($this->swapped($param), $value, $type);
    }

    public function bindParam($param, &$variable, $type = ParameterType::STRING, $length = null)
    {
        return parent::bindParam($this->swapped($param), $variable, $type, $length);
    }

    public function execute($params = null): Result
    {
        if (\is_array($params) && array_is_list($params)) {
            foreach ($this->swaps as $position) {
                if (\array_key_exists($position - 1, $params) && \array_key_exists($position, $params)) {
                    [$params[$position - 1], $params[$position]] = [$params[$position], $params[$position - 1]];
                }
            }
        }

        return new BufferedRowCountResult(parent::execute($params));
    }

    private function swapped(int|string $param): int|string
    {
        if (!\is_int($param)) {
            return $param;
        }
        foreach ($this->swaps as $position) {
            if ($param === $position) {
                return $position + 1;
            }
            if ($param === $position + 1) {
                return $position;
            }
        }

        return $param;
    }
}
