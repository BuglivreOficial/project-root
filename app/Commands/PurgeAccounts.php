<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Shield\Models\UserIdentityModel;
use CodeIgniter\Shield\Models\UserModel;

class PurgeAccounts extends BaseCommand
{
    protected $group       = 'Auth';
    protected $name        = 'accounts:purge';
    protected $description = 'Exclui contas com prazo de exclusão vencido.';

    public function run(array $params)
    {
        $pending = model(UserIdentityModel::class)
            ->where('type', 'account_deletion')
            ->where('expires <=', date('Y-m-d H:i:s'))
            ->findAll();

        foreach ($pending as $identity) {
            model(UserModel::class)->delete($identity->user_id, true);
        }

        CLI::write(count($pending) . ' conta(s) processada(s).');
    }
}