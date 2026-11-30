<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Controllers;

use Closure;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Controllers\Record;
use Espo\Core\Exceptions\Forbidden;
use stdClass;

final class CallConnectorEvent extends Record
{
    protected function checkAccess(): bool
    {
        $checkAdmin = $this->getAdminCheck($this->acl);

        if ($checkAdmin !== null) {
            return $checkAdmin();
        }

        return $this->user->isAdmin();
    }

    private function getAdminCheck(object $acl): ?Closure
    {
        // EspoCRM 9.3 does not have checkAdmin.
        $check = [$acl, 'checkAdmin'];

        return is_callable($check) ? Closure::fromCallable($check) : null;
    }

    public function postActionCreate(Request $request, Response $response): stdClass
    {
        throw new Forbidden();
    }

    public function putActionUpdate(Request $request, Response $response): stdClass
    {
        throw new Forbidden();
    }

    public function patchActionUpdate(Request $request, Response $response): stdClass
    {
        throw new Forbidden();
    }

    public function deleteActionDelete(Request $request, Response $response): bool
    {
        throw new Forbidden();
    }

    public function postActionCreateLink(Request $request): bool
    {
        throw new Forbidden();
    }

    public function deleteActionRemoveLink(Request $request): bool
    {
        throw new Forbidden();
    }
}
