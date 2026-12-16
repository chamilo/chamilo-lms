<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Search\Xapian;

use LogicException;

/**
 * Defers document indexing until a caller's database transaction has completed.
 * Outside that scope, indexing retains its existing synchronous behavior.
 */
final class DocumentIndexingDeferral
{
    /**
     * @var list<callable(): void>|null
     */
    private ?array $pending = null;

    public function deferDuring(callable $operation): void
    {
        if (null !== $this->pending) {
            throw new LogicException('Document indexing is already deferred.');
        }

        $this->pending = [];

        try {
            $operation();
            $callbacks = $this->pending;
        } finally {
            // Discard pending work on rollback and restore the normal behavior.
            $this->pending = null;
        }

        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    public function runOrDefer(callable $callback): void
    {
        if (null === $this->pending) {
            $callback();

            return;
        }

        $this->pending[] = $callback;
    }
}
