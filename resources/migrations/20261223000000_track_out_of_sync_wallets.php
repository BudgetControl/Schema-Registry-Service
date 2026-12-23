<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class TrackOutOfSyncWallets extends AbstractMigration
{
    public function change(): void
    {
        // Set when the bank reports a closed session; an elapsed valid_until needs no flag.
        $this->table('sync_connections')
            ->addColumn('out_of_sync_at', 'datetime', ['null' => true])
            ->update();
        // One timestamp per channel, so a failed email is retried without repeating the push.
        $this->table('sync_account_settings')
            ->addColumn('out_of_sync_mail_sent_at', 'datetime', ['null' => true])
            ->addColumn('out_of_sync_push_sent_at', 'datetime', ['null' => true])
            ->update();
    }
}
