<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Mangás. Referencia autor e tipo; guarda capa (arquivo local ou URL https).
 */
class CreateMangas extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'cover'      => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'synopsis'   => ['type' => 'TEXT', 'null' => true],
            'status'     => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'em_andamento'],
            'author_id'  => ['type' => 'INT', 'unsigned' => true],
            'type_id'    => ['type' => 'INT', 'unsigned' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
            'purge_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('author_id');
        $this->forge->addKey('type_id');
        $this->forge->addKey('status');
        $this->forge->addKey('deleted_at');
        $this->forge->addKey('purge_at');
        $this->forge->addForeignKey('author_id', 'authors', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('type_id', 'types', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('mangas');
    }

    public function down(): void
    {
        $this->forge->dropTable('mangas');
    }
}
