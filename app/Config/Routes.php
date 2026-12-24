<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */


$routes->group('api', static function ($routes) {
    $routes->post('register', 'Api\Auth::register');
    $routes->post('login', 'Api\Auth::login');
    $routes->post('logout', 'Api\Auth::logout', ['filter' => 'tokens']);
});


//Rotas de profiler
$routes->group('api', ['filter' => 'tokens'], static function ($routes) {
    $routes->get('profiler/me', 'Api\Profiler::me');
});

$routes->group('api/info', ['filter' => ['tokens', 'api-group:superadmin,admin,developer']], static function ($routes) {
    $routes->get('analysis', 'Api\Info::analysis');
});

//Rota de administração
$routes->group('api/users', ['filter' => ['tokens', 'api-group:superadmin,admin,developer']], static function ($routes) {
    $routes->post('list', 'Api\Users::list'); // Só admin e acima
    $routes->post('(:num)/ban', 'Api\Users::ban/$1', ['filter' => 'api-group:superadmin,admin']);
    $routes->post('(:num)/unban', 'Api\Users::unban/$1', ['filter' => 'api-group:superadmin,admin']);
    $routes->post('(:num)/change-group', 'Api\Users::changeGroup/$1');
    $routes->post('(:num)/remove-group', 'Api\Users::removeGroup/$1');
});
