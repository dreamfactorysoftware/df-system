<?php
namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\Utility\AccessStatusCodes;
use DreamFactory\Core\Utility\Session;

class Profile extends UserProfileResource
{
    /** @inheritdoc */
    protected function handleGET()
    {
        if (!Session::isSysAdmin()) {
            $e = new UnauthorizedException('You are not authorized to perform this action.');
            throw class_exists(AccessStatusCodes::class) ? AccessStatusCodes::refused($e) : $e;
        }

        return parent::handleGET();
    }

    /** @inheritdoc */
    protected function handlePOST()
    {
        if (!Session::isSysAdmin()) {
            $e = new UnauthorizedException('You are not authorized to perform this action.');
            throw class_exists(AccessStatusCodes::class) ? AccessStatusCodes::refused($e) : $e;
        }

        return parent::handlePOST();
    }
}