<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use Espo\Modules\CallConnector\Tools\Config\UserLayout;
use Espo\Tools\LayoutManager\LayoutManager;
use PHPUnit\Framework\TestCase;

final class UserLayoutTest extends TestCase
{
    public function testPreservesExistingLayoutAndAddsOnlyMissingFields(): void
    {
        $layout = [
            (object) [
                'label' => 'Custom panel',
                'customOptions' => (object) [],
                'rows' => [[(object) ['name' => 'callConnectorAgentLoginId'], (object) ['name' => 'title']]],
            ],
        ];
        $manager = $this->createMock(LayoutManager::class);
        $manager->method('get')->with('User', 'detail')->willReturn(json_encode($layout, JSON_THROW_ON_ERROR));
        $manager->expects(self::once())->method('set')->with(
            self::callback(static function (array $updated) use ($layout): bool {
                return $updated[0] == $layout[0] &&
                    count($updated) === 2 &&
                    $updated[1]->rows[0][0]->name === 'callConnectorAgentExtension' &&
                    $updated[1]->rows[0][1] === false;
            }),
            'User',
            'detail',
        );
        $manager->expects(self::once())->method('save');

        (new UserLayout($manager))->ensure();
    }

    public function testExistingFieldsAreNotAddedAgain(): void
    {
        $layout = [(object) ['rows' => [[
            (object) ['name' => 'callConnectorAgentLoginId'],
            (object) ['name' => 'callConnectorAgentExtension'],
        ]]]];
        $manager = $this->createMock(LayoutManager::class);
        $manager->method('get')->willReturn(json_encode($layout, JSON_THROW_ON_ERROR));
        $manager->expects(self::never())->method('set');
        $manager->expects(self::never())->method('save');

        (new UserLayout($manager))->ensure();
    }
}
