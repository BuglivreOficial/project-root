<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adiciona "purge_at" à tabela categories para a exclusão agendada
 * (prazo após o qual o cron apaga de vez o item).
 */
class AddPurgeAtToCategories extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('categories', [
            'purge_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'deleted_at'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('categories', 'purge_at');
    }
}
