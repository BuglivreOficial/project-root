<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\CategoryModel;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\HTTP\Exceptions\HTTPException;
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

    public function create(): ResponseInterface
    {
        $data = $this->payload();

        if ($data === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $rules = [
            'name'        => 'required|string|min_length[2]|max_length[100]|is_unique[categories.name]',
            'description' => 'permit_empty|string|max_length[255]',
        ];

        if (! $this->validateData($data, $rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        $model = model(CategoryModel::class);
        $id    = $model->insert($this->validator->getValidated());

        if ($id === false) {
            return $this->failServerError('Não foi possível criar a categoria.');
        }

        return $this->respondCreated(['data' => $model->find($id)]);
    }

    public function alter(int $id): ResponseInterface
    {
        $model = model(CategoryModel::class);

        if ($model->find($id) === null) {
            return $this->failNotFound('Categoria não encontrada.');
        }

        $data = $this->payload();

        if ($data === null) {
            return $this->fail('JSON inválido.', 400);
        }

        // if_exist permite atualização parcial
        $rules = [
            'name'        => "if_exist|required|string|min_length[2]|max_length[100]|is_unique[categories.name,id,{$id}]",
            'description' => 'if_exist|permit_empty|string|max_length[255]',
        ];

        if (! $this->validateData($data, $rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        $validated = $this->validator->getValidated();

        if ($validated === []) {
            return $this->fail('Nenhum campo para atualizar.', 400);
        }

        if (! $model->update($id, $validated)) {
            return $this->failServerError('Não foi possível atualizar a categoria.');
        }

        return $this->respond(['data' => $model->find($id)]);
    }

    public function delete(int $id): ResponseInterface
    {
        $model = model(CategoryModel::class);

        if ($model->find($id) === null) {
            return $this->failNotFound('Categoria não encontrada.');
        }

        if (! $model->delete($id)) {
            return $this->failServerError('Não foi possível excluir a categoria.');
        }

        return $this->respondDeleted(['id' => $id]);
    }

    /**
     * Lê o corpo como JSON ou formulário. Retorna null se o JSON for inválido.
     */
    private function payload(): ?array
    {
        if (! $this->request->is('json')) {
            return $this->request->getPost();
        }

        try {
            $data = $this->request->getJSON(true);
        } catch (HTTPException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }
}