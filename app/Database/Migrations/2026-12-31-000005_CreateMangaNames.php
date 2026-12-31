<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Nomes dos mangás. O primeiro é o principal (is_primary = 1).
 * "name" é único (inclusive com item na lixeira) para permitir o 409 de duplicidade.
 */
class CreateMangaNames extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'manga_id'   => ['type' => 'INT', 'unsigned' => true],
            'name'       => ['type' => 'VARCHAR', 'constraint' => 200],
            'is_primary' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('name');
        $this->forge->addKey('manga_id');
        $this->forge->addForeignKey('manga_id', 'mangas', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('manga_names');
    }

    public function down(): void
    {
        $this->forge->dropTable('manga_names');
    }
}
