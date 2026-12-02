<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Middleware;

use Componenta\CQRS\Command\Exception\TransactionBoundaryException;
use Componenta\CQRS\Command\Exception\TransactionRollbackException;
use Componenta\CQRS\Command\OperationInterface;
use Cycle\Database\Database;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Driver\SQLite\SQLiteDriver;
use Cycle\Database\Exception\StatementException\ConstrainException;
use Throwable;

/**
 * Wraps downstream command execution in a database transaction.
 *
 * Middleware ordering is application configuration. With retry outside this
 * middleware each retry attempt gets its own transaction; with retry inside
 * this middleware all attempts share the surrounding transaction.
 */
final readonly class TransactionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private DatabaseInterface $database,
    ) {
    }

    /** @throws Throwable */
    public function execute(OperationInterface $operation, OperationHandlerInterface $handler): OperationInterface
    {
        if (!$this->database->begin()) {
            throw TransactionBoundaryException::forPhase('begin');
        }

        $committing = false;
        try {
            $operation = $handler->handle($operation);

            $committing = true;
            if (!$this->database->commit()) {
                throw TransactionBoundaryException::forPhase('commit');
            }

            return $operation;
        } catch (Throwable $e) {
            try {
                if (!$this->rollback($committing, $e)) {
                    throw TransactionBoundaryException::forPhase('rollback');
                }
            } catch (Throwable $rollbackFailure) {
                throw new TransactionRollbackException($e, $rollbackFailure);
            }

            throw $e;
        }
    }

    private function rollback(bool $committing, Throwable $failure): bool
    {
        if ($committing && $failure instanceof ConstrainException && $this->database instanceof Database) {
            $driver = $this->database->getDriver();
            if ($driver instanceof SQLiteDriver && $driver->getTransactionLevel() === 0) {
                // Cycle has lowered its level before PDO rejects the top-level commit.
                // SQLite still has an open transaction, so roll it back at the driver boundary.
                $driver->execute('ROLLBACK');

                return true;
            }
        }

        return $this->database->rollback();
    }
}
