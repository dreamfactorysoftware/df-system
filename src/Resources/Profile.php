<?php
namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\Utility\AccessStatusCodes;
use DreamFactory\Core\Utility\Session;

/**
 * The profile of the administrator who is signed in. Administrators with a
 * role have one, too: their role decides whether admin/profile is part of it.
 */
class Profile extends UserProfileResource
{
    /** @inheritdoc */
    protected function handleGET()
    {
        $this->checkAdministrator();

        return parent::handleGET();
    }

    /** @inheritdoc */
    protected function handlePOST()
    {
        $this->checkAdministrator();

        return parent::handlePOST();
    }

    /**
     * Is an administrator account signed in, with or without a role
     *
     * @throws UnauthorizedException
     */
    private function checkAdministrator()
    {
        if (!Session::isSysAdmin() && !boolval(session('user.is_sys_admin'))) {
            $e = new UnauthorizedException('You are not authorized to perform this action.');
            throw class_exists(AccessStatusCodes::class) ? AccessStatusCodes::refused($e) : $e;
        }
    }
}
