<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\HTTP\ResponseInterface;

class Info extends BaseController
{
    use ResponseTrait;

    public function analysis(): ResponseInterface
    {
        $db = db_connect();

        $total = $db->table('users')
            ->where('deleted_at', null)
            ->countAllResults();

        $banned = $db->table('users')
            ->where('deleted_at', null)
            ->where('status', 'banned')
            ->countAllResults();

        $active = $db->table('users')
            ->where('deleted_at', null)
            ->where('active', 1)
            ->countAllResults();

        return $this->respond([
            'status'  => 200,
            'message' => 'Análise de usuários',
            'data'    => [
                'total'  => $total,
                'banned' => $banned,
                'active' => $active,
            ],
        ]);
    }
}
