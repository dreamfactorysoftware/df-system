<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Utility\Session;

/**
 * What the administrator who asks sees of the rule sheet. One without a role sees all. For the others it is what they
 * may read elsewhere: APIs with the list of services, else those their own role can use; roles, keys and people with
 * their lists. The rest is counted and not named.
 */
final class SheetScope
{
    private function __construct(
        public readonly bool $full,
        public readonly bool $apis,
        public readonly bool $roles,
        public readonly bool $keys,
        public readonly bool $people,
        /** What the own role allows, for somebody who may not read the list of services. */
        public readonly ?RoleRights $own
    ) {
    }

    /** @param \Closure(string $verb, string $resource): bool $may whether the person may do this in the system API */
    public static function ofSession(\Closure $may): self
    {
        if (Session::isSysAdmin()) {
            return new self(true, true, true, true, true, null);
        }
        $apis = $may(Verbs::GET, 'service');

        return new self(
            false, $apis, $may(Verbs::GET, 'role'), $may(Verbs::GET, 'app'), $may(Verbs::GET, 'user'),
            $apis ? null : RoleRights::of((array)Session::get('role.services'))
        );
    }

    public function api(int $serviceId): bool
    {
        return $this->apis || $this->own->somewhere($serviceId) !== '';
    }

    public function table(int $serviceId, string $table): bool
    {
        return $this->apis || ApiRights::letters($this->own, $serviceId, $table) !== '';
    }

    /** Another part of an API: `_proc/total`. */
    public function component(int $serviceId, string $component): bool
    {
        return $this->apis || $this->own->can($serviceId, $component) !== '';
    }
}
