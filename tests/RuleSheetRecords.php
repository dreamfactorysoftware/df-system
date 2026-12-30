<?php

use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\System\Components\RuleSheet;
use DreamFactory\Core\System\Components\SheetScope;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;

/** Records for the tests of the rule sheet, all of them with names from rsx_. */
trait RuleSheetRecords
{
    private function api(string $name, string $type = 'sqlite', ?array $tables = null, array $more = []): int
    {
        $id = (int)DB::table('service')->insertGetId($more + [
            'name' => "rsx_$name", 'label' => ucfirst($name), 'type' => $type, 'is_active' => true, 'created_by_id' => 1,
            'created_date' => '2026-01-01 00:00:00', 'last_modified_date' => '2026-01-01 00:00:00',
        ]);
        if ($tables !== null) {
            $this->keep("rsx_$name", $tables);
        }

        return $id;
    }

    /** What DreamFactory keeps after it has read the tables. */
    private function keep(string $service, array $tables): void
    {
        $kept = [];
        foreach ($tables as $table) {
            $kept[strtolower($table)] = new TableSchema(['name' => $table, 'resourceName' => $table]);
        }
        \ServiceManager::getService($service)->addToCache('tables', $kept, true);
    }

    private function role(string $name, array $lines = [], bool $active = true): int
    {
        $id = (int)DB::table('role')->insertGetId([
            'name' => "rsx_$name", 'is_active' => $active, 'created_date' => '2026-01-01 00:00:00', 'last_modified_date' => '2026-01-01 00:00:00',
        ]);
        foreach ($lines as $line) {
            [$service, $component, $mask] = [$line[0], $line[1], $line[2]];
            DB::table('role_service_access')->insert([
                'role_id' => $id, 'service_id' => $service, 'component' => $component, 'verb_mask' => $mask, 'requestor_mask' => $line[3] ?? 1,
                'filters' => json_encode($line[4] ?? []), 'filter_op' => 'AND', 'created_date' => '2026-01-01 00:00:00', 'last_modified_date' => '2026-01-01 00:00:00',
            ]);
        }

        return $id;
    }

    private function key(string $name, ?int $role, array $more = []): int
    {
        return (int)DB::table('app')->insertGetId($more + [
            'name' => $name, 'api_key' => hash('sha256', $name), 'role_id' => $role, 'is_active' => true, 'type' => 0, 'created_by_id' => 1,
            'created_date' => '2026-12-26 09:10:00', 'last_modified_date' => '2026-12-26 09:10:00',
        ]);
    }

    private function person(string $name, array $more = []): int
    {
        return (int)DB::table('user')->insertGetId($more + [
            'name' => $name, 'email' => strtr(strtolower($name), [' ' => '.']) . '@rsx.example', 'is_active' => true, 'is_sys_admin' => false,
            'created_date' => '2026-01-01 00:00:00', 'last_modified_date' => '2026-01-01 00:00:00',
        ]);
    }

    private function gives(int $user, int $app, int $role): void
    {
        DB::table('user_to_app_to_role')->insert(['user_id' => $user, 'app_id' => $app, 'role_id' => $role]);
    }

    private function forget(): void
    {
        $roles = DB::table('role')->where('name', 'like', 'rsx_%')->pluck('id');
        $users = DB::table('user')->where('email', 'like', '%@rsx.example')->pluck('id');
        $apps = DB::table('app')->whereIn('role_id', $roles)->orWhere('name', 'like', 'rsx_%')->pluck('id');
        DB::table('user_to_app_to_role')->whereIn('user_id', $users)->orWhereIn('role_id', $roles)->delete();
        DB::table('app')->whereIn('id', $apps)->delete();
        DB::table('user')->whereIn('id', $users)->delete();
        DB::table('role_service_access')->whereIn('role_id', $roles)->delete();
        DB::table('role')->whereIn('id', $roles)->delete();
        DB::table('service')->where('name', 'like', 'rsx_%')->delete();
        \Illuminate\Support\Facades\Cache::flush();
    }

    private function leave(): void
    {
        $this->forget();
        Session::flush();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
    }

    private function signIn(bool $admin = true, ?array $access = null): void
    {
        Session::flush();
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => $admin]);
        if ($access !== null) {
            Session::put('has_role', true);
            Session::put('role.services', array_map(static fn(array $line) => [
                'service' => DB::table('service')->where('id', $line[0])->value('name'), 'service_id' => $line[0], 'component' => trim($line[1], '/'),
                'verb_mask' => $line[2], 'requestor_mask' => 3, 'filters' => [], 'filter_op' => 'AND',
            ], $access));
        }
    }

    private function sheet(array $ask = []): array
    {
        $system = DB::table('service')->where('name', 'system')->value('name');
        $scope = SheetScope::ofSession(static fn(string $verb, string $of) => (bool)Session::checkServicePermission($verb, $system, $of, Session::getRequestor(), false));

        return json_decode(json_encode(RuleSheet::of($scope, $ask)), true);
    }

    private static function by(array $rows, string $name): array
    {
        return array_column($rows, null, $name);
    }
}
