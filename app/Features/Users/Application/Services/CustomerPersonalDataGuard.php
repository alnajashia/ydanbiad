<?php

namespace App\Features\Users\Application\Services;

use App\Features\Customers\Domain\Entities\CustomerEntity;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Ahmed's rule (2026-12-23, final form 18:06): «العملاء لا
 * يستطيع ان يعدلهم اي احد الا العميل نفسه. ولا يستطيع العميل
 * نفسه تعديل حسابه الا اذا كان قبل تأكيد حسابه من قبل مدير
 * النظام» — ONLY the customer himself edits his personal data,
 * and only BEFORE the system admin confirms his account. Any
 * other actor is refused always (system admin, employee, holder
 * of users.edit/permissions.manage, another customer); after
 * confirmation the data is locked even against the customer
 * himself. Confirmation in code = no longer pending approval
 * (status active, or account_verified_at stamped at activation;
 * see User::isPendingCustomerApproval).
 *
 * Lock scope: name, phone, gender, identity, residence
 * city/district (profile + customers/{id} routes). NOT locked:
 * his own password change (POST /me/password) and his one saved
 * address («المنزل», /customer/addresses) — that stays exactly as
 * before, view/edit, per Ahmed's standing rule. Boundary note:
 * the saved address and the customer row are one source of truth
 * synced both ways, so a saved-address city/district edit mirrors
 * into the customer row; locking that too would break the saved
 * address itself, which Ahmed said must stay.
 * Employees stay editable by whoever holds the matching
 * permission, because the admin employs them.
 *
 * Non-personal actions on a customer stay available through their
 * own separate permissions and are NOT blocked here:
 * activate/suspend (users.activate, including a status-only change
 * sent through the edit form), delete (users.delete), permissions
 * (permissions.manage), a role-only change (permissions.manage)
 * and the protection flag (its own guard). Sending a personal
 * field back UNCHANGED (edit forms echo current values) is not
 * an edit and stays allowed, so a status-only save never trips
 * this guard.
 *
 * Creating a customer account (POST /users with role customer,
 * then POST /customers for the address record) is creation, not
 * editing, and is untouched.
 */
final class CustomerPersonalDataGuard
{
    /**
     * Refuse anyone but the customer himself changing any personal
     * field of a customer account through PUT/PATCH /users/{id}.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function assertOnlyCustomerHimself(?User $actor, User $target, array $validated): void
    {
        if ($actor === null || $target->role !== UserRole::Customer) {
            return;
        }

        if (! self::personalFieldChanged($target, $validated)) {
            return;
        }

        if ((int) $actor->id !== (int) $target->id) {
            abort(403, __('errors.customer_personal_data_owner_only'));
        }

        // The customer himself, after confirmation: locked.
        self::assertNotConfirmed($target);
    }

    /**
     * The customer editing his own profile (PUT/PATCH
     * /customer/profile): personal fields + residence city/district
     * are his alone and only before confirmation. Address text and
     * coordinates stay editable after confirmation, as does
     * echoing unchanged values.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function assertProfileSelfEditAllowed(User $actor, CustomerEntity $customer, array $validated): void
    {
        if ($actor->role !== UserRole::Customer || $actor->isPendingCustomerApproval()) {
            return;
        }

        $residenceChanged = self::recordFieldChanged($customer, $validated, ['city_id', 'district_id']);

        if ($residenceChanged || self::personalFieldChanged($actor, $validated)) {
            abort(403, __('errors.customer_personal_data_locked_after_confirmation'));
        }
    }

    private static function assertNotConfirmed(User $target): void
    {
        if (! $target->isPendingCustomerApproval()) {
            abort(403, __('errors.customer_personal_data_locked_after_confirmation'));
        }
    }

    /**
     * Refuse anyone but the customer himself changing a customer's
     * own record (city, district, residence address, coordinates)
     * through PUT/PATCH /customers/{id} — the alternate door around
     * the users edit guard. The owner himself may edit only before
     * confirmation (residence city/district locked after it).
     *
     * @param  array<string, mixed>  $validated
     */
    public static function assertOnlyCustomerHimselfRecord(?User $actor, CustomerEntity $customer, array $validated): void
    {
        if ($actor === null) {
            return;
        }

        $target = User::query()->find($customer->userId);
        if ($target === null || $target->role !== UserRole::Customer) {
            return;
        }

        // The owner himself after confirmation: residence
        // city/district locked; address text/coordinates stay open.
        if ((int) $actor->id === (int) $customer->userId) {
            if (! $target->isPendingCustomerApproval()
                && self::recordFieldChanged($customer, $validated, ['city_id', 'district_id'])) {
                abort(403, __('errors.customer_personal_data_locked_after_confirmation'));
            }

            return;
        }

        if (self::recordFieldChanged(
            $customer,
            $validated,
            ['city_id', 'district_id', 'current_address', 'latitude', 'longitude'],
        )) {
            abort(403, __('errors.customer_personal_data_owner_only'));
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  list<string>  $fields
     */
    private static function recordFieldChanged(CustomerEntity $customer, array $validated, array $fields): bool
    {
        $current = [
            'city_id' => $customer->cityId,
            'district_id' => $customer->districtId,
            'current_address' => $customer->currentAddress,
            'latitude' => $customer->latitude,
            'longitude' => $customer->longitude,
        ];

        foreach ($fields as $field) {
            if (! array_key_exists($field, $validated)) {
                continue;
            }

            $value = $current[$field];
            $incoming = $validated[$field];
            $changed = match (true) {
                $incoming === null || $value === null => $incoming !== $value
                    && ! ($incoming === null && $value === null),
                is_numeric($incoming) && is_numeric($value) => (float) $incoming !== (float) $value,
                default => trim((string) $incoming) !== trim((string) $value),
            };

            if ($changed) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private static function personalFieldChanged(User $target, array $validated): bool
    {
        // A new password for the customer is a personal-data /
        // account-takeover edit; plaintext can never be compared
        // with the stored hash, so any supplied password counts.
        if (! empty($validated['password'])) {
            return true;
        }

        $comparisons = [
            'full_name' => $target->full_name,
            'gender' => $target->gender?->value,
            'identity_type' => $target->identity_type?->value,
            'identity_number' => $target->identity_number,
        ];

        foreach ($comparisons as $field => $current) {
            if (array_key_exists($field, $validated)
                && $validated[$field] !== null
                && trim((string) $validated[$field]) !== trim((string) $current)) {
                return true;
            }
        }

        if (! empty($validated['phone'])
            && PhoneNumber::normalize((string) $validated['phone']) !== PhoneNumber::normalize((string) $target->phone)) {
            return true;
        }

        foreach (['identity_front_image', 'identity_back_image'] as $field) {
            if (! array_key_exists($field, $validated) || $validated[$field] === null) {
                continue;
            }

            // A replacement upload always changes the photo; a
            // string path only counts when it differs from the
            // stored one (echoing the current path is no edit).
            if ($validated[$field] instanceof UploadedFile
                || (string) $validated[$field] !== (string) $target->{$field}) {
                return true;
            }
        }

        if (array_key_exists('identity_expiry_date', $validated)
            && $validated['identity_expiry_date'] !== null
            && self::dateString($validated['identity_expiry_date']) !== self::dateString($target->identity_expiry_date)) {
            return true;
        }

        if (array_key_exists('account_verified_at', $validated)) {
            $incoming = $validated['account_verified_at'];
            $current = $target->account_verified_at;
            if (($incoming === null) !== ($current === null)
                || ($incoming !== null && $current !== null
                    && self::dateTimeString($incoming) !== self::dateTimeString($current))) {
                return true;
            }
        }

        return false;
    }

    private static function dateString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse((string) $value)->format('Y-m-d');
        } catch (Throwable) {
            return (string) $value;
        }
    }

    private static function dateTimeString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse((string) $value)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return (string) $value;
        }
    }
}
