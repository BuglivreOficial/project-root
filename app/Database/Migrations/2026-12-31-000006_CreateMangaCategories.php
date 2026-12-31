<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Vínculo N:N entre mangás e categorias (chave composta).
 */
class CreateMangaCategories extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'manga_id'    => ['type' => 'INT', 'unsigned' => true],
            'category_id' => ['type' => 'INT', 'unsigned' => true],
        ]);
        $this->forge->addPrimaryKey(['manga_id', 'category_id']);
        $this->forge->addKey('category_id');
        $this->forge->addForeignKey('manga_id', 'mangas', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('category_id', 'categories', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('manga_categories');
    }

    public function down(): void
    {
        $this->forge->dropTable('manga_categories');
    }
}
