<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Models\CategoryModel;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\HTTP\ResponseInterface;

class Category extends BaseController
{
    use ResponseTrait;

    public function list(): ResponseInterface
    {
        $perPage = (int) ($this->request->getGet('perPage') ?? 20);
        $perPage = max(1, min($perPage, 100));

        return $this->paginate(model(CategoryModel::class)->orderBy('name', 'ASC'), $perPage);
    }
}
