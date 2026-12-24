<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Validation\ValidationRules;
use CodeIgniter\Shield\Authentication\Authenticators\Session;

class Auth extends BaseController
{
    use ResponseTrait;

    public function register(): ResponseInterface
    {
        // 1. Pega as regras de validação padrão do Shield (email único, senha forte, etc.)
        $rules = setting('Validation.registration') ?? (new ValidationRules())->getRegistrationRules();

        // 2. Valida os dados recebidos (suporta JSON body ou form-data)
        if (! $this->validate($rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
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
        $user = $users->findById($users->getInsertID());
        $users->addToDefaultGroup($user);

        // 7. Gera o Access Token para autenticação nas próximas requisições da API
        $token = $user->generateAccessToken('api-token');

        // 8. Retorna resposta 201 (Created) com os dados e o token
        return $this->respond([
            'status' => 201,
            'message' => 'Register success',
            'data'    => [
                'id'       => $user->id,
                'username' => $user->username,
                'email'    => $user->email,
                'token'    => $token->raw_token, // Envie este valor no Header: Authorization: Bearer <token>
            ]
        ], 201);
    }

    public function login(): ResponseInterface
    {
        // 1. Regras básicas de validação
        $rules = [
            'email'    => 'required|valid_email',
            'password' => 'required',
        ];

        if (! $this->validate($rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        // 2. Prepara as credenciais
        $credentials = [
            'email'    => $this->request->getVar('email'),
            'password' => $this->request->getVar('password'),
        ];

        // 3. Usa o autenticador 'session' do Shield apenas para checar as credenciais
        /** @var Session $authenticator */
        $authenticator = auth('session')->getAuthenticator();
        $result        = $authenticator->check($credentials);

        if (! $result->isOK()) {
            return $this->failUnauthorized($result->reason());
        }

        // 4. Obtém o objeto User autenticado
        $user = $result->extraInfo();

        // 5. (Opcional) Revoga tokens anteriores do mesmo dispositivo/tipo para evitar acúmulo
        $user->revokeAllAccessTokens();

        // 6. Gera um novo Access Token
        $token = $user->generateAccessToken('api-token');

        // 7. Retorna o token em JSON
        return $this->respond([
            'status'  => 200,
            'message' => 'Login realizado com sucesso.',
            'data'    => [
                'id'       => $user->id,
                'username' => $user->username,
                'rule'     => $user->getGroups(),
                'email'    => $user->email,
                'token'    => $token->raw_token,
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
}
