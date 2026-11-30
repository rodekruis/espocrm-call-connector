<?php

declare(strict_types=1);

$extensionLoader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
require (getenv('ESPOCRM_ROOT') ?: '/var/www/html') . '/bootstrap.php';
$GLOBALS['callConnectorTestApplication'] = new Espo\Core\Application();
$GLOBALS['callConnectorTestApplication']->setupSystemUser();
$extensionLoader->unregister();
$extensionLoader->register(true);
