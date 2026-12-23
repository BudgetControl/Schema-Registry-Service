<?php declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CalculateManualWalletBalances extends AbstractMigration
{
    private const BACKUP_VIEW = 'aggregated_balances_before_manual_wallets';

    public function up(): void
    {
        // A missing bank-link table must never silently turn bank wallets into manual wallets.
        if (!$this->hasTable('sync_account_settings')) {
            throw new RuntimeException('Apply the sync_account_settings migration before manual wallet balances');
        }
        if ($this->getAdapter()->getAdapterType() === 'pgsql') {
            // Later schema releases restored this trigger after its original removal.
            // Preserve its exact installed definition and leave goal/payee triggers intact.
            $this->execute('CREATE TABLE manual_wallet_balance_trigger_backup (definition TEXT NOT NULL)');
            $this->execute("INSERT INTO manual_wallet_balance_trigger_backup (definition)
                SELECT pg_get_triggerdef(t.oid) FROM pg_trigger t
                JOIN pg_class c ON c.oid=t.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace
                WHERE n.nspname=current_schema() AND c.relname='entries' AND t.tgname='trigger_update_wallet_balance'");
            $this->execute('DROP TRIGGER IF EXISTS trigger_update_wallet_balance ON entries');
        }

        $this->execute('ALTER TABLE wallets ADD COLUMN opening_balance DECIMAL(20,2) NOT NULL DEFAULT 0');
        $this->execute('CREATE INDEX entries_posted_wallet_balance_idx ON entries (workspace_id, account_id)
            WHERE confirmed = true AND planned = false AND deleted_at IS NULL');

        // Keep the installed view for rollback, including deployment-specific definitions.
        if ($this->getAdapter()->getAdapterType() === 'sqlite') {
            $view = $this->fetchRow("SELECT sql FROM sqlite_master WHERE type = 'view' AND name = 'aggregated_balances'");
            if ($view === false) throw new RuntimeException('The aggregated_balances view must already be installed');
            $this->execute(preg_replace('/CREATE VIEW\s+aggregated_balances/i', 'CREATE VIEW ' . self::BACKUP_VIEW, $view['sql'], 1));
            $this->execute('DROP VIEW aggregated_balances');
        } else {
            $this->execute('ALTER VIEW aggregated_balances RENAME TO ' . self::BACKUP_VIEW);
        }

        $columns = [];
        $names = $this->getAdapter()->getAdapterType() === 'sqlite'
            ? array_column($this->fetchAll('PRAGMA table_info(wallets)'), 'name')
            : array_map(static fn ($column) => $column->getName(), $this->getAdapter()->getColumns('wallets'));
        foreach ($names as $name) {
            $columns[] = $name === 'balance'
                ? "CASE WHEN EXISTS (SELECT 1 FROM sync_account_settings s WHERE s.account_id = w.id AND s.workspace_id = w.workspace_id)
                    THEN w.balance ELSE w.opening_balance + COALESCE(t.balance, 0) END AS balance"
                : 'w.' . $this->getAdapter()->quoteColumnName($name);
        }

        $this->execute('CREATE VIEW aggregated_balances AS SELECT ' . implode(', ', $columns) . ",
            COALESCE(t.payee_balance, 0) AS payee_balance, COALESCE(t.goal_balance, 0) AS goal_balance
            FROM wallets w LEFT JOIN (
                SELECT account_id, workspace_id,
                    SUM(CASE WHEN type IN ('incoming', 'expenses', 'transfer', 'debit') THEN CAST(amount AS DECIMAL(20,2)) ELSE 0 END) AS balance,
                    SUM(CASE WHEN type = 'debit' THEN CAST(amount AS DECIMAL(20,2)) ELSE 0 END) AS payee_balance,
                    SUM(CASE WHEN type = 'saving' THEN CAST(amount AS DECIMAL(20,2)) ELSE 0 END) AS goal_balance
                FROM entries WHERE confirmed = true AND planned = false AND deleted_at IS NULL
                GROUP BY account_id, workspace_id
            ) t ON t.account_id = w.id AND t.workspace_id = w.workspace_id");
        if ($this->getAdapter()->getAdapterType() === 'pgsql') {
            $grants = $this->fetchAll("SELECT grantee, is_grantable FROM information_schema.table_privileges
                WHERE table_schema=current_schema() AND table_name='" . self::BACKUP_VIEW . "' AND privilege_type='SELECT'");
            foreach ($grants as $grant) {
                $role = $grant['grantee'] === 'PUBLIC' ? 'PUBLIC' : '"' . str_replace('"', '""', $grant['grantee']) . '"';
                $this->execute('GRANT SELECT ON aggregated_balances TO ' . $role . ($grant['is_grantable'] === 'YES' ? ' WITH GRANT OPTION' : ''));
            }
        }
    }

    public function down(): void
    {
        // Preserve the last calculated manual balances for old application versions.
        // Bank snapshots are deliberately never rewritten.
        $this->execute('UPDATE wallets SET balance = (SELECT a.balance FROM aggregated_balances a WHERE a.id = wallets.id)
            WHERE NOT EXISTS (SELECT 1 FROM sync_account_settings s WHERE s.account_id = wallets.id AND s.workspace_id = wallets.workspace_id)');
        $this->execute('DROP VIEW aggregated_balances');
        if ($this->getAdapter()->getAdapterType() === 'sqlite') {
            $view = $this->fetchRow("SELECT sql FROM sqlite_master WHERE type = 'view' AND name = '" . self::BACKUP_VIEW . "'");
            $this->execute(preg_replace('/CREATE VIEW\s+' . self::BACKUP_VIEW . '/i', 'CREATE VIEW aggregated_balances', $view['sql'], 1));
            $this->execute('DROP VIEW ' . self::BACKUP_VIEW);
        } else {
            $this->execute('ALTER VIEW ' . self::BACKUP_VIEW . ' RENAME TO aggregated_balances');
        }
        $this->execute('ALTER TABLE wallets DROP COLUMN opening_balance');
        $this->execute('DROP INDEX entries_posted_wallet_balance_idx');
        if ($this->getAdapter()->getAdapterType() === 'pgsql') {
            $trigger = $this->fetchRow('SELECT definition FROM manual_wallet_balance_trigger_backup');
            if ($trigger !== false) $this->execute($trigger['definition']);
            $this->execute('DROP TABLE manual_wallet_balance_trigger_backup');
        }
    }
}
