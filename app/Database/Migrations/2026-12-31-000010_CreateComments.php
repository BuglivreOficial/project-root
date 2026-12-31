<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Comentários de mangás e de capítulos, com curtidas e denúncias.
 *
 * chapter_id nulo = comentário do mangá. As respostas têm um nível só: parent_id é sempre o
 * comentário principal, e reply_to_user_id diz a quem a resposta se dirige.
 */
class CreateComments extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'               => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'          => ['type' => 'INT', 'unsigned' => true],
            'manga_id'         => ['type' => 'INT', 'unsigned' => true],
            'chapter_id'       => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'parent_id'        => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'reply_to_user_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'body'             => ['type' => 'TEXT'],
            'created_at'       => ['type' => 'DATETIME'],
            'deleted_at'       => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['manga_id', 'chapter_id', 'parent_id']);
        $this->forge->addKey('parent_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('manga_id', 'mangas', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('chapter_id', 'chapters', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('parent_id', 'comments', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('reply_to_user_id', 'users', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('comments');

        foreach (['comment_likes', 'comment_reports'] as $table) {
            $this->forge->addField([
                'comment_id' => ['type' => 'INT', 'unsigned' => true],
                'user_id'    => ['type' => 'INT', 'unsigned' => true],
                'created_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addPrimaryKey(['comment_id', 'user_id']);
            $this->forge->addForeignKey('comment_id', 'comments', 'id', 'CASCADE', 'CASCADE');
            $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
            $this->forge->createTable($table);
        }
    }

    public function down(): void
    {
        $this->forge->dropTable('comment_reports');
        $this->forge->dropTable('comment_likes');
        $this->forge->dropTable('comments');
    }
}
