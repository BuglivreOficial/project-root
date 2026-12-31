<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Conteúdo adulto: marca 18+ no mangá e data de nascimento na conta.
 *
 * O padrão é 18+: os mangás já cadastrados ficam escondidos dos menores até um
 * administrador liberar cada um.
 */
class AddAgeRestriction extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('mangas', ['adult' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1]]);
        $this->forge->addColumn('users', ['birth_date' => ['type' => 'DATE', 'null' => true]]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('users', 'birth_date');
        $this->forge->dropColumn('mangas', 'adult');
    }
}
