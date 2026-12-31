<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Capítulos. "number" é decimal e único dentro do mangá.
 */
class CreateChapters extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'manga_id'   => ['type' => 'INT', 'unsigned' => true],
            'number'     => ['type' => 'DECIMAL', 'constraint' => '10,2'],
            'title'      => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
            'purge_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['manga_id', 'number']);
        $this->forge->addKey('deleted_at');
        $this->forge->addKey('purge_at');
        $this->forge->addForeignKey('manga_id', 'mangas', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('chapters');
    }

    public function down(): void
    {
        $this->forge->dropTable('chapters');
    }
}
