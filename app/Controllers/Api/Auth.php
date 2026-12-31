<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Libraries\AgeGate;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Validation\ValidationRules;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Models\RememberModel;
use CodeIgniter\Shield\Models\UserIdentityModel;

class Auth extends BaseController
{
    use ResponseTrait;

    private const RESET_TYPE   = 'password_reset';
    private const MAX_ATTEMPTS = 5;

    public function register(): ResponseInterface
    {
        // 1. Pega as regras de validação padrão do Shield (email único, senha forte, etc.)
        $rules = setting('Validation.registration') ?? (new ValidationRules())->getRegistrationRules();

        // 2. Valida os dados recebidos (suporta JSON body ou form-data)
        if (! $this->validate($rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        // Opcional para não quebrar versões antigas do app: sem ela, a conta não vê conteúdo 18+
        $birthDate = $this->request->getVar('birth_date');

        if ($birthDate !== null && ! AgeGate::isValidBirthDate($birthDate)) {
            return $this->failValidationErrors(['birth_date' => 'Informe uma data de nascimento válida (AAAA-MM-DD).']);
        }

        // 3. Instancia o provedor de usuários do Shield
        $users = auth()->getProvider();

        // 4. Cria a entidade com os dados validados
        $user = new User([
            'username' => $this->request->getVar('username'),
            'email'    => $this->request->getVar('email'),
            'password' => $this->request->getVar('password'),
        ]);

        // 5. Salva nas tabelas `users` e `auth_identities`
        if (! $users->save($user)) {
            return $this->failServerError('Erro ao salvar o usuário no banco de dados.');
        }

        // 6. Recupera o usuário recém-criado com o ID gerado e adiciona ao grupo padrão ('user')
        $userId = $users->getInsertID();

        if ($birthDate !== null) {
            db_connect()->table('users')->where('id', $userId)->update(['birth_date' => $birthDate]);
        }

        $user = $users->findById($userId);
        $users->addToDefaultGroup($user);

        // 7. Gera o Access Token para autenticação nas próximas requisições da API
        $token = $user->generateAccessToken('api-token');

        $pending = model(UserIdentityModel::class)->getIdentityByType($user, 'account_deletion');

        // 8. Retorna resposta 201 (Created) com os dados e o token
        return $this->respond([
            'status' => 201,
            'message' => 'Register success',
            'data'    => [
                'id'       => $user->id,
                'username' => $user->username,
                'email'    => $user->email,
                'token'    => $token->raw_token,
                'deletion_scheduled_at' => $pending?->expires->format(DATE_ATOM),
                'banned'   => $user->isBanned(),
                'banned_message' => $user->banned_message,
            ]
        ], 201);
    }

    public function login(): ResponseInterface
    {
        $rules = [
            'email'    => 'required|valid_email|max_length[254]',
            'password' => 'required|max_byte[72]',
        ];

        if (! $this->validate($rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        $key = 'login_' . md5($this->request->getIPAddress());

        if (! service('throttler')->check($key, 10, MINUTE)) {
            return $this->failTooManyRequests('Muitas tentativas. Tente mais tarde.');
        }

        /** @var Session $authenticator */
        $authenticator = auth('session')->getAuthenticator();

        $result = $authenticator->check([
            'email'    => $this->request->getVar('email'),
            'password' => $this->request->getVar('password'),
        ]);

        // mensagem genérica: não revela se o email existe
        if (! $result->isOK()) {
            return $this->failUnauthorized('Email ou senha inválidos.');
        }

        $user = $result->extraInfo();

        // check() não bloqueia usuários banidos
        if ($user->isBanned()) {
            return $this->failForbidden('Conta suspensa.');
        }

        $pending = model(UserIdentityModel::class)->getIdentityByType($user, 'account_deletion');

        $user->revokeAllAccessTokens();
        $token = $user->generateAccessToken('api-token');

        return $this->respond([
            'status'  => 200,
            'message' => 'Login realizado com sucesso.',
            'data'    => [
                'id'                    => $user->id,
                'username'              => $user->username,
                'rule'                  => $user->getGroups(),
                'email'                 => $user->email,
                'token'                 => $token->raw_token,
                'deletion_scheduled_at' => $pending?->expires->format(DATE_ATOM),
            ],
        ], 200);
    }

    public function logout(): ResponseInterface
    {
        $user  = auth()->user();
        $token = $user?->currentAccessToken();

        if ($token !== null) {
            $user->revokeAccessTokenBySecret($token->secret);
        }

        return $this->respond([
            'status'  => true,
            'message' => 'Logout realizado e token revogado.',
        ], 200);
    }

    public function forgotPassword(): ResponseInterface
    {
        $data = $this->input();

        if (! $this->validateData($data, ['email' => 'required|valid_email|max_length[254]'])) {
            return $this->error(422, ['errors' => $this->validator->getErrors()]);
        }

        $throttler = service('throttler');
        $ipKey     = 'forgot_ip_' . md5($this->request->getIPAddress());
        $mailKey   = 'forgot_mail_' . md5(strtolower($data['email']));

        if (! $throttler->check($ipKey, 3, HOUR) || ! $throttler->check($mailKey, 5, DAY)) {
            return $this->error(429, ['message' => 'Muitas tentativas. Tente mais tarde.']);
        }

        $user = auth()->getProvider()->findByCredentials(['email' => $data['email']]);

        if ($user !== null) {
            $identities = model(UserIdentityModel::class);
            $identities->deleteIdentitiesByType($user, self::RESET_TYPE);

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            $identities->insert([
                'user_id' => $user->id,
                'type'    => self::RESET_TYPE,
                'secret'  => $this->hashCode($user->id, $code),
                'extra'   => '0', // tentativas
                'expires' => Time::now()->addMinutes(10),
            ]);

            $email = service('email');
            $email->setTo($user->email);
            $email->setSubject('Redefinição de senha');
            $email->setMessage("Seu código é {$code}. Ele vale por 10 minutos.");

            if (! $email->send(false)) {
                log_message('error', 'Falha no email de reset do usuário ' . $user->id);
            }
        }

        return $this->response->setJSON([
            'message' => 'Se o email estiver cadastrado, você receberá um código.',
        ]);
    }

    public function resetPassword(): ResponseInterface
    {
        $data = $this->input();

        $rules = [
            'email'            => 'required|valid_email|max_length[254]',
            'code'             => 'required|exact_length[6]|is_natural',
            'password'         => 'required|max_byte[72]',
            'password_confirm' => 'required|matches[password]',
        ];

        if (! $this->validateData($data, $rules)) {
            return $this->error(422, ['errors' => $this->validator->getErrors()]);
        }

        $key = 'reset_ip_' . md5($this->request->getIPAddress());

        if (! service('throttler')->check($key, 10, HOUR)) {
            return $this->error(429, ['message' => 'Muitas tentativas. Tente mais tarde.']);
        }

        $invalid = ['message' => 'Código inválido ou expirado.'];

        $users = auth()->getProvider();
        $user  = $users->findByCredentials(['email' => $data['email']]);

        if ($user === null) {
            return $this->error(400, $invalid);
        }

        $identity = model(UserIdentityModel::class)->getIdentityByType($user, self::RESET_TYPE);

        if ($identity === null || Time::now()->isAfter($identity->expires)) {
            return $this->error(400, $invalid);
        }

        $db    = db_connect(config('Auth')->DBGroup);
        $table = config('Auth')->tables['identities'];

        // conta a tentativa antes de comparar o código
        $db->table($table)
            ->set('extra', 'extra + 1', false)
            ->where('id', $identity->id)
            ->where('extra <', self::MAX_ATTEMPTS)
            ->update();

        if (
            $db->affectedRows() !== 1
            || ! hash_equals($identity->secret, $this->hashCode($user->id, (string) $data['code']))
        ) {
            return $this->error(400, $invalid);
        }

        $check = service('passwords')->check($data['password'], $user);

        if (! $check->isOK()) {
            return $this->error(422, ['errors' => ['password' => $check->reason()]]);
        }

        // consome o código (uso único)
        $db->table($table)->where('id', $identity->id)->delete();

        if ($db->affectedRows() !== 1) {
            return $this->error(400, $invalid);
        }

        $user->password = $data['password'];
        $users->save($user);

        // derruba os acessos antigos
        $user->revokeAllAccessTokens();
        model(RememberModel::class)->purgeRememberTokens($user);

        return $this->response->setJSON(['message' => 'Senha redefinida com sucesso.']);
    }

    private function input(): array
    {
        return $this->request->is('json')
            ? (array) $this->request->getJSON(true)
            : (array) $this->request->getPost();
    }

    private function hashCode(int|string $userId, string $code): string
    {
        return hash_hmac('sha256', $userId . ':' . $code, config('Encryption')->key);
    }

    private function error(int $status, array $body): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setJSON($body);
    }
}
