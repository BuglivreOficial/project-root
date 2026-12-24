<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Shield\Config\AuthGroups as ShieldAuthGroups;

class AuthGroups extends ShieldAuthGroups
{
    /**
     * Grupo padrão de novos usuários.
     */
    public string $defaultGroup = 'user';

    /**
     * Grupos do sistema.
     * 'level': peso hierárquico. Quanto maior, maior a autoridade.
     * Todo grupo precisa de um 'level' inteiro. Grupo sem level é recusado na atribuição.
     *
     * @var array<string, array<string, string|int>>
     */
    public array $groups = [
        'superadmin' => [
            'title'       => 'Super Admin',
            'description' => 'Complete control of the site.',
            'level'       => 100,
        ],
        'admin' => [
            'title'       => 'Admin',
            'description' => 'Day to day administrators of the site.',
            'level'       => 80,
        ],
        'developer' => [
            'title'       => 'Developer',
            'description' => 'Site programmers.',
            'level'       => 60,
        ],
        'user' => [
            'title'       => 'User',
            'description' => 'General users of the site. Often customers.',
            'level'       => 10,
        ],
        'beta' => [
            'title'       => 'Beta User',
            'description' => 'Has access to beta-level features.',
            'level'       => 20,
        ],
    ];

    /**
     * Permissões disponíveis no sistema.
     */
    public array $permissions = [
        'admin.access'        => 'Can access the sites admin area',
        'admin.settings'      => 'Can access the main site settings',
        'users.manage-admins' => 'Can manage other admins',
        'users.create'        => 'Can create new non-admin users',
        'users.edit'          => 'Can edit existing non-admin users',
        'users.delete'        => 'Can delete existing non-admin users',
        'beta.access'         => 'Can access beta-level features',
    ];

    /**
     * Matriz de permissões por grupo.
     */
    public array $matrix = [
        'superadmin' => [
            'admin.*',
            'users.*',
            'beta.*',
        ],
        'admin' => [
            'admin.access',
            'users.create',
            'users.edit',
            'users.delete',
            'beta.access',
        ],
        'developer' => [
            'admin.access',
            'admin.settings',
            'users.create',
            'users.edit',
            'beta.access',
        ],
        'user' => [],
        'beta' => [
            'beta.access',
        ],
    ];

    /**
     * Nível do grupo, ou null se o grupo não existir ou não tiver nível inteiro.
     * Null deve ser tratado como negado (fail-closed).
     */
    public function levelOf(string $group): ?int
    {
        $level = $this->groups[$group]['level'] ?? null;

        return is_int($level) ? $level : null;
    }
}