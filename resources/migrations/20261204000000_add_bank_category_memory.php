<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddBankCategoryMemory extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sync_imported_expenses')
            ->addColumn('bank_note_signature', 'text', ['null' => true])
            ->addColumn('category_corrected', 'boolean', ['default' => false])
            ->addIndex(['workspace_id', 'entry_uuid'])
            ->addIndex(['workspace_id', 'category_corrected'])
            ->update();
    }
}
