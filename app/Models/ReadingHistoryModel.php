<?php

namespace App\Models;

use CodeIgniter\Model;

class ReadingHistoryModel extends Model
{
    protected $table         = 'reading_history';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['user_id', 'manga_id', 'chapter_id', 'page', 'read_at'];
}
