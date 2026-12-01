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

