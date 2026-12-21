<?php

namespace App\Providers;

use App\Features\Audit\Infrastructure\Observers\AuditedModelObserver;
use App\Features\Customers\Infrastructure\Observers\ReferenceDataObserver;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\City;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use App\Features\Customers\Infrastructure\Persistence\Models\Holiday;
use App\Features\Customers\Infrastructure\Persistence\Models\ParcelTypeModel;
use App\Features\Customers\Infrastructure\Persistence\Models\ParcelTypeRequest;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Infrastructure\Persistence\Models\ShippingPrice;
use App\Features\Customers\Infrastructure\Persistence\Models\WarehouseTransfer;
use App\Features\Customers\Infrastructure\Persistence\Models\WorkingDay;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Fleet\Infrastructure\Persistence\Models\Vehicle;
use App\Features\Trips\Infrastructure\Persistence\Models\Trip;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Audit safety net: generic created/updated/deleted rows for every
        // audited model (explicit semantic logs in the use cases take
        // precedence — see AuditedModelObserver).
        Shipment::observe(AuditedModelObserver::class);
        Trip::observe(AuditedModelObserver::class);
        WarehouseTransfer::observe(AuditedModelObserver::class);
        Employee::observe(AuditedModelObserver::class);
        Branch::observe(AuditedModelObserver::class);
        ShippingPrice::observe(AuditedModelObserver::class);
        Holiday::observe(AuditedModelObserver::class);
        WorkingDay::observe(AuditedModelObserver::class);
        ParcelTypeRequest::observe(AuditedModelObserver::class);
        Job::observe(AuditedModelObserver::class);
        User::observe(AuditedModelObserver::class);
        Vehicle::observe(AuditedModelObserver::class);

        // Reference-data freshness: any parcel type / branch / price /
        // city / district change bumps the reference version so the
        // customer app sees it on the next read, not after a cache TTL.
        ParcelTypeModel::observe(ReferenceDataObserver::class);
        Branch::observe(ReferenceDataObserver::class);
        ShippingPrice::observe(ReferenceDataObserver::class);
        City::observe(ReferenceDataObserver::class);
        District::observe(ReferenceDataObserver::class);
    }
}
