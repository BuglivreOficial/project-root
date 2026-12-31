<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Contagem de views e histórico de leitura.
 *
 * chapter_views guarda no máximo uma view por usuário, capítulo e dia. Os totais ficam
 * também em mangas.views e chapters.views para listar e ordenar sem recontar.
 */
class CreateViewsAndHistory extends Migration
{
    public function up(): void
    {
        $views = ['views' => ['type' => 'INT', 'unsigned' => true, 'default' => 0]];
        $this->forge->addColumn('mangas', $views);
        $this->forge->addColumn('chapters', $views);

        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'    => ['type' => 'INT', 'unsigned' => true],
            'manga_id'   => ['type' => 'INT', 'unsigned' => true],
            'chapter_id' => ['type' => 'INT', 'unsigned' => true],
            'viewed_on'  => ['type' => 'DATE'],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['user_id', 'chapter_id', 'viewed_on']);
        $this->forge->addKey(['created_at', 'manga_id']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('manga_id', 'mangas', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('chapter_id', 'chapters', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('chapter_views');

        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'    => ['type' => 'INT', 'unsigned' => true],
            'manga_id'   => ['type' => 'INT', 'unsigned' => true],
            'chapter_id' => ['type' => 'INT', 'unsigned' => true],
            'page'       => ['type' => 'INT', 'unsigned' => true, 'default' => 1],
            'read_at'    => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['user_id', 'chapter_id']);
        $this->forge->addKey(['user_id', 'manga_id', 'read_at']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('manga_id', 'mangas', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('chapter_id', 'chapters', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('reading_history');
    }

    public function down(): void
    {
        $this->forge->dropTable('reading_history');
        $this->forge->dropTable('chapter_views');
        $this->forge->dropColumn('chapters', 'views');
        $this->forge->dropColumn('mangas', 'views');
    }
}
