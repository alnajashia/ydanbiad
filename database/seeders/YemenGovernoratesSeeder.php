<?php

namespace Database\Seeders;

use App\Features\Customers\Application\Services\ReferenceDataVersion;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use Illuminate\Database\Seeder;

/**
 * Seeds the 22 Yemeni governorates (21 governorates + Amanat Al Asimah)
 * as cities, with Arabic name, English display name, and a stable
 * machine-readable `code` (lowercase snake_case, no spaces) used by
 * `if` checks in the apps. Idempotent — safe to run on every seed;
 * matches existing rows by Arabic name and backfills their code.
 */
class YemenGovernoratesSeeder extends Seeder
{
    /**
     * @var array<int, array{ar: string, en: string, code: string}>
     */
    public const GOVERNORATES = [
        ['ar' => 'أبين', 'en' => 'Abyan', 'code' => 'abyan'],
        ['ar' => 'أمانة العاصمة', 'en' => 'Amanat Al Asimah', 'code' => 'amanat_al_asimah'],
        ['ar' => 'إب', 'en' => 'Ibb', 'code' => 'ibb'],
        ['ar' => 'البيضاء', 'en' => 'Al Bayda', 'code' => 'al_bayda'],
        ['ar' => 'تعز', 'en' => 'Taiz', 'code' => 'taiz'],
        ['ar' => 'الجوف', 'en' => 'Al Jawf', 'code' => 'al_jawf'],
        ['ar' => 'الحديدة', 'en' => 'Al Hudaydah', 'code' => 'al_hudaydah'],
        ['ar' => 'حضرموت', 'en' => 'Hadramawt', 'code' => 'hadramawt'],
        ['ar' => 'حجة', 'en' => 'Hajjah', 'code' => 'hajjah'],
        ['ar' => 'ذمار', 'en' => 'Dhamar', 'code' => 'dhamar'],
        ['ar' => 'ريمة', 'en' => 'Raymah', 'code' => 'raymah'],
        ['ar' => 'سقطرى', 'en' => 'Socotra', 'code' => 'socotra'],
        ['ar' => 'شبوة', 'en' => 'Shabwah', 'code' => 'shabwah'],
        ['ar' => 'صعدة', 'en' => 'Saada', 'code' => 'saada'],
        ['ar' => 'صنعاء', 'en' => "Sana'a", 'code' => 'sanaa'],
        ['ar' => 'الضالع', 'en' => "Al Dhale'e", 'code' => 'al_dhalee'],
        ['ar' => 'عدن', 'en' => 'Aden', 'code' => 'aden'],
        ['ar' => 'عمران', 'en' => 'Amran', 'code' => 'amran'],
        ['ar' => 'لحج', 'en' => 'Lahij', 'code' => 'lahij'],
        ['ar' => 'مأرب', 'en' => 'Marib', 'code' => 'marib'],
        ['ar' => 'المحويت', 'en' => 'Al Mahwit', 'code' => 'al_mahwit'],
        ['ar' => 'المهرة', 'en' => 'Al Mahrah', 'code' => 'al_mahrah'],
    ];

    public function run(): void
    {
        $now = now();
        $rows = array_map(fn (array $g): array => [
            'name_ar' => $g['ar'],
            'name_en' => $g['en'],
            'code' => $g['code'],
            'created_at' => $now,
            'updated_at' => $now,
        ], self::GOVERNORATES);

        City::query()->upsert($rows, ['name_ar'], ['name_en', 'code', 'updated_at']);

        // upsert fires no model events — bump the reference version.
        ReferenceDataVersion::bump();
    }
}
