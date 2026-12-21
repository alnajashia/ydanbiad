<?php

namespace Database\Seeders;

use App\Features\Customers\Application\Services\ReferenceDataVersion;
use App\Features\Customers\Infrastructure\Persistence\Models\ParcelTypeModel;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class ParcelTypesSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the standard parcel-type catalog (the same list the
     * customer app shows as tiles). Idempotent: types are matched
     * by their stable `code`, so re-running only adds missing rows.
     * The app fetches these from GET /api/customer/reference/parcel-types;
     * no type is hard-coded in the app anymore.
     */
    public function run(): void
    {
        $parcelTypes = [
            ['code' => 'documents', 'name_ar' => 'مستندات', 'name_en' => 'Documents'],
            ['code' => 'parcel', 'name_ar' => 'طرد', 'name_en' => 'Parcel'],
            ['code' => 'electronics', 'name_ar' => 'إلكترونيات', 'name_en' => 'Electronics'],
            ['code' => 'clothes', 'name_ar' => 'ملابس', 'name_en' => 'Clothes'],
            ['code' => 'food', 'name_ar' => 'مواد غذائية', 'name_en' => 'Food'],
            ['code' => 'medicine', 'name_ar' => 'أدوية', 'name_en' => 'Medicine'],
            ['code' => 'books', 'name_ar' => 'كتب', 'name_en' => 'Books'],
            ['code' => 'cosmetics', 'name_ar' => 'مستحضرات تجميل', 'name_en' => 'Cosmetics'],
            ['code' => 'toys', 'name_ar' => 'ألعاب', 'name_en' => 'Toys'],
            ['code' => 'furniture', 'name_ar' => 'أثاث', 'name_en' => 'Furniture'],
            ['code' => 'other', 'name_ar' => 'أخرى', 'name_en' => 'Other'],
        ];

        foreach ($parcelTypes as $type) {
            ParcelTypeModel::query()->updateOrCreate(['code' => $type['code']], $type);
        }

        // WithoutModelEvents above skips the observer — bump manually
        // so seeded types appear in the app immediately.
        ReferenceDataVersion::bump();
    }
}
