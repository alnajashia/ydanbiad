<?php

namespace App\Features\Customers\Infrastructure\Observers;

use App\Features\Customers\Application\Services\ReferenceDataVersion;
use Illuminate\Database\Eloquent\Model;

/**
 * Any change to reference data the customer app shows — parcel types
 * (including an admin approving a custom type, which creates the
 * catalog row), branches, shipping prices, cities/districts (their
 * delivery_price included) — bumps the reference version, so the
 * next reference read is fresh instead of serving the old cached
 * list for up to 10 minutes. Registered in AppServiceProvider.
 */
class ReferenceDataObserver
{
    public function created(Model $model): void
    {
        ReferenceDataVersion::bump();
    }

    public function updated(Model $model): void
    {
        ReferenceDataVersion::bump();
    }

    public function deleted(Model $model): void
    {
        ReferenceDataVersion::bump();
    }
}
