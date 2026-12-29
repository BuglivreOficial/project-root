<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */


$routes->group('api/auth', static function ($routes) {
    $routes->post('register', 'Api\Auth::register');
    $routes->post('login', 'Api\Auth::login');
    $routes->post('forgot-password', 'Api\Auth::forgotPassword');
    $routes->post('reset-password', 'Api\Auth::resetPassword');
    $routes->post('logout', 'Api\Auth::logout', ['filter' => 'tokens']);
});

//Rotas perfil
$routes->group('api/profile', ['filter' => 'tokens'], static function ($routes) {
    // Buscar dados do perfil autenticado
    $routes->get('/', 'Api\Profiler::me');

    // Solicitar exclusão da conta (agendamento/soft delete)
    $routes->delete('/', 'Api\Profiler::delete');

    // Cancelar exclusão agendada (restaurar estado da conta)
    $routes->patch('/restore', 'Api\Profiler::cancelDelete');
});


/*************************************************************************************************************************************************************** */

//Rota de análises
$routes->get('api/admin/analysis', 'Api\Info::analysis');

$routes->group('api/admin/users', ['filter' => 'api-group:admin,superadmin'], static function ($routes) {
    // Listar usuários (com filtros via query string: ?page=1&status=active)
    $routes->get('/', 'Api\Users::index');

    // Status de banimento (PATCH para atualizar estado, DELETE para remover ban)
    $routes->patch('(:num)/ban', 'Api\Users::ban/$1');
    $routes->delete('(:num)/ban', 'Api\Users::unban/$1');

    // Grupos do usuário (PUT/PATCH para definir/trocar, DELETE para revogar)
    $routes->put('(:num)/group', 'Api\Users::changeGroup/$1');
    $routes->delete('(:num)/group/(:segment)', 'Api\Users::removeGroup/$1/$2');
});



$routes->group('api/admin/categories', ['namespace' => 'App\Controllers\Admin', 'filter' => ['tokens', 'api-group:superadmin,admin']], static function ($routes) {
    $routes->get('/', 'Category::list');
    $routes->post('/', 'Category::create');
    $routes->patch('(:num)', 'Category::alter/$1');
    $routes->delete('(:num)', 'Category::delete/$1');
});
