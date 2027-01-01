<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Coleções: ligam mangás separados em uma ordem de leitura (parte 1, 2, 3...).
 */
class CreateCollections extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'name'        => ['type' => 'VARCHAR', 'constraint' => 100],
            'description' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at'  => ['type' => 'DATETIME', 'null' => true],
            'updated_at'  => ['type' => 'DATETIME', 'null' => true],
            'deleted_at'  => ['type' => 'DATETIME', 'null' => true],
            'purge_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('name');
        $this->forge->addKey('deleted_at');
        $this->forge->addKey('purge_at');
        $this->forge->createTable('collections');

        $this->forge->addField([
            'collection_id' => ['type' => 'INT', 'unsigned' => true],
            'manga_id'      => ['type' => 'INT', 'unsigned' => true],
            'position'      => ['type' => 'INT', 'unsigned' => true],
        ]);
        $this->forge->addPrimaryKey(['collection_id', 'manga_id']);
        $this->forge->addKey('manga_id');
        $this->forge->addForeignKey('collection_id', 'collections', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('manga_id', 'mangas', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('collection_mangas');
    }

    public function down(): void
    {
        $this->forge->dropTable('collection_mangas');
        $this->forge->dropTable('collections');
    }
}
