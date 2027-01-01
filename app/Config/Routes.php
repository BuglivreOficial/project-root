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
    $routes->patch('restore', 'Api\Profiler::cancelDelete');

    // Informar a data de nascimento (uma única vez)
    $routes->put('birth-date', 'Api\Profiler::setBirthDate');
});

//Rotas de conteúdo (catálogo de mangás)
// Leitura: qualquer usuário autenticado. Escrita: admin/superadmin.
// Soft delete, lixeira e restauração: admin/superadmin. Exclusão definitiva: superadmin.
$routes->group('api', ['filter' => 'tokens'], static function ($routes) {
    $manager = ['filter' => 'api-group:admin,superadmin'];
    $root    = ['filter' => 'api-group:superadmin'];

    // --- Tipos ---
    $routes->get('types', 'Api\Type::list');
    $routes->get('types/trash', 'Api\Type::trash', $manager);
    $routes->get('types/(:num)', 'Api\Type::show/$1');
    $routes->post('types', 'Api\Type::create', $manager);
    $routes->patch('types/(:num)', 'Api\Type::update/$1', $manager);
    $routes->delete('types/(:num)', 'Api\Type::delete/$1', $manager);
    $routes->post('types/(:num)/restore', 'Api\Type::restore/$1', $manager);
    $routes->delete('types/(:num)/force', 'Api\Type::forceDelete/$1', $root);

    // --- Autores ---
    $routes->get('authors', 'Api\Author::list');
    $routes->get('authors/trash', 'Api\Author::trash', $manager);
    $routes->get('authors/(:num)', 'Api\Author::show/$1');
    $routes->post('authors', 'Api\Author::create', $manager);
    $routes->patch('authors/(:num)', 'Api\Author::update/$1', $manager);
    $routes->delete('authors/(:num)', 'Api\Author::delete/$1', $manager);
    $routes->post('authors/(:num)/restore', 'Api\Author::restore/$1', $manager);
    $routes->delete('authors/(:num)/force', 'Api\Author::forceDelete/$1', $root);

    // --- Categorias ---
    $routes->get('categories', 'Api\Category::list');
    $routes->get('categories/trash', 'Api\Category::trash', $manager);
    $routes->get('categories/(:num)', 'Api\Category::show/$1');
    $routes->post('categories', 'Api\Category::create', $manager);
    $routes->patch('categories/(:num)', 'Api\Category::update/$1', $manager);
    $routes->delete('categories/(:num)', 'Api\Category::delete/$1', $manager);
    $routes->post('categories/(:num)/restore', 'Api\Category::restore/$1', $manager);
    $routes->delete('categories/(:num)/force', 'Api\Category::forceDelete/$1', $root);

    // --- Coleções (mangás ligados em ordem de leitura) ---
    $routes->get('collections', 'Api\Collection::list');
    $routes->get('collections/trash', 'Api\Collection::trash', $manager);
    $routes->get('collections/(:num)', 'Api\Collection::show/$1');
    $routes->post('collections', 'Api\Collection::create', $manager);
    $routes->patch('collections/(:num)', 'Api\Collection::update/$1', $manager);
    $routes->post('collections/(:num)/mangas', 'Api\Collection::addManga/$1', $manager);
    $routes->put('collections/(:num)/mangas', 'Api\Collection::setMangas/$1', $manager);
    $routes->delete('collections/(:num)/mangas/(:num)', 'Api\Collection::removeManga/$1/$2', $manager);
    $routes->delete('collections/(:num)', 'Api\Collection::delete/$1', $manager);
    $routes->post('collections/(:num)/restore', 'Api\Collection::restore/$1', $manager);
    $routes->delete('collections/(:num)/force', 'Api\Collection::forceDelete/$1', $root);

    // --- Mangás ---
    $routes->get('mangas', 'Api\Manga::list');
    $routes->get('mangas/trash', 'Api\Manga::trash', $manager);
    $routes->get('mangas/(:num)', 'Api\Manga::show/$1');
    $routes->post('mangas', 'Api\Manga::create', $manager);
    $routes->patch('mangas/(:num)', 'Api\Manga::update/$1', $manager);
    $routes->delete('mangas/(:num)', 'Api\Manga::delete/$1', $manager);
    $routes->post('mangas/(:num)/restore', 'Api\Manga::restore/$1', $manager);
    $routes->delete('mangas/(:num)/force', 'Api\Manga::forceDelete/$1', $root);

    // --- Capítulos ---
    $routes->get('mangas/(:num)/chapters', 'Api\Chapter::list/$1');
    $routes->get('mangas/(:num)/chapters/trash', 'Api\Chapter::trash/$1', $manager);
    $routes->post('mangas/(:num)/chapters', 'Api\Chapter::create/$1', $manager);

    $routes->get('chapters/(:num)', 'Api\Chapter::show/$1');
    $routes->patch('chapters/(:num)', 'Api\Chapter::update/$1', $manager);
    $routes->delete('chapters/(:num)', 'Api\Chapter::delete/$1', $manager);
    $routes->post('chapters/(:num)/restore', 'Api\Chapter::restore/$1', $manager);
    $routes->delete('chapters/(:num)/force', 'Api\Chapter::forceDelete/$1', $root);

    // --- Leitura: views, progresso e histórico do próprio usuário ---
    $routes->post('chapters/(:num)/view', 'Api\Reading::view/$1');
    $routes->put('chapters/(:num)/progress', 'Api\Reading::progress/$1');
    $routes->get('history', 'Api\Reading::history');
    $routes->delete('history', 'Api\Reading::clear');
    $routes->delete('history/(:num)', 'Api\Reading::remove/$1');

    // --- Comentários ---
    $routes->get('mangas/(:num)/comments', 'Api\Comment::mangaList/$1');
    $routes->post('mangas/(:num)/comments', 'Api\Comment::createOnManga/$1');
    $routes->get('chapters/(:num)/comments', 'Api\Comment::chapterList/$1');
    $routes->post('chapters/(:num)/comments', 'Api\Comment::createOnChapter/$1');
    $routes->get('comments/reported', 'Api\Comment::reported', $manager);
    $routes->get('comments/(:num)/replies', 'Api\Comment::replies/$1');
    $routes->post('comments/(:num)/replies', 'Api\Comment::reply/$1');
    $routes->delete('comments/(:num)', 'Api\Comment::delete/$1');
    $routes->put('comments/(:num)/like', 'Api\Comment::like/$1');
    $routes->delete('comments/(:num)/like', 'Api\Comment::unlike/$1');
    $routes->post('comments/(:num)/report', 'Api\Comment::report/$1');
    $routes->delete('comments/(:num)/reports', 'Api\Comment::dismissReports/$1', $manager);

    // --- Páginas ---
    $routes->post('chapters/(:num)/pages', 'Api\Page::create/$1', $manager);
    $routes->post('chapters/(:num)/pages/cbz', 'Api\Page::uploadCbz/$1', $manager);
    $routes->put('chapters/(:num)/pages/order', 'Api\Page::reorder/$1', $manager);
    $routes->delete('pages/(:num)', 'Api\Page::delete/$1', $manager);
});


/*************************************************************************************************************************************************************** */

//Rota de análises
$routes->get('api/admin/analysis', 'Api\Info::analysis', ['filter' => ['tokens', 'api-group:admin,superadmin']]);

// Consulta ao catálogo do nexustoons
$routes->group('api/admin/nexus', ['filter' => ['tokens', 'api-group:admin,superadmin']], static function ($routes) {
    $routes->get('mangas', 'Api\Nexus::search');
    $routes->get('mangas/(:num)', 'Api\Nexus::show/$1');
});

$routes->group('api/admin/users', ['filter' => 'api-group:admin,superadmin'], static function ($routes) {
    // Listar usuários (com filtros via query string: ?page=1&status=active)
    $routes->get('/', 'Api\Users::list');

    // Status de banimento (PATCH para atualizar estado, DELETE para remover ban)
    $routes->patch('(:num)/ban', 'Api\Users::ban/$1');
    $routes->delete('(:num)/ban', 'Api\Users::unban/$1');

    // Apagar a data de nascimento informada errada
    $routes->delete('(:num)/birth-date', 'Api\Users::resetBirthDate/$1');

    // Grupos do usuário (PUT/PATCH para definir/trocar, DELETE para revogar)
    $routes->put('(:num)/group', 'Api\Users::changeGroup/$1');
    $routes->delete('(:num)/group/(:segment)', 'Api\Users::removeGroup/$1/$2');
});



$routes->group('api/admin/categories', ['namespace' => 'App\Controllers\Admin', 'filter' => ['tokens', 'api-group:superadmin']], static function ($routes) {
    $routes->get('/', 'Category::list');
    $routes->post('/', 'Category::create');
    $routes->patch('(:num)', 'Category::alter/$1');
    $routes->patch('(:num)/restore', 'Category::restore/$1');    // Restaurar da lixeira
    $routes->delete('(:num)', 'Category::delete/$1');            // Soft delete (lixeira)
    $routes->delete('(:num)/force', 'Category::forceDelete/$1'); // Exclusão definitiva
});
