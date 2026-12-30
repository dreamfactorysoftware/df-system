<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Enums\Verbs;

/**
 * For resources whose POST carries a token or is answered with one, or with a key: what is told once is not kept by a
 * browser or a proxy, and scripts and log services, which get events with the whole request and answer, are not told of
 * it. The change log is.
 */
trait TellsOnce
{
    protected function respond()
    {
        $response = parent::respond();

        return $response->setHeaders(['Cache-Control' => 'no-store'] + $response->getHeaders());
    }

    protected function firePreProcessEvent($name = null, $resource = null)
    {
        if ($this->action !== Verbs::POST) {
            parent::firePreProcessEvent($name, $resource);
        }
    }

    protected function firePostProcessEvent($name = null, $resource = null)
    {
        if ($this->action !== Verbs::POST) {
            parent::firePostProcessEvent($name, $resource);
        }
    }

    protected function fireFinalEvent($name = null, $resource = null)
    {
        if ($this->action !== Verbs::POST) {
            parent::fireFinalEvent($name, $resource);
        }
    }
}
