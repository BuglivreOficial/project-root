<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Marca o mangá de capítulo único, que não precisa de busca por capítulos novos.
 */
class AddMangaOneshot extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('mangas', ['is_oneshot' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0]]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('mangas', 'is_oneshot');
    }
}
