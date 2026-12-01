<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Game::index', ['filter' => 'csrf']);
$routes->get('how-it-works', 'Game::how');
$routes->get('robots.txt', 'Game::robots');
$routes->get('sitemap.xml', 'Game::sitemap');
$routes->group('api', ['filter' => 'csrf'], static function ($routes) {
    $routes->get('state', 'Game::state');
    $routes->post('start', 'Game::start');
    $routes->post('reveal', 'Game::reveal');
});
