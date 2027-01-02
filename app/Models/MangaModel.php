<?php

namespace App\Models;

use CodeIgniter\Model;

class MangaModel extends Model
{
    protected $table            = 'mangas';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = true;
    protected $protectFields    = true;
    protected $allowedFields    = ['cover', 'synopsis', 'status', 'adult', 'is_oneshot', 'author_id', 'type_id'];

    protected bool $allowEmptyInserts = false;
    protected bool $updateOnlyChanged = true;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
    protected $deletedField  = 'deleted_at';

    protected $validationRules    = [];
    protected $skipValidation     = false;
    protected $cleanValidationRules = true;
}
