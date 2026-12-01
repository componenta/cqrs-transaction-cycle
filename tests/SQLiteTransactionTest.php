<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\TransactionMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\Database;
use Cycle\Database\Driver\SQLite\SQLiteDriver;
use Cycle\Database\Exception\StatementException\ConstrainException;

it('cleans up a deferred constraint failure at commit and reuses the same SQLite connection', function (): void {
    if (!extension_loaded('pdo_sqlite')) {
        test()->markTestSkipped('SQLite integration requires pdo_sqlite.');
    }

    $database = new Database('test', '', SQLiteDriver::create(new SQLiteDriverConfig()));
    $database->execute('PRAGMA foreign_keys = ON');
    $database->execute('CREATE TABLE members (id INTEGER PRIMARY KEY)');
    $database->execute('CREATE TABLE enrollments (member_id INTEGER REFERENCES members(id) DEFERRABLE INITIALLY DEFERRED)');
    $middleware = new TransactionMiddleware($database);
    $handler = new readonly class ($database) implements OperationHandlerInterface {
        public function __construct(private Database $database) {}

        public function handle(OperationInterface $operation): OperationInterface
        {
            $this->database->execute('INSERT INTO enrollments (member_id) VALUES (?)', [84]);

            return $operation;
        }
    };

    expect(fn () => $middleware->execute(Operation::create(new stdClass()), $handler))
        ->toThrow(ConstrainException::class)
        ->and($database->getDriver()->getTransactionLevel())->toBe(0)
        ->and($database->query('SELECT member_id FROM enrollments')->fetchAll())->toBe([]);

    $database->execute('INSERT INTO members (id) VALUES (?)', [84]);
    $next = Operation::create(new stdClass());
    expect($middleware->execute($next, $handler))->toBe($next)
        ->and($database->getDriver()->getTransactionLevel())->toBe(0)
        ->and((int) $database->query('SELECT COUNT(*) FROM enrollments')->fetchColumn())->toBe(1);
});
