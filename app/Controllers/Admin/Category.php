<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\CategoryModel;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\ResponseInterface;

class Category extends BaseController
{
    use ResponseTrait;

    public function list(): ResponseInterface
    {
        $perPage = (int) ($this->request->getGet('perPage') ?? 20);
        $perPage = max(1, min($perPage, 100));

        $trashed = $this->request->getGet('trashed');
        $search  = $this->request->getGet('search');
        // Ignora arrays (?search[]=a) e limita o tamanho da busca
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';

        $model = new CategoryModel();

        // 1. Filtro de lixeira (?trashed=only ou ?trashed=with)
        if ($trashed === 'only') {
            $model->onlyDeleted();
        } elseif ($trashed === 'with') {
            $model->withDeleted();
        }

        // 2. Busca por ID (exato) ou Nome (parcial)
        if ($search !== '') {
            $model->groupStart()->like('name', $search);
            if (ctype_digit($search)) {
                $model->orWhere('id', (int) $search);
            }
            $model->groupEnd();
        }

        $data = $model->orderBy('name', 'ASC')->paginate($perPage);

        // 3. Contagens em instâncias separadas, sem herdar os filtros acima
        $activeCount  = (new CategoryModel())->countAllResults();
        $deletedCount = (new CategoryModel())->onlyDeleted()->countAllResults();

        return $this->respond([
            'data'  => $data,
            'pager' => [
                'currentPage' => $model->pager->getCurrentPage(),
                'perPage'     => $perPage,
                'total'       => $model->pager->getTotal(),
                'pageCount'   => $model->pager->getPageCount(),
            ],
            'counts' => [
                'active'  => $activeCount,
                'deleted' => $deletedCount,
            ],
        ]);
    }

    public function create(): ResponseInterface
    {
        $data = $this->payload();

        if ($data === null) {
            return $this->fail('JSON inválido.', 400);
        }

        if ($data === []) {
            return $this->fail('Nenhum dado enviado.', 400);
        }

        $rules = [
            'name'        => 'required|string|min_length[2]|max_length[100]|is_unique[categories.name]',
            'description' => 'permit_empty|string|max_length[255]',
        ];

        if (! $this->validateData($data, $rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        $model = new CategoryModel();

        try {
            $id = $model->insert($this->validator->getValidated());
        } catch (DatabaseException $e) {
            return $this->databaseError($e, 'Não foi possível criar a categoria.');
        }

        if ($id === false) {
            return $this->failServerError('Não foi possível criar a categoria.');
        }

        return $this->respondCreated(['data' => (new CategoryModel())->find($id)]);
    }

    public function alter(int $id): ResponseInterface
    {
        if ((new CategoryModel())->find($id) === null) {
            return $this->failNotFound('Categoria não encontrada.');
        }

        $data = $this->payload();

        if ($data === null) {
            return $this->fail('JSON inválido.', 400);
        }

        if ($data === []) {
            return $this->fail('Nenhum campo para atualizar.', 400);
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

        try {
            $updated = (new CategoryModel())->update($id, $validated);
        } catch (DatabaseException $e) {
            return $this->databaseError($e, 'Não foi possível atualizar a categoria.');
        }

        if (! $updated) {
            return $this->failServerError('Não foi possível atualizar a categoria.');
        }

        return $this->respond(['data' => (new CategoryModel())->find($id)]);
    }

    public function delete(int $id): ResponseInterface
    {
        if ((new CategoryModel())->find($id) === null) {
            return $this->failNotFound('Categoria não encontrada.');
        }

        if (! (new CategoryModel())->delete($id)) {
            return $this->failServerError('Não foi possível excluir a categoria.');
        }

        return $this->respondDeleted(['id' => $id]);
    }

    public function restore(int $id): ResponseInterface
    {
        if ((new CategoryModel())->onlyDeleted()->find($id) === null) {
            return $this->failNotFound('Categoria não encontrada na lixeira.');
        }

        // protect(false) porque deleted_at não está em allowedFields
        if (! (new CategoryModel())->protect(false)->update($id, ['deleted_at' => null])) {
            return $this->failServerError('Não foi possível restaurar a categoria.');
        }

        return $this->respond(['data' => (new CategoryModel())->find($id)]);
    }

    public function forceDelete(int $id): ResponseInterface
    {
        // Só permite excluir definitivamente o que já está na lixeira
        if ((new CategoryModel())->onlyDeleted()->find($id) === null) {
            return $this->failNotFound('Categoria não encontrada na lixeira.');
        }

        // O segundo parâmetro 'true' força a exclusão definitiva (purge)
        if (! (new CategoryModel())->delete($id, true)) {
            return $this->failServerError('Não foi possível excluir a categoria definitivamente.');
        }

        return $this->respondDeleted(['id' => $id]);
    }

    /**
     * Lê o corpo como JSON ou formulário e remove espaços das pontas.
     * Retorna null se o JSON for inválido.
     */
    private function payload(): ?array
    {
        if ($this->request->is('json')) {
            try {
                $data = $this->request->getJSON(true);
            } catch (HTTPException) {
                return null;
            }

            if (! is_array($data)) {
                return null;
            }
        } elseif ($this->request->is('patch')) {
            // getPost() vem vazio em PATCH (use x-www-form-urlencoded)
            $data = $this->request->getRawInput();
        } else {
            $data = $this->request->getPost();
        }

        foreach (['name', 'description'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }

        return $data;
    }

    /**
     * Converte erros do banco em resposta HTTP sem expor detalhes internos.
     */
    private function databaseError(DatabaseException $e, string $message): ResponseInterface
    {
        log_message('error', $e->getMessage());

        // 1062 = chave duplicada no MySQL/MariaDB
        if ($e->getCode() === 1062) {
            return $this->failResourceExists('Já existe uma categoria com esse nome.');
        }

        return $this->failServerError($message);
    }
}