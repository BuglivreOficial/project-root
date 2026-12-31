<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;

class Users extends BaseController
{
    use ResponseTrait;

    private const DEFAULT_LIMIT = 15;
    private const MAX_LIMIT     = 100;

    // ---------------------------------------------------------------------
    // Listagem
    // ---------------------------------------------------------------------

    public function list(): ResponseInterface
    {
        $actor = auth()->user();
        if ($actor === null || $this->getUserHighestLevel($actor) < $this->listMinLevel()) {
            return $this->failForbidden('Você não tem permissão para listar usuários.');
        }

        $db = db_connect();

        $limit = (int) ($this->request->getGet('limit') ?? self::DEFAULT_LIMIT);
        $limit = ($limit > 0 && $limit <= self::MAX_LIMIT) ? $limit : self::DEFAULT_LIMIT;

        $banned = $this->request->getGet('banned');
        $groups = $this->request->getGet('groups');
        $search = $this->request->getGet('search');
        $search = is_string($search) ? trim($search) : '';

        // E-mail via subquery: sem JOIN, sem linhas duplicadas, paginação correta.
        $emailSql = "(SELECT ai.secret FROM auth_identities ai
                      WHERE ai.user_id = users.id AND ai.type = 'email_password' LIMIT 1)";

        $userModel = auth()->getProvider();
        $userModel->select(
            "users.id, users.username, users.status, users.status_message,
             users.active, users.created_at,
             {$emailSql} AS email,
             (SELECT GROUP_CONCAT(ag.`group` ORDER BY ag.`group`)
                FROM auth_groups_users ag
               WHERE ag.user_id = users.id) AS groups_list",
            false
        );

        // Filtro: banido / não banido
        if ($banned !== null && $banned !== '') {
            $isBanned = filter_var($banned, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($isBanned === true) {
                $userModel->where('users.status', 'banned');
            } elseif ($isBanned === false) {
                $userModel->groupStart()
                    ->where('users.status !=', 'banned')
                    ->orWhere('users.status', null)
                    ->groupEnd();
            }
        }

        // Filtro: grupos (?groups=admin,user) via subquery, sem alterar groups_list
        if (is_string($groups) && $groups !== '') {
            $groupArray = array_values(array_filter(array_map('trim', explode(',', $groups))));

            if ($groupArray !== []) {
                $sub = $db->table('auth_groups_users')
                    ->select('user_id')
                    ->whereIn('group', $groupArray)
                    ->getCompiledSelect();

                $userModel->where("users.id IN ({$sub})", null, false);
            }
        }

        // Filtro: ID exato ou e-mail parcial
        if ($search !== '') {
            $like = $db->escape('%' . $search . '%');

            if (ctype_digit($search)) {
                $userModel->groupStart()
                    ->where('users.id', (int) $search)
                    ->orWhere("{$emailSql} LIKE {$like}", null, false)
                    ->groupEnd();
            } else {
                $userModel->where("{$emailSql} LIKE {$like}", null, false);
            }
        }

        $usuarios = $userModel->paginate($limit);

        $dados = array_map(static function ($user) {
            return [
                'id'            => (int) $user->id,
                'username'      => $user->username,
                'email'         => $user->email,
                'groups'        => $user->groups_list ? explode(',', $user->groups_list) : [],
                'active'        => (bool) $user->active,
                'banned'        => $user->status === 'banned',
                'banned_reason' => $user->status === 'banned' ? $user->status_message : null,
                'created_at'    => $user->created_at?->toDateTimeString(),
            ];
        }, $usuarios);

        return $this->respond([
            'status' => 200,
            'data'   => $dados,
            'pager'  => [
                'currentPage' => $userModel->pager->getCurrentPage(),
                'perPage'     => $limit,
                'totalPages'  => $userModel->pager->getPageCount(),
                'totalItems'  => $userModel->pager->getTotal(),
            ],
        ]);
    }

    // ---------------------------------------------------------------------
    // Ban / Unban
    // ---------------------------------------------------------------------

    public function ban($id = null): ResponseInterface
    {
        $targetUser = $this->findTargetUser($id);
        if ($targetUser === null) {
            return $this->failNotFound('Usuário não encontrado.');
        }

        if ((int) $targetUser->id === (int) auth()->id()) {
            return $this->failValidationErrors('Você não pode banir a sua própria conta.');
        }

        if (! $this->canManageUser($targetUser)) {
            return $this->failForbidden('Você não tem permissão para banir um usuário com cargo igual ou superior ao seu.');
        }

        $reason = $this->sanitizeReason($this->request->getVar('reason'));

        $targetUser->ban($reason);
        $targetUser->revokeAllAccessTokens();

        return $this->respond([
            'status'  => true,
            'message' => 'Usuário banido com sucesso.',
            'data'    => [
                'id'            => (int) $targetUser->id,
                'banned'        => $targetUser->isBanned(),
                'banned_reason' => $targetUser->getBanMessage(),
            ],
        ]);
    }

    public function unban($id = null): ResponseInterface
    {
        $targetUser = $this->findTargetUser($id);
        if ($targetUser === null) {
            return $this->failNotFound('Usuário não encontrado.');
        }

        if (! $this->canManageUser($targetUser)) {
            return $this->failForbidden('Você não tem permissão para desbanir um usuário com cargo igual ou superior ao seu.');
        }

        if (! $targetUser->isBanned()) {
            return $this->failValidationErrors('Este usuário não está banido.');
        }

        $targetUser->unBan();

        return $this->respond([
            'status'  => true,
            'message' => 'Banimento removido com sucesso.',
            'data'    => [
                'id'     => (int) $targetUser->id,
                'banned' => $targetUser->isBanned(),
            ],
        ]);
    }

    // ---------------------------------------------------------------------
    // Grupos
    // ---------------------------------------------------------------------

    public function changeGroup($id = null): ResponseInterface
    {
        $targetUser = $this->findTargetUser($id);
        if ($targetUser === null) {
            return $this->failNotFound('Usuário não encontrado.');
        }

        if ((int) $targetUser->id === (int) auth()->id()) {
            return $this->failValidationErrors('Você não pode alterar os seus próprios grupos.');
        }

        if (! $this->canManageUser($targetUser)) {
            return $this->failForbidden('Você não tem permissão para alterar os grupos de um usuário com cargo igual ou superior ao seu.');
        }

        $groups = $this->parseGroupsInput();
        if ($groups === null) {
            return $this->failValidationErrors('Informe ao menos um grupo válido.');
        }

        $validGroups   = array_keys(config('AuthGroups')->groups);
        $invalidGroups = array_diff($groups, $validGroups);
        if ($invalidGroups !== []) {
            return $this->failValidationErrors('Grupo(s) inválido(s): ' . implode(', ', $invalidGroups));
        }

        // Fail-closed: grupo sem nível definido é recusado.
        $actorLevel = $this->getActorLevel();
        foreach ($groups as $newGroup) {
            $level = $this->getGroupLevel($newGroup);

            if ($level === null) {
                return $this->failValidationErrors("Grupo '{$newGroup}' não possui nível hierárquico definido.");
            }

            if ($level >= $actorLevel) {
                return $this->failForbidden("Você não tem permissão para atribuir o grupo '{$newGroup}'.");
            }
        }

        $targetUser->syncGroups(...$groups);

        return $this->respond([
            'status'  => true,
            'message' => 'Grupo(s) atualizado(s) com sucesso.',
            'data'    => [
                'id'     => (int) $targetUser->id,
                'groups' => $targetUser->getGroups(),
            ],
        ]);
    }

    public function removeGroup($id = null): ResponseInterface
    {
        $targetUser = $this->findTargetUser($id);
        if ($targetUser === null) {
            return $this->failNotFound('Usuário não encontrado.');
        }

        if ((int) $targetUser->id === (int) auth()->id()) {
            return $this->failValidationErrors('Você não pode remover seus próprios grupos.');
        }

        if (! $this->canManageUser($targetUser)) {
            return $this->failForbidden('Você não tem permissão para remover grupos de um usuário com cargo igual ou superior ao seu.');
        }

        $groups = $this->parseGroupsInput();
        if ($groups === null) {
            return $this->failValidationErrors('Informe ao menos um grupo válido para remover.');
        }

        // O usuário precisa continuar com pelo menos um grupo.
        $remainingGroups = array_diff($targetUser->getGroups(), $groups);
        if ($remainingGroups === []) {
            return $this->failValidationErrors('O usuário precisa permanecer em pelo menos um grupo.');
        }

        $targetUser->removeGroup(...$groups);

        return $this->respond([
            'status'  => true,
            'message' => 'Grupo(s) removido(s) com sucesso.',
            'data'    => [
                'id'     => (int) $targetUser->id,
                'groups' => $targetUser->getGroups(),
            ],
        ]);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Busca o usuário alvo. Rejeita IDs que não sejam inteiros positivos.
     */
    /** Apaga a data de nascimento, para a pessoa informar de novo depois de um engano. */
    public function resetBirthDate($id = null): ResponseInterface
    {
        $targetUser = $this->findTargetUser($id);
        if ($targetUser === null) {
            return $this->failNotFound('Usuário não encontrado.');
        }

        if (! $this->canManageUser($targetUser)) {
            return $this->failForbidden('Você não tem permissão para alterar um usuário com cargo igual ou superior ao seu.');
        }

        db_connect()->table('users')->where('id', $targetUser->id)->update(['birth_date' => null]);

        return $this->respond(['status' => true, 'message' => 'Data de nascimento apagada.']);
    }

    private function findTargetUser($id): ?User
    {
        $id = (string) $id;
        if (! ctype_digit($id) || (int) $id <= 0) {
            return null;
        }

        return auth()->getProvider()->findById((int) $id);
    }

    /**
     * Lê grupos de ?groups=, ?group=, string ou array.
     * Retorna null se a entrada for inválida ou ficar vazia após normalização.
     */
    private function parseGroupsInput(): ?array
    {
        $input = $this->request->getVar('groups') ?? $this->request->getVar('group');

        if (is_string($input)) {
            $input = [$input];
        }
        if (! is_array($input)) {
            return null;
        }

        $groups = [];
        foreach ($input as $group) {
            if (! is_string($group)) {
                return null;
            }

            $group = trim($group);
            if ($group !== '') {
                $groups[$group] = true;
            }
        }

        if ($groups === []) {
            return null;
        }

        // array_keys converte chaves numéricas em int; força string de volta.
        return array_map('strval', array_keys($groups));
    }

    /**
     * Motivo do ban: string não vazia com até 255 caracteres. Caso contrário, usa o padrão.
     */
    private function sanitizeReason(mixed $reason): string
    {
        $default = 'Banido pelo administrador.';

        if (! is_string($reason)) {
            return $default;
        }

        $reason = trim($reason);

        return $reason !== '' ? mb_substr($reason, 0, 255) : $default;
    }

    /**
     * Nível mínimo para listar usuários, lido da config (grupo 'admin').
     * Se o grupo sumir da config, retorna PHP_INT_MAX e ninguém lista (fail-closed).
     */
    private function listMinLevel(): int
    {
        return config('AuthGroups')->levelOf('admin') ?? PHP_INT_MAX;
    }

    /**
     * Nível do grupo vindo da config. Null se o grupo não tiver nível válido.
     */
    private function getGroupLevel(string $group): ?int
    {
        return config('AuthGroups')->levelOf($group);
    }

    /**
     * Nível do usuário autenticado. Sem usuário, retorna 0.
     */
    private function getActorLevel(): int
    {
        $actor = auth()->user();

        return $actor === null ? 0 : $this->getUserHighestLevel($actor);
    }

    /**
     * Ator só gerencia alvo com nível estritamente maior.
     */
    private function canManageUser(User $targetUser): bool
    {
        return $this->getActorLevel() > $this->getUserHighestLevel($targetUser);
    }

    /**
     * Maior nível entre os grupos do usuário. Grupos sem nível contam como 0.
     */
    private function getUserHighestLevel(User $user): int
    {
        $maxLevel = 0;

        foreach ($user->getGroups() as $group) {
            $level = $this->getGroupLevel($group) ?? 0;
            if ($level > $maxLevel) {
                $maxLevel = $level;
            }
        }

        return $maxLevel;
    }
}