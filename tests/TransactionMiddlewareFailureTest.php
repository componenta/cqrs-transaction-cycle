<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Exception\TransactionRollbackException;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\TransactionMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Cycle\Database\DatabaseInterface;

it('preserves the primary transaction failure when rollback also fails', function (): void {
    $primary = new RuntimeException('handler failed');
    $rollback = new RuntimeException('rollback failed');
    $database = $this->createMock(DatabaseInterface::class);
    $database->expects($this->once())->method('begin')->willReturn(true);
    $database->expects($this->never())->method('commit');
    $database->expects($this->once())->method('rollback')->willThrowException($rollback);
    $handler = new class ($primary) implements OperationHandlerInterface {
        public function __construct(private readonly Throwable $failure)
        {
        }

        public function handle(OperationInterface $operation): OperationInterface
        {
            throw $this->failure;
        }
    };
    $middleware = new TransactionMiddleware($database);

    try {
        $middleware->execute(Operation::create(new stdClass()), $handler);
        test()->fail('Expected rollback failure.');
    } catch (TransactionRollbackException $exception) {
        expect($exception->primaryFailure)->toBe($primary)
            ->and($exception->rollbackFailure)->toBe($rollback)
            ->and($exception->getPrevious())->toBe($primary);
    }
});

it('does not execute the handler when beginning the transaction returns false', function (): void {
    $database = $this->createMock(DatabaseInterface::class);
    $database->expects($this->once())->method('begin')->willReturn(false);
    $database->expects($this->never())->method('commit');
    $database->expects($this->never())->method('rollback');
    $handler = new class implements OperationHandlerInterface {
        public bool $called = false;

        public function handle(OperationInterface $operation): OperationInterface
        {
            $this->called = true;

            return $operation;
        }
    };

    expect(fn() => (new TransactionMiddleware($database))->execute(
        Operation::create(new stdClass()),
        $handler,
    ))->toThrow(
        Componenta\CQRS\Command\Exception\TransactionBoundaryException::class,
        'begin returned false',
    )->and($handler->called)->toBeFalse();
});

it('rolls back when committing the transaction returns false', function (): void {
    $database = $this->createMock(DatabaseInterface::class);
    $database->expects($this->once())->method('begin')->willReturn(true);
    $database->expects($this->once())->method('commit')->willReturn(false);
    $database->expects($this->once())->method('rollback')->willReturn(true);
    $handler = new class implements OperationHandlerInterface {
        public function handle(OperationInterface $operation): OperationInterface
        {
            return $operation;
        }
    };

    expect(fn() => (new TransactionMiddleware($database))->execute(
        Operation::create(new stdClass()),
        $handler,
    ))->toThrow(
        Componenta\CQRS\Command\Exception\TransactionBoundaryException::class,
        'commit returned false',
    );
});

it('reports rollback returning false together with the primary failure', function (): void {
    $primary = new RuntimeException('handler failed');
    $database = $this->createMock(DatabaseInterface::class);
    $database->expects($this->once())->method('begin')->willReturn(true);
    $database->expects($this->never())->method('commit');
    $database->expects($this->once())->method('rollback')->willReturn(false);
    $handler = new class ($primary) implements OperationHandlerInterface {
        public function __construct(private readonly Throwable $failure)
        {
        }

        public function handle(OperationInterface $operation): OperationInterface
        {
            throw $this->failure;
        }
    };

    try {
        (new TransactionMiddleware($database))->execute(
            Operation::create(new stdClass()),
            $handler,
        );
        test()->fail('Expected rollback failure.');
    } catch (TransactionRollbackException $exception) {
        expect($exception->primaryFailure)->toBe($primary)
            ->and($exception->rollbackFailure)
            ->toBeInstanceOf(Componenta\CQRS\Command\Exception\TransactionBoundaryException::class)
            ->and($exception->getPrevious())->toBe($primary);
    }
});

it('returns the downstream operation only after committing the transaction', function (): void {
    $sequence = new ArrayObject();
    $database = $this->createMock(DatabaseInterface::class);
    $database->expects($this->once())->method('begin')->willReturnCallback(static function () use ($sequence): bool {
        $sequence[] = 'begin';
        return true;
    });
    $database->expects($this->once())->method('commit')->willReturnCallback(static function () use ($sequence): bool {
        $sequence[] = 'commit';
        return true;
    });
    $database->expects($this->never())->method('rollback');
    $operation = Operation::create(new stdClass(), ['trace' => 'original']);
    $result = $operation->withResult(new \Componenta\CQRS\Command\OperationResult(null));
    $handler = new readonly class ($sequence, $operation, $result) implements OperationHandlerInterface {
        public function __construct(private ArrayObject $sequence, private OperationInterface $original, private OperationInterface $result) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            expect($operation)->toBe($this->original);
            $this->sequence[] = 'handler';
            return $this->result;
        }
    };

    expect((new TransactionMiddleware($database))->execute($operation, $handler))->toBe($result)
        ->and($sequence->getArrayCopy())->toBe(['begin', 'handler', 'commit'])
        ->and($operation->result)->toBeNull();
});

it('propagates the identical exception when begin or commit throws and rolls back only an opened transaction', function (string $phase): void {
    $failure = new RuntimeException($phase . ' failed');
    $database = $this->createMock(DatabaseInterface::class);
    $handler = new class implements OperationHandlerInterface {
        public int $calls = 0;
        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->calls;
            return $operation;
        }
    };
    if ($phase === 'begin') {
        $database->expects($this->once())->method('begin')->willThrowException($failure);
        $database->expects($this->never())->method('commit');
        $database->expects($this->never())->method('rollback');
    } else {
        $database->expects($this->once())->method('begin')->willReturn(true);
        $database->expects($this->once())->method('commit')->willThrowException($failure);
        $database->expects($this->once())->method('rollback')->willReturn(true);
    }
    try {
        (new TransactionMiddleware($database))->execute(Operation::create(new stdClass()), $handler);
        test()->fail('Expected the original database failure.');
    } catch (RuntimeException $caught) {
        expect($caught)->toBe($failure);
    }
    expect($handler->calls)->toBe($phase === 'begin' ? 0 : 1);
})->with(['begin', 'commit']);
