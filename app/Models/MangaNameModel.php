<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Nomes alternativos de um mangá. O primeiro nome é o principal.
 */
class MangaNameModel extends Model
{
    protected $table            = 'manga_names';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = ['manga_id', 'name', 'is_primary'];

    protected bool $allowEmptyInserts = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $validationRules    = [];
    protected $skipValidation     = false;
    protected $cleanValidationRules = true;
}
