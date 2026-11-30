<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Auth;

use Espo\Core\Api\Request;
use Espo\Core\Utils\Log;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;

final class MachineGuard
{
    public function __construct(
        private readonly SettingsProvider $settings,
        private readonly Log $log,
    ) {}

    public function authenticate(Request $request, ?string $bodyKey = null): int
    {
        $address = $request->getServerParam('REMOTE_ADDR');
        $status = $this->settings->getAuthenticator()->authenticate(
            $request->getHeader('X-Call-Connector-Key'),
            $bodyKey,
            is_string($address) ? $address : '',
        );

        if ($status === 401 || $status === 403) {
            $this->log->warning('Call Connector machine authentication failed.', ['status' => $status]);
        }

        return $status;
    }
}
