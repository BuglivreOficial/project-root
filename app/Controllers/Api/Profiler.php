<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Libraries\AgeGate;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Models\RememberModel;
use CodeIgniter\Shield\Models\UserIdentityModel;

class Profiler extends BaseController
{
    use ResponseTrait;
    
    private const DELETE_TYPE = 'account_deletion';
    private const GRACE_DAYS  = 30;

    public function me(): ResponseInterface
    {
        $user = auth()->user();
        $pending = model(UserIdentityModel::class)->getIdentityByType($user, self::DELETE_TYPE);
        return $this->respond([
            'status'  => 200,
            'message' => 'Usuário autenticado',
            'data'    => [
                'id'       => $user->id,
                'username' => $user->username,
                'rule'     => $user->getGroups(),
                'email'    => $user->email,
                'birth_date'     => $user->birth_date,
                'can_view_adult' => AgeGate::canViewAdult($user),
                'deletion_scheduled_at' => $pending?->expires->format(DATE_ATOM),
                'banned'   => $user->isBanned(),
                'banned_message' => $user->banned_message,
            ],
        ], 200);
    }

    /**
     * Grava a data de nascimento uma única vez, para um menor não trocar a idade depois.
     * Para corrigir um engano, um administrador apaga a data em admin/users/{id}/birth-date.
     */
    public function setBirthDate(): ResponseInterface
    {
        $data      = $this->request->is('json') ? (array) $this->request->getJSON(true) : $this->request->getRawInput();
        $birthDate = $data['birth_date'] ?? null;

        if (! AgeGate::isValidBirthDate($birthDate)) {
            return $this->response->setStatusCode(422)
                ->setJSON(['errors' => ['birth_date' => 'Informe uma data de nascimento válida (AAAA-MM-DD).']]);
        }

        $user = auth()->user();
        $db   = db_connect();
        $db->table('users')->where('id', $user->id)->where('birth_date', null)->update(['birth_date' => $birthDate]);

        if ($db->affectedRows() !== 1) {
            return $this->response->setStatusCode(409)
                ->setJSON(['message' => 'A data de nascimento já foi informada e não pode ser trocada.']);
        }

        $user->birth_date = $birthDate;

        return $this->response->setJSON(['data' => [
            'birth_date'     => $birthDate,
            'can_view_adult' => AgeGate::canViewAdult($user),
        ]]);
    }

    public function delete(): ResponseInterface
    {
        $user = auth()->user();

        $data = $this->request->is('json')
            ? (array) $this->request->getJSON(true)
            : $this->request->getRawInput();

        if (! $this->validateData($data, ['password' => 'required|max_byte[72]'])) {
            return $this->response->setStatusCode(422)
                ->setJSON(['errors' => $this->validator->getErrors()]);
        }

        if (! service('throttler')->check('delete_account_' . $user->id, 5, HOUR)) {
            return $this->response->setStatusCode(429)
                ->setJSON(['message' => 'Muitas tentativas. Tente mais tarde.']);
        }

        if (! service('passwords')->verify($data['password'], $user->password_hash)) {
            return $this->response->setStatusCode(403)
                ->setJSON(['message' => 'Senha incorreta.']);
        }

        $identities = model(UserIdentityModel::class);
        $pending    = $identities->getIdentityByType($user, self::DELETE_TYPE);
        $date       = $pending?->expires ?? Time::now()->addDays(self::GRACE_DAYS);

        if ($pending === null) {
            $identities->insert([
                'user_id' => $user->id,
                'type'    => self::DELETE_TYPE,
                'secret'  => (string) $user->id,
                'expires' => $date,
            ]);

            $email = service('email');
            $email->setTo($user->email);
            $email->setSubject('Pedido de exclusão de conta');
            $email->setMessage(
                "Sua conta será excluída em {$date->format('d/m/Y')}. "
                . 'Para cancelar, entre na conta antes dessa data e escolha cancelar a exclusão. '
                . 'Se não foi você, troque sua senha.'
            );

            if (! $email->send(false)) {
                log_message('error', 'Falha no email de exclusão do usuário ' . $user->id);
            }
        }

        $user->revokeAllAccessTokens();
        model(RememberModel::class)->purgeRememberTokens($user);

        return $this->response->setStatusCode(202)->setJSON([
            'message'      => 'Pedido de exclusão registrado.',
            'scheduled_at' => $date->format(DATE_ATOM),
        ]);
    }

    public function cancelDelete(): ResponseInterface
    {
        model(UserIdentityModel::class)
            ->deleteIdentitiesByType(auth()->user(), self::DELETE_TYPE);

        return $this->response->setJSON(['message' => 'Exclusão cancelada.']);
    }
}
