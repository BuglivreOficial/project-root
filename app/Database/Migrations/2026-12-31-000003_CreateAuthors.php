<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Autores. Somente "name" é obrigatório e único.
 */
class CreateAuthors extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'name'       => ['type' => 'VARCHAR', 'constraint' => 100],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
            'purge_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('name');
        $this->forge->addKey('deleted_at');
        $this->forge->addKey('purge_at');
        $this->forge->createTable('authors');
    }

    public function down(): void
    {
        $this->forge->dropTable('authors');
    }
}
