<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Páginas de um capítulo (imagem local ou URL https + ordem).
 */
class PageModel extends Model
{
    protected $table            = 'pages';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = ['chapter_id', 'image', 'position'];

    protected bool $allowEmptyInserts = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $validationRules    = [];
    protected $skipValidation     = false;
    protected $cleanValidationRules = true;
}
