<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Oracle (beta) only: hands the result of a statement over as an OracleResult.
 */
#[Exclude]
final class OracleStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement)
    {
        parent::__construct($statement);
    }

    public function execute($params = null): Result
    {
        return new BufferedRowCountResult(new OracleResult(parent::execute($params)));
    }
}
