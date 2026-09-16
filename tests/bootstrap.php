<?php

declare(strict_types=1);

use DI\ContainerBuilder;

require __DIR__ . '/../vendor/autoload.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    // Tests run in CLI; give resolvers that read $_SESSION a real array to use.
    $_SESSION = [];
}

$containerBuilder = new ContainerBuilder();

$settings = require __DIR__ . '/../app/settings.php';
$settings($containerBuilder);

$dependencies = require __DIR__ . '/../app/dependencies.php';
$dependencies($containerBuilder);

/** @var \Psr\Container\ContainerInterface $container */
$GLOBALS['test_container'] = $containerBuilder->build();
