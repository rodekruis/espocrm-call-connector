<?php

declare(strict_types=1);

use Espo\Core\Container;
use Espo\Core\InjectableFactory;
use Espo\Modules\CallConnector\Tools\Config\Setup;
use Espo\Modules\CallConnector\Tools\Config\UserLayout;

final class AfterInstall
{
    public function run(Container $container): void
    {
        $factory = $container->getByClass(InjectableFactory::class);
        $factory->create(Setup::class)->ensure();
        $factory->create(UserLayout::class)->ensure();
    }
}
