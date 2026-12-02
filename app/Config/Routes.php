<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Game::index', ['filter' => 'csrf']);
$routes->get('how-it-works', 'Game::how');
$routes->get('stats', 'Game::stats', ['filter' => 'throttle:api']); // rebuilt from every round file when its cache expires
$routes->get('robots.txt', 'Game::robots');
$routes->get('sitemap.xml', 'Game::sitemap');
// filters per route (not per group): start has its own, tighter rate limit bucket
$routes->group('api', static function ($routes) {
    $routes->get('state', 'Game::state', ['filter' => ['csrf', 'throttle:api']]);
    $routes->post('start', 'Game::start', ['filter' => ['csrf', 'throttle:start']]);
    $routes->post('reveal', 'Game::reveal', ['filter' => ['csrf', 'throttle:api']]);
    $routes->post('cancel', 'Game::cancel', ['filter' => ['csrf', 'throttle:api']]);
    $routes->get('claims', 'Game::claims', ['filter' => ['csrf', 'throttle:api']]);
});
