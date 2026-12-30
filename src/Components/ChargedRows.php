<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\System\Models\ChargedRow;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the page of a key link shows rows of an API whose rows cost money (ChargedApis). It does not, until an
 * administrator switches it on for that API and says that they know about the cost.
 *
 * Who switched last, and when, is kept with the switch. All times are UTC.
 */
class ChargedRows
{
    const TABLE = 'service_charged_rows';

    /** Type of its entries in the change log. The id is that of the API. */
    const RECORD = 'charged_rows';

    const NOT_ACKNOWLEDGED = 'cost_not_acknowledged';

    /** The migration has run. */
    public static function available(): bool
    {
        return Schema::hasTable(static::TABLE);
    }

    /**
     * @param iterable<object> $services rows of service with id and type
     *
     * @return array<int, bool> the APIs that are charged, and whether their rows are shown
     */
    public static function among(iterable $services): array
    {
        $charged = ChargedApis::among($services);
        $kept = static::kept(array_keys($charged));
        foreach ($charged as $id => $yes) {
            $charged[$id] = isset($kept[$id]) && $kept[$id]->show_rows;
        }

        return $charged;
    }

    /**
     * @param object[] $services rows of service with id, name, label and type
     *
     * @return list<array{service_id: int, service: string, label: string, type: string, charged: bool, show_rows: bool, by: ?string, at: ?string}>
     */
    public static function described(array $services): array
    {
        $charged = ChargedApis::among($services);
        $kept = static::kept(array_map(static fn(object $service) => (int)$service->id, $services));

        return array_values(array_map(static function (object $service) use ($charged, $kept) {
            $id = (int)$service->id;
            $row = $kept[$id] ?? null;

            return [
                'service_id' => $id,
                'service'    => (string)$service->name,
                'label'      => (string)($service->label ?: $service->name),
                'type'       => (string)$service->type,
                'charged'    => isset($charged[$id]),
                'show_rows'  => isset($charged[$id]) && $row && $row->show_rows,
                'by'         => $row?->by_name,
                'at'         => $row ? gmdate('Y-m-d\TH:i:s\Z', static::seconds($row->switched_at)) : null,
            ];
        }, $services));
    }

    /** Switches it. The caller has made sure that the cost is known (see system/charged_rows). */
    public static function set(object $service, bool $show): void
    {
        $id = (int)$service->id;
        if ((static::kept([$id])[$id]->show_rows ?? false) === $show) {
            return;
        }
        DB::table(static::TABLE)->upsert([
            'service_id'  => $id,
            'show_rows'   => $show,
            'by_id'       => Session::getCurrentUserId(),
            'by_name'     => ($name = KeyLinks::me()) === null ? null : mb_substr($name, 0, 120),
            'switched_at' => gmdate('Y-m-d H:i:s', now()->getTimestamp()),
        ], ['service_id'], ['show_rows', 'by_id', 'by_name', 'switched_at']);
        ChangeLog::record(static::RECORD, $id, (string)$service->name, ChangeLog::CHANGED, [
            ['field' => 'show_rows', 'old' => !$show, 'new' => $show],
        ]);
    }

    /**
     * What is stored for these APIs. What is older than the API belongs to a deleted one that had its id.
     *
     * @param int[] $ids
     *
     * @return array<int, ChargedRow>
     */
    protected static function kept(array $ids): array
    {
        if (!$ids || !static::available()) {
            return [];
        }
        $kept = [];
        foreach (array_chunk($ids, 500) as $some) {
            $made = DB::table('service')->whereIn('id', $some)->pluck('created_date', 'id');
            foreach (ChargedRow::whereIn('service_id', $some)->get() as $row) {
                $since = $made[$row->service_id] ?? null;
                // the time of a service is in the time zone of the application
                if (empty($since) || static::seconds($row->switched_at) >= Carbon::parse($since)->getTimestamp()) {
                    $kept[$row->service_id] = $row;
                }
            }
        }

        return $kept;
    }

    /** Some databases return fractions of a second. */
    protected static function seconds($utc): int
    {
        return (int)strtotime(substr((string)$utc, 0, 19) . ' UTC');
    }
}
