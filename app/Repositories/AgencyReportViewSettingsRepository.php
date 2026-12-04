<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

class AgencyReportViewSettingsRepository
{
    private const TABLE = 'agency_report_view_settings';

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $agencyId): ?array
    {
        $settings = DB::table(self::TABLE)
            ->where('agency_id', $agencyId)
            ->value('settings');

        if (! filled($settings)) {
            return null;
        }

        $decoded = is_string($settings) ? json_decode($settings, true) : $settings;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function save(int $agencyId, array $settings): void
    {
        $payload = [
            'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ];

        $exists = DB::table(self::TABLE)->where('agency_id', $agencyId)->exists();

        if ($exists) {
            DB::table(self::TABLE)->where('agency_id', $agencyId)->update($payload);

            return;
        }

        DB::table(self::TABLE)->insert([
            'agency_id' => $agencyId,
            ...$payload,
            'created_at' => now(),
        ]);
    }

    /**
     * Атомарное частичное обновление JSON-настроек агентства.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutator
     */
    public function updateAtomically(int $agencyId, callable $mutator): void
    {
        DB::transaction(function () use ($agencyId, $mutator): void {
            $now = now();
            DB::table(self::TABLE)->insertOrIgnore([
                'agency_id' => $agencyId,
                'settings' => '{}',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $raw = DB::table(self::TABLE)
                ->where('agency_id', $agencyId)
                ->lockForUpdate()
                ->value('settings');

            $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
            $current = is_array($decoded) ? $decoded : [];
            $updated = $mutator($current);

            DB::table(self::TABLE)
                ->where('agency_id', $agencyId)
                ->update([
                    'settings' => json_encode($updated, JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
        });
    }
}
