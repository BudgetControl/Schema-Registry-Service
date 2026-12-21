# Schema Registry Service
An API Schema Registry is a centralized service that manages and distributes database schema definitions. In a microservices architecture, where multiple services might interact with the same database or share certain tables, having a central repository for schema definitions ensures consistency and simplifies schema management. Here's an overview of what an API Schema Registry entails:

## Purpose
Centralized Management: It provides a single source of truth for database schemas, reducing the risk of inconsistencies and schema drift.
Simplified Updates: Changes to the schema can be managed centrally and propagated to all dependent services, ensuring they are all using the same schema version.
Decoupling: It decouples schema management from individual services, allowing each service to focus on its business logic while relying on the registry for schema information.

## Key Features
Schema Versioning: Tracks different versions of schemas, allowing services to upgrade or roll back schema changes safely.
Schema Validation: Ensures that any schema changes adhere to certain rules or constraints, maintaining data integrity and compatibility.
API Access: Provides an API through which services can query schema definitions, typically in a machine-readable format like JSON.

## Typical Workflow
Schema Registration: When a new schema is created or an existing schema is updated, it is registered with the Schema Registry. This could be done manually or automated via CI/CD pipelines.
Schema Querying: Services query the registry to get the latest schema definitions or specific versions. This could be during service startup, at deployment, or dynamically as needed.
Schema Distribution: The registry may push schema updates to subscribed services or make them available for pull, depending on the architecture.

## Example Use Case
Consider a microservices architecture for an e-commerce platform:

- Product Service: Manages product information and needs to know the schema of the products table.
- Order Service: Places orders and needs to know the schema of the orders and products tables.
- Inventory Service: Manages stock levels and needs the schema of the products and inventory tables.
- Instead of hardcoding these schemas in each service, they can query the Schema Registry:

```
// Example of a schema registry response
Entries::getSchema();
{
  "table": "products",
  "columns": {
    "id": "INT",
    "name": "VARCHAR(255)",
    "price": "DECIMAL(10, 2)",
    "created_at": "TIMESTAMP",
    "updated_at": "TIMESTAMP"
  }
}
```

## Benefits
- Consistency: Ensures all services use the same schema, reducing bugs related to schema mismatches.
- Flexibility: Makes it easier to evolve the database schema over time without tightly coupling schema changes to individual services.
- Simplification: Reduces the complexity of schema management across multiple services, especially in large-scale systems.

## Implementation

### Manual wallet balances

Migration `20261221000000_calculate_manual_wallet_balances` replaces the installed
`aggregated_balances` view and retains its previous definition and SELECT grants
for rollback. The March 2026 trigger-removal/view migrations and the bank-link
table `sync_account_settings` must already exist. If a later schema release
restored the legacy wallet trigger, its exact definition is backed up and only
that trigger is removed. Goal and payee triggers remain unchanged.

For manual wallets, `balance` is `wallets.opening_balance` plus confirmed,
non-planned, non-deleted incoming, expenses, transfer and debit entries belonging
to the same wallet and workspace. Savings do not alter cash, matching the former
wallet trigger. `exclude_from_stats` does not exclude a movement from its wallet
balance. Empty wallets return their opening balance, normally zero. Amounts are
summed as decimal money. A partial index covers posted wallet movements.

Wallets present in `sync_account_settings` keep `wallets.balance` as their bank
snapshot, including when consent expires or the provider cannot supply a fresh
balance. Importing, editing or deleting entries does not overwrite that snapshot.
Sync preserves the last effective balance when first linking a manual wallet and
when reassigning a bank account away from its previous wallet.

**Existing opening balances require reconciliation before application rollout.**
The new column starts at zero; the migration deliberately does not infer a trusted
opening balance from the potentially stale legacy `wallets.balance`. That legacy
value is retained unchanged for comparison. After migrating, inspect manual
wallets with:

```sql
SELECT w.uuid, w.balance AS legacy_balance, w.opening_balance,
       a.balance AS calculated_balance,
       a.balance - w.balance AS difference
FROM wallets w JOIN aggregated_balances a ON a.id = w.id
WHERE w.deleted_at IS NULL AND NOT EXISTS (
    SELECT 1 FROM sync_account_settings s
    WHERE s.account_id = w.id AND s.workspace_id = w.workspace_id
);
```

Use verified opening balances for existing manual wallets; do not automatically
copy `legacy_balance - entries_total`, which would preserve historical drift.
New wallets save their supplied initial amount to `opening_balance`. Manual
balance edits set the requested current amount by adjusting this reference under
a wallet lock; repeating the same request is idempotent. Explicit manual balance
edits on linked wallets return 409, and ordinary wallet edits preserve their bank
balance.

Roll out the migration, reconcile openings, then deploy Entries, Wallets,
CommandJobs, Stats, Debt, Workspace, Sync and Gateway together. Entries and jobs
lock transfer groups and affected wallets in deterministic order; all transfer
halves and labels commit or roll back together. The gateway invalidates affected
balance caches after successful writes, including the other workspace of a
transfer. Clear the affected caches once during rollout.

For rollback, pause writes, run this migration's `down()`, and restore the old
application versions. Rollback copies the current manual balances to the legacy
column, leaves bank snapshots intact, restores the installed view and any
previous wallet trigger, and removes the new opening column and index. Opening references should be backed up before
rollback if a later reapplication is planned.

Focused checks from the workspace root use the migration source without editing
any installed `vendor/` files:

```bash
export BUDGETCONTROL_BALANCE_MIGRATION="$PWD/microservices/Schema-Registry-Service/resources/migrations/20261221000000_calculate_manual_wallet_balances.php"
php microservices/CommandJobs/vendor/bin/phpunit --no-configuration --bootstrap microservices/CommandJobs/vendor/autoload.php microservices/Schema-Registry-Service/tests/ManualWalletBalanceMigrationTest.php
php microservices/Wallets/vendor/bin/phpunit --no-configuration microservices/Wallets/test/RevolvingInstallmentTest.php
php microservices/Entries/vendor/bin/phpunit --no-configuration --bootstrap microservices/Entries/vendor/autoload.php microservices/Entries/test/Unit/TransferConversionTest.php
php microservices/CommandJobs/vendor/bin/phpunit --no-configuration --bootstrap microservices/CommandJobs/vendor/autoload.php microservices/CommandJobs/tests/Commands/RevolvingInstallmentBehaviorTest.php microservices/CommandJobs/tests/Commands/ActivatePlannedEntryBehaviorTest.php
php microservices/Stats/vendor/bin/phpunit --no-configuration --bootstrap microservices/Stats/test/bootstrap.php microservices/Stats/test/CalculatedWalletBalanceTest.php microservices/Stats/test/MonthEndForecastTest.php microservices/Stats/test/WeeklyBalanceTest.php
php microservices/Sync/vendor/bin/phpunit --no-configuration microservices/Sync/test/WalletBalanceModeTest.php
php microservices/Gateway/vendor/bin/phpunit --no-configuration microservices/Gateway/test/RelatedWalletCacheInvalidationTest.php
```

`Entries/test/Integration/ManualWalletBalancePostgresCheck.php` checks the real
PostgreSQL migration, permissions, entry API changes, bank mode changes, rollback
and a separate writer blocked behind a balance correction. Supply
`WALLET_BALANCE_TEST_DSN` pointing to a **disposable** database ending in `_test`
and optional `WALLET_BALANCE_TEST_USER` / `WALLET_BALANCE_TEST_PASSWORD`. It creates
and removes its own isolated schema. `WALLETS_TEST_SOURCE` and `SYNC_TEST_SOURCE`
can identify the other service source directories when checkouts are separate.

### Revolving card installments

Migration `20261201000000_add_revolving_installment_type` adds
`wallets.installement_type`, defaulting to `fixed` for existing cards without
changing their balances or installment values. `installement_value` stores either
a positive fixed amount or, in `percentage` mode, a percentage greater than zero
and at most 100. Percentage payments use the current outstanding debt, are rounded
to cents, and never exceed that debt.

Deploy the migration first, then Wallets, Stats and CommandJobs, and finally the PWA.
All three backend services must support the new mode before users enable percentage
payments. The forecast and the payment job both recalculate the amount from the
current balance instead of saving a calculated fixed amount.

Before reverting the migration or deploying old backend code, convert percentage
cards to fixed installments with the desired monetary amounts. The migration
rejects rollback while percentage cards exist to avoid interpreting a percentage
as a fixed monetary amount.

Run the migration regression tests with a development PHPUnit installation and
the PHP SQLite extension:

```bash
vendor/bin/phpunit --no-configuration tests/RevolvingInstallmentMigrationTest.php
```

An API Schema Registry can be implemented using various technologies and frameworks, such as:

- RESTful API: A simple HTTP-based service that returns schema information.
- GraphQL API: Allows more flexible querying of schema data.
- Message Queues: For pushing schema updates to services in a more asynchronous manner.
In conclusion, an API Schema Registry is a valuable tool in modern microservices architectures, providing centralized, versioned, and validated schema management to ensure consistency and facilitate easier maintenance and evolution of the system.

