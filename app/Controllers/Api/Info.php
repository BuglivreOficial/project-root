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

        // 1. Faz todas as contagens principais em uma única query na tabela users
        // (Ignora usuários excluídos via soft-delete se deleted_at não for nulo)
        $counts = $db->table('users')
            ->select("
                COUNT(*) AS total,
                SUM(CASE WHEN active = 1 AND (status != 'banned' OR status IS NULL) THEN 1 ELSE 0 END) AS active,
                SUM(CASE WHEN active = 0 AND (status != 'banned' OR status IS NULL) THEN 1 ELSE 0 END) AS inactive,
                SUM(CASE WHEN status = 'banned' THEN 1 ELSE 0 END) AS banned
            ")
            ->where('deleted_at IS NULL')
            ->get()
            ->getRowArray();

        // 2. (Opcional) Contagem agrupada por cargo/grupo
        $groupRows = $db->table('auth_groups_users')
            ->select('auth_groups_users.group, COUNT(auth_groups_users.user_id) AS total')
            ->join('users', 'users.id = auth_groups_users.user_id')
            ->where('users.deleted_at IS NULL')
            ->groupBy('auth_groups_users.group')
            ->get()
            ->getResultArray();

        $byGroup = [];
        foreach ($groupRows as $row) {
            $byGroup[$row['group']] = (int) $row['total'];
        }

        return $this->respond([
            'status' => 200,
            'data'   => [
                'total'    => (int) ($counts['total'] ?? 0),
                'active'   => (int) ($counts['active'] ?? 0),
                'inactive' => (int) ($counts['inactive'] ?? 0),
                'banned'   => (int) ($counts['banned'] ?? 0),
                'by_group' => $byGroup,
            ],
        ], 200);
    }
}
