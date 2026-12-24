<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\TransactionMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Cycle\Database\Config\SQLite\FileConnectionConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\Database;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\Driver\SQLite\SQLiteDriver;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Exception\StatementException\ConstrainException;

it('rolls back a busy SQLite commit and allows the writer to start a new transaction', function (bool $wrapped): void {
    if (!extension_loaded('pdo_sqlite')) {
        test()->markTestSkipped('SQLite integration requires pdo_sqlite.');
    }

    $file = tempnam(sys_get_temp_dir(), 'cqrs_busy_');
    $driver = SQLiteDriver::create(new SQLiteDriverConfig(new FileConnectionConfig($file), queryCache: false));
    $database = new Database('writer', '', $driver);
    $reader = new PDO('sqlite:' . $file);
    try {
        $database->query('PRAGMA journal_mode = DELETE')->fetchAll();
        $database->query('PRAGMA busy_timeout = 0')->fetchAll();
        $database->execute('CREATE TABLE jobs (id INTEGER PRIMARY KEY)');
        $reader->beginTransaction();
        $reader->query('SELECT * FROM jobs')->fetchAll();

        $connection = $database;
        if ($wrapped) {
            $connection = $this->createStub(DatabaseInterface::class);
            foreach (['begin', 'commit', 'rollback', 'getDriver'] as $method) {
                $connection->method($method)->willReturnCallback($database->{$method}(...));
            }
        }
        $middleware = new TransactionMiddleware($connection);
        $handler = new readonly class ($database) implements OperationHandlerInterface {
            public function __construct(private Database $database) {}

            public function handle(OperationInterface $operation): OperationInterface
            {
                $this->database->execute('INSERT INTO jobs (id) VALUES (17)');

                return $operation;
            }
        };
        $operation = Operation::create(new stdClass());

        expect(fn () => $middleware->execute($operation, $handler))
            ->toThrow(StatementException::class, 'database is locked');
        $reader->rollBack();

        expect($driver->getTransactionLevel())->toBe(0)
            ->and($database->query('SELECT id FROM jobs')->fetchAll())->toBe([])
            ->and($middleware->execute($operation, $handler))->toBe($operation);
        $driver->disconnect();
        expect($reader->query('SELECT id FROM jobs')->fetchAll(PDO::FETCH_COLUMN))->toBe([17]);
    } finally {
        $reader = null;
        $driver->disconnect();
        unlink($file);
    }
})->with(['direct' => false, 'decorated' => true]);

it('leaves the outer transaction in charge after a failed and a successful command', function (bool $commit): void {
    if (!extension_loaded('pdo_sqlite')) {
        test()->markTestSkipped('SQLite integration requires pdo_sqlite.');
    }

    $database = new Database('test', '', SQLiteDriver::create(new SQLiteDriverConfig()));
    $database->execute('CREATE TABLE jobs (id INTEGER PRIMARY KEY)');
    $middleware = new TransactionMiddleware($database);
    $handler = new readonly class ($database) implements OperationHandlerInterface {
        public function __construct(private Database $database) {}

        public function handle(OperationInterface $operation): OperationInterface
        {
            $id = $operation->attributes['id'];
            $this->database->execute('INSERT INTO jobs (id) VALUES (?)', [$id]);
            if ($id === 2) {
                throw new RuntimeException('job refused');
            }

            return $operation;
        }
    };

    $database->begin();
    $database->execute('INSERT INTO jobs (id) VALUES (1)');
    $failed = Operation::create(new stdClass(), ['id' => 2]);
    $next = Operation::create(new stdClass(), ['id' => 3]);
    expect(fn () => $middleware->execute($failed, $handler))->toThrow(RuntimeException::class, 'job refused')
        ->and($middleware->execute($next, $handler))->toBe($next)
        ->and($database->getDriver()->getTransactionLevel())->toBe(1);

    $commit ? $database->commit() : $database->rollback();
    $ids = array_column($database->query('SELECT id FROM jobs ORDER BY id')->fetchAll(), 'id');
    expect($ids)->toBe($commit ? [1, 3] : []);
})->with(['outer commit' => true, 'outer rollback' => false]);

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
