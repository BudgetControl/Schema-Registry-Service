<?php declare(strict_types=1);

use Phinx\Db\Adapter\SQLiteAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

require_once __DIR__ . '/../resources/migrations/20261201000000_add_revolving_installment_type.php';

final class RevolvingInstallmentMigrationTest extends TestCase
{
    private PDO $db;
    private AddRevolvingInstallmentType $migration;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('CREATE TABLE wallets (id INTEGER PRIMARY KEY, installement_value FLOAT, balance DECIMAL(10,2))');
        $this->db->exec('INSERT INTO wallets (id, installement_value, balance) VALUES (1, 100, -500)');
        $adapter = new SQLiteAdapter(['connection' => $this->db, 'name' => ':memory:'], null, new NullOutput());
        $this->migration = new AddRevolvingInstallmentType('test', 20261201000000, null, new NullOutput());
        $this->migration->setAdapter($adapter);
    }

    public function testExistingInstallmentsRemainFixedAndTheirValuesArePreserved(): void
    {
        $this->migration->up();
        $row = $this->db->query('SELECT * FROM wallets WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        self::assertSame('fixed', $row['installement_type']);
        self::assertSame(100.0, (float) $row['installement_value']);
        self::assertSame(-500.0, (float) $row['balance']);

        $this->migration->down();
        $row = $this->db->query('SELECT * FROM wallets WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        self::assertArrayNotHasKey('installement_type', $row);
        self::assertSame(100.0, (float) $row['installement_value']);
    }

    public function testRollbackCannotSilentlyReinterpretAPercentageAsMoney(): void
    {
        $this->migration->up();
        $this->db->exec("UPDATE wallets SET installement_type = 'percentage', installement_value = 10 WHERE id = 1");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Convert percentage installments to fixed amounts');
        $this->migration->down();
    }
}
