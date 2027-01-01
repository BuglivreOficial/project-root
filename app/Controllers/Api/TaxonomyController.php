<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use CodeIgniter\Model;

/**
 * Base dos recursos simples do catálogo (tipos, autores e categorias).
 * Todos compartilham: id, name (único) e soft delete com purge_at.
 *
 * Rotas atendidas: list, show, create, update, delete, trash, restore, forceDelete.
 */
abstract class TaxonomyController extends ApiController
{
    /**
     * @var class-string<Model>
     */
    protected string $modelClass;

    /** Campo de ordenação padrão. */
    protected string $defaultSort = 'name';

    /** @var list<string> */
    protected array $sortable = ['id', 'name', 'created_at', 'updated_at'];

    /** Tabela que referencia este recurso (bloqueia hard delete em uso). */
    protected ?string $usageTable = null;

    /** Coluna da tabela acima que aponta para este recurso. */
    protected ?string $usageColumn = null;

    /** Regras extras de validação na criação (ex.: description). */
    protected array $extraRules = [];

    // -----------------------------------------------------------------
    // Listagens
    // -----------------------------------------------------------------

    public function list(): ResponseInterface
    {
        return $this->renderList(false);
    }

    public function trash(): ResponseInterface
    {
        return $this->renderList(true);
    }

    public function show(int $id): ResponseInterface
    {
        $row = $this->visibleModel()->find($id);

        if ($row === null) {
            return $this->failNotFound('Registro não encontrado.');
        }

        return $this->respond(['data' => $this->detail($row)]);
    }

    // -----------------------------------------------------------------
    // Escrita
    // -----------------------------------------------------------------

    public function create(): ResponseInterface
    {
        $data = $this->payload();

        if ($data === null) {
            return $this->fail('JSON inválido.', 400);
        }

        if ($data === []) {
            return $this->fail('Nenhum dado enviado.', 400);
        }

        $rules = array_merge(
            ['name' => 'required|string|min_length[2]|max_length[100]'],
            $this->extraRules,
        );

        if (! $this->validateData($data, $rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        $validated = $this->validator->getValidated();

        $conflict = $this->nameConflict($validated['name']);
        if ($conflict !== null) {
            return $conflict;
        }

        try {
            $id = $this->model()->insert($validated);
        } catch (DatabaseException $e) {
            return $this->databaseError($e, 'Não foi possível criar o registro.');
        }

        if ($id === false) {
            return $this->failServerError('Não foi possível criar o registro.');
        }

        return $this->respondCreated(['data' => $this->detail($this->model()->find($id))]);
    }

    public function update(int $id): ResponseInterface
    {
        $model = $this->model();

        if ($model->find($id) === null) {
            return $this->failNotFound('Registro não encontrado.');
        }

        $data = $this->payload();

        if ($data === null) {
            return $this->fail('JSON inválido.', 400);
        }

        if ($data === []) {
            return $this->fail('Nenhum campo para atualizar.', 400);
        }

        $rules = ['name' => 'if_exist|required|string|min_length[2]|max_length[100]'];
        foreach ($this->extraRules as $field => $rule) {
            $rules[$field] = 'if_exist|' . $rule;
        }

        if (! $this->validateData($data, $rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        $validated = $this->validator->getValidated();

        if ($validated === []) {
            return $this->fail('Nenhum campo para atualizar.', 400);
        }

        if (isset($validated['name'])) {
            $conflict = $this->nameConflict($validated['name'], $id);
            if ($conflict !== null) {
                return $conflict;
            }
        }

        try {
            $updated = $model->update($id, $validated);
        } catch (DatabaseException $e) {
            return $this->databaseError($e, 'Não foi possível atualizar o registro.');
        }

        if (! $updated) {
            return $this->failServerError('Não foi possível atualizar o registro.');
        }

        return $this->respond(['data' => $this->detail($this->model()->find($id))]);
    }

    public function delete(int $id): ResponseInterface
    {
        $model = $this->model();

        if ($model->find($id) === null) {
            return $this->failNotFound('Registro não encontrado.');
        }

        $purgeAt = $this->resolvePurgeAt();

        if ($purgeAt === false) {
            return $this->failValidationErrors(['purge_at' => 'Informe uma data futura válida (Y-m-d ou Y-m-d H:i:s).']);
        }

        $model->protect(false)->update($id, [
            'deleted_at' => Time::now()->format('Y-m-d H:i:s'),
            'purge_at'   => $purgeAt,
        ]);

        return $this->respondDeleted(['id' => $id, 'purge_at' => $purgeAt]);
    }

    public function restore(int $id): ResponseInterface
    {
        $model = $this->model();
        $row   = $model->onlyDeleted()->find($id);

        if ($row === null) {
            return $this->failNotFound('Registro não encontrado na lixeira.');
        }

        $conflict = $this->nameConflict($row['name'], $id);
        if ($conflict !== null) {
            return $conflict;
        }

        $model->protect(false)->update($id, ['deleted_at' => null, 'purge_at' => null]);

        return $this->respond(['data' => $this->detail($this->model()->find($id))]);
    }

    public function forceDelete(int $id): ResponseInterface
    {
        $model = $this->model();

        if ($model->onlyDeleted()->find($id) === null) {
            return $this->failNotFound('Registro não encontrado na lixeira.');
        }

        if (! $this->confirmed()) {
            return $this->fail('Confirme a exclusão definitiva com ?confirm=true.', 400);
        }

        if ($this->isInUse($id)) {
            return $this->failResourceExists('Registro em uso por um mangá. Não é possível excluir definitivamente.');
        }

        if (! $model->delete($id, true)) {
            return $this->failServerError('Não foi possível excluir definitivamente.');
        }

        return $this->respondDeleted(['id' => $id]);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    protected function model(): Model
    {
        return new $this->modelClass();
    }

    /**
     * Para quem não pode ver 18+, só os nomes usados em algum mangá livre: o nome de uma
     * categoria adulta também é conteúdo adulto. Os que ainda não têm mangá também ficam de fora.
     */
    protected function visibleModel(): Model
    {
        $adult = $this->canViewAdult();
        $model = $this->model();

        if ($adult) {
            return $model;
        }

        $used = $this->usageTable === 'mangas'
            ? 'SELECT {mangas}.' . $this->usageColumn . ' FROM {mangas}'
            : 'SELECT u.' . $this->usageColumn . ' FROM {' . $this->usageTable . '} u JOIN {mangas} ON {mangas}.id = u.manga_id';

        return $model->where(
            $this->sql('id IN (' . $used . ' WHERE {mangas}.adult = 0 AND {mangas}.deleted_at IS NULL)'),
            null,
            false,
        );
    }

    /**
     * Ponto de extensão: acrescenta dados às linhas de uma listagem.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    protected function decorate(array $rows): array
    {
        return $rows;
    }

    /** Ponto de extensão: dados de um registro sozinho. */
    protected function detail(array $row): array
    {
        return $row;
    }

    private function renderList(bool $onlyDeleted): ResponseInterface
    {
        $perPage = $this->perPage();
        $model   = $this->visibleModel();

        if ($onlyDeleted) {
            $model->onlyDeleted();
        }

        $search = $this->searchTerm();

        if ($search !== '') {
            $model->groupStart()->like('name', $search);
            if (ctype_digit($search)) {
                $model->orWhere('id', (int) $search);
            }
            $model->groupEnd();
        }

        $model->orderBy($this->sortField($this->sortable, $this->defaultSort), $this->sortOrder());

        $data = $model->paginate($perPage);

        return $this->respond([
            'data'  => $this->decorate($data),
            'pager' => $this->pagerInfo($model, $perPage),
        ]);
    }

    /**
     * Verifica nome duplicado considerando também a lixeira.
     * Devolve a resposta 409 quando houver conflito, ou null se estiver livre.
     */
    private function nameConflict(string $name, ?int $exceptId = null): ?ResponseInterface
    {
        $model = $this->model()->withDeleted()->where('name', $name);

        if ($exceptId !== null) {
            $model->where('id !=', $exceptId);
        }

        $existing = $model->first();

        if ($existing === null) {
            return null;
        }

        if ($existing['deleted_at'] !== null) {
            return $this->failResourceExists('Já existe um registro com esse nome na lixeira. Restaure-o em vez de criar um novo.');
        }

        return $this->failResourceExists('Já existe um registro com esse nome.');
    }

    /**
     * Indica se o registro é referenciado por algum mangá (inclusive na lixeira).
     */
    protected function isInUse(int $id): bool
    {
        if ($this->usageTable === null || $this->usageColumn === null) {
            return false;
        }

        $db = db_connect();

        if (! $db->tableExists($this->usageTable)) {
            return false;
        }

        return (int) $db->table($this->usageTable)->where($this->usageColumn, $id)->countAllResults() > 0;
    }

    /**
     * Lê o corpo e remove espaços das pontas dos campos de texto.
     */
    private function payload(): ?array
    {
        $data = $this->bodyArray();

        if ($data === null) {
            return null;
        }

        foreach (array_merge(['name'], array_keys($this->extraRules)) as $field) {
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

        if ((int) $e->getCode() === 1062) {
            return $this->failResourceExists('Já existe um registro com esse nome.');
        }

        return $this->failServerError($message);
    }
}
