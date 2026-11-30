<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Config;

use Espo\Tools\LayoutManager\LayoutManager;
use RuntimeException;
use stdClass;

final class UserLayout
{
    private const FIELDS = ['callConnectorAgentLoginId', 'callConnectorAgentExtension'];

    public function __construct(private readonly LayoutManager $layoutManager) {}

    public function ensure(): void
    {
        $json = $this->layoutManager->get('User', 'detail');
        $layout = $json === null ? null : json_decode($json, false, 512, JSON_THROW_ON_ERROR);

        if (!is_array($layout)) {
            throw new RuntimeException('The User detail layout is unavailable or invalid.');
        }

        $missing = array_fill_keys(self::FIELDS, true);

        foreach ($layout as $panel) {
            if (!$panel instanceof stdClass || !is_array($panel->rows ?? null)) {
                continue;
            }

            foreach ($panel->rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                foreach ($row as $cell) {
                    if ($cell instanceof stdClass && is_string($cell->name ?? null)) {
                        unset($missing[$cell->name]);
                    }
                }
            }
        }

        if ($missing === []) {
            return;
        }

        $cells = array_map(static fn (string $name): stdClass => (object) ['name' => $name], array_keys($missing));
        if (count($cells) === 1) {
            $cells[] = false;
        }

        $layout[] = (object) ['name' => 'callConnector', 'label' => 'Call Connector', 'rows' => [$cells]];
        $this->layoutManager->set($layout, 'User', 'detail');
        $this->layoutManager->save();
    }
}
