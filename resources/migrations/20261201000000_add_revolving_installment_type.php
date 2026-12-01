<?php declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddRevolvingInstallmentType extends AbstractMigration
{
    public function up(): void
    {
        $this->table('wallets')
            ->addColumn('installement_type', 'string', ['limit' => 10, 'default' => 'fixed'])
            ->update();
    }

    public function down(): void
    {
        if ($this->fetchRow("SELECT id FROM wallets WHERE installement_type = 'percentage' LIMIT 1") !== false) {
            throw new RuntimeException('Convert percentage installments to fixed amounts before rolling back');
        }
        $this->table('wallets')->removeColumn('installement_type')->update();
    }
}
