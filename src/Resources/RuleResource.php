<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Resources\BaseRestResource;
use DreamFactory\Core\System\Components\RuleError;
use DreamFactory\Core\Utility\Session;

/**
 * What the resources about rules share: who may call them, and that they answer 404 `not_set_up` until available().
 *
 * AccessCheck has run already and decides for a restricted administrator. It would also pass any role that grants the
 * system service, so an administrator's account is asked for here.
 */
abstract class RuleResource extends BaseRestResource
{
    /** Whether this works on this server: the code and its tables are there. Told in system/environment. */
    public static function available(): bool
    {
        return false;
    }

    /** @throws RestException */
    protected function requireAdmin(): void
    {
        if (!boolval(session('user.is_sys_admin'))) {
            throw RuleError::of(403, 'admins_only', 'This is limited to administrators.');
        }
    }

    /** An administrator without a role. @throws RestException */
    protected function requireFullAdmin(): void
    {
        $this->requireAdmin();
        if (!Session::isSysAdmin()) {
            throw RuleError::of(403, 'full_admins_only', 'This is limited to administrators who may do everything.');
        }
    }

    /** @throws RestException */
    protected function requireSetUp(): void
    {
        $this->requireAdmin();
        if (!static::available()) {
            throw RuleError::notSetUp();
        }
    }

    /** Whether the person may do this with another system resource: `app/12`, or `service` for the list. */
    protected function may(string $verb, string $resource): bool
    {
        return (bool)Session::checkServicePermission($verb, $this->getServiceName(), $resource, Session::getRequestor(), false);
    }

    // A verb a resource does not have is answered as everywhere, once the resource is set up.

    protected function handleGET()
    {
        $this->requireSetUp();

        return false;
    }

    protected function handlePOST()
    {
        $this->requireSetUp();

        return false;
    }

    protected function handlePUT()
    {
        $this->requireSetUp();

        return false;
    }

    protected function handlePATCH()
    {
        $this->requireSetUp();

        return false;
    }

    protected function handleDELETE()
    {
        $this->requireSetUp();

        return false;
    }

    protected function getApiDocPaths()
    {
        return [];
    }

    protected function getApiDocRequests()
    {
        return [];
    }

    protected function getApiDocResponses()
    {
        return [];
    }

    protected function getApiDocSchemas()
    {
        return [];
    }
}
