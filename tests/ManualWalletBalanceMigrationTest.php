<?php declare(strict_types=1);

use Phinx\Db\Adapter\SQLiteAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

require_once __DIR__ . '/../resources/migrations/20261221000000_calculate_manual_wallet_balances.php';

final class ManualWalletBalanceMigrationTest extends TestCase
{
    private PDO $db;
    private CalculateManualWalletBalances $migration;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('CREATE TABLE wallets (id INTEGER PRIMARY KEY, workspace_id INTEGER, balance DECIMAL(20,2))');
        $this->db->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY, account_id INTEGER, workspace_id INTEGER, type TEXT, amount DECIMAL(20,2), confirmed BOOLEAN DEFAULT true, planned BOOLEAN DEFAULT false, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE sync_account_settings (account_id INTEGER, workspace_id INTEGER)');
        $this->db->exec('CREATE VIEW aggregated_balances AS SELECT id, workspace_id, balance FROM wallets');
        $this->db->exec('INSERT INTO wallets VALUES (1, 1, 999), (2, 1, 1500), (3, 1, 777)');
        $this->db->exec('INSERT INTO sync_account_settings VALUES (2, 1)');
        $this->migration = new CalculateManualWalletBalances('test', 20261221000000, null, new NullOutput());
        $this->migration->setAdapter(new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $this->db, 'name' => ':memory:'], null, new NullOutput()));
    }

    public function testManualBalancesComeFromValidEntriesAndBanksKeepTheirSnapshot(): void
    {
        $this->db->exec("INSERT INTO entries (account_id, workspace_id, type, amount) VALUES
            (1,1,'incoming',100), (1,1,'expenses',-20.15), (1,1,'transfer',-10),
            (1,1,'debit',-5), (1,1,'saving',-200), (2,1,'expenses',-900), (1,2,'incoming',5000)");
        $this->db->exec("INSERT INTO entries (account_id, workspace_id, type, amount, confirmed, planned, deleted_at) VALUES
            (1,1,'expenses',-100,false,false,NULL), (1,1,'expenses',-100,true,true,NULL),
            (1,1,'expenses',-100,true,false,'2026-12-01')");
        $this->migration->up();
        self::assertEquals(64.85, $this->balance(1));
        self::assertEquals(1500, $this->balance(2));
        self::assertEquals(0, $this->balance(3));
        self::assertEquals(999, $this->db->query('SELECT balance FROM wallets WHERE id=1')->fetchColumn());

        $this->db->exec('UPDATE wallets SET opening_balance=500 WHERE id=1');
        self::assertEquals(564.85, $this->balance(1));
        $this->db->exec("UPDATE entries SET amount=-30.15 WHERE type='expenses' AND amount=-20.15");
        self::assertEquals(554.85, $this->balance(1));
        $this->db->exec("UPDATE entries SET deleted_at='2026-12-02' WHERE type='transfer'");
        self::assertEquals(564.85, $this->balance(1));
        $this->db->exec('UPDATE wallets SET balance=1600 WHERE id=2');
        self::assertEquals(1600, $this->balance(2));
    }

    public function testRollbackRestoresTheInstalledViewAndPreservesCurrentBalances(): void
    {
        $this->migration->up();
        $this->db->exec('UPDATE wallets SET opening_balance=100 WHERE id=1');
        $this->db->exec("INSERT INTO entries (account_id, workspace_id, type, amount) VALUES (1,1,'expenses',-25)");
        $this->migration->down();
        self::assertEquals(75, $this->balance(1));
        self::assertEquals(1500, $this->balance(2));
        self::assertSame(['id', 'workspace_id', 'balance'], array_keys($this->db->query('SELECT * FROM aggregated_balances LIMIT 1')->fetch(PDO::FETCH_ASSOC)));
    }

    public function testMissingBankLinksFailBeforeAnySchemaChange(): void
    {
        $this->db->exec('DROP TABLE sync_account_settings');
        try {
            $this->migration->up();
            self::fail('Expected bank-link schema prerequisite');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('sync_account_settings', $error->getMessage());
        }
        self::assertArrayNotHasKey('opening_balance', $this->db->query('SELECT * FROM wallets LIMIT 1')->fetch(PDO::FETCH_ASSOC));
    }

    private function balance(int $id): float
    {
        return (float) $this->db->query('SELECT balance FROM aggregated_balances WHERE id=' . $id)->fetchColumn();
    }
}
