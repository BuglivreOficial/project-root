<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\HTTP\ResponseInterface;

class Profiler extends BaseController
{
    use ResponseTrait;
    
    public function me(): ResponseInterface
    {
        $user = auth()->user();
        return $this->respond([
            'status'  => 200,
            'message' => 'Usuário autenticado',
            'data'    => [
                'id'       => $user->id,
                'username' => $user->username,
                'rule'     => $user->getGroups(),
                'email'    => $user->email,
            ],
        ], 200);
    }
}
