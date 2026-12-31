<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Páginas dos capítulos. "image" guarda o caminho local ou uma URL https.
 * "position" define a ordem de leitura.
 */
class CreatePages extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'chapter_id' => ['type' => 'INT', 'unsigned' => true],
            'image'      => ['type' => 'VARCHAR', 'constraint' => 500],
            'position'   => ['type' => 'INT', 'unsigned' => true, 'default' => 1],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['chapter_id', 'position']);
        $this->forge->addForeignKey('chapter_id', 'chapters', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('pages');
    }

    public function down(): void
    {
        $this->forge->dropTable('pages');
    }
}
