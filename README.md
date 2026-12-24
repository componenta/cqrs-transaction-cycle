# Componenta CQRS Transaction Cycle

Cycle Database transaction middleware for `componenta/cqrs` commands.

## Compatibility

This branch requires PHP 8.5.13 or later in the PHP 8 series and CQRS 5.0.1 or a compatible update. Development integration uses DI 6.1. The same transaction middleware runs with source or prepared
handler registrations.

```bash
composer require componenta/cqrs-transaction-cycle
```

The package has no ConfigProvider. `TransactionMiddleware` is constructor-autowireable; register `Cycle\Database\DatabaseInterface` in your container and add `Componenta\CQRS\Command\Middleware\TransactionMiddleware` to `ConfigKey::COMMAND_MIDDLEWARES` where command transactions are required.

Middleware ordering is application configuration. With retry outside transaction:

```text
RetryMiddleware
  TransactionMiddleware
    handler
```

each retry attempt gets its own `begin -> rollback/commit` boundary. With transaction outside retry:

```text
TransactionMiddleware
  RetryMiddleware
    handler
```

all retry attempts run inside one surrounding transaction. The package does not reject either topology; applications choose the transaction scope they need and should account for how failed attempts affect that scope.

Policy placement is likewise application-defined. Putting policy outside transaction avoids opening a transaction for commands that authorization rejects; putting policy inside transaction deliberately includes authorization in the transaction boundary.

A nested command uses a savepoint. Its caller retains control of the outer transaction. If a reader blocks the outer SQLite commit or a deferred constraint fails, the middleware rolls back the pending writes and propagates the original database error. If rollback also fails, `TransactionRollbackException` preserves both errors.

Example:

```php
use Componenta\CQRS\Command\Middleware\TransactionMiddleware;
use Componenta\CQRS\ConfigKey;

return [
    ConfigKey::COMMAND_MIDDLEWARES => [
        TransactionMiddleware::class,
    ],
];
```
