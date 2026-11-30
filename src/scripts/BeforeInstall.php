<?php

declare(strict_types=1);

use Espo\Core\Container;
use Espo\Core\InjectableFactory;
use Espo\Tools\LayoutManager\LayoutManager;

final class BeforeInstall
{
    public function run(Container $container): void
    {
        $manager = $container->getByClass(InjectableFactory::class)->create(LayoutManager::class);
        $json = $manager->get('User', 'detail');

        if ($json === null || !is_array(json_decode($json, false, 512, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('The User detail layout is unavailable or invalid.');
        }
    }
}
