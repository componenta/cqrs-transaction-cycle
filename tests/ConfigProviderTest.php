<?php

declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\ConfigKey;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\TransactionMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\DI\ContainerFactory;
use Cycle\Database\DatabaseInterface;

it('autowires the transaction middleware and commits around successful execution', function (): void {
    $database = $this->createMock(DatabaseInterface::class);
    $database->expects($this->once())->method('begin')->willReturn(true);
    $database->expects($this->once())->method('commit')->willReturn(true);
    $database->expects($this->never())->method('rollback');
    $container = (new ContainerFactory())->create(
        new Config([], new Environment([])),
        new DependencyDefinitions([ConfigKey::SERVICES => [DatabaseInterface::class => $database]]),
    );
    $operation = Operation::create(new stdClass());
    $handler = new class () implements OperationHandlerInterface {
        public function handle(OperationInterface $operation): OperationInterface
        {
            return $operation;
        }
    };
    expect($container->get(TransactionMiddleware::class)->execute($operation, $handler))->toBe($operation);
});
