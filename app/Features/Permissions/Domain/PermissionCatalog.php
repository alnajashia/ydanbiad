<?php

namespace App\Features\Permissions\Domain;

/**
 * The permission catalog: every staff capability as a code with an
 * Arabic label and a UI group, plus the default grant per role.
 *
 * Defaults replicate the role-middleware access that existed before
 * granular permissions (plus branch managers viewing their own
 * branch's shipments, which their pages need), so enabling this
 * system changes nothing else until an admin sets a per-employee
 * override. The admin default is everything, but an explicit
 * per-user/per-job deny overrides it (see PermissionService).
 */
final class PermissionCatalog
{
    /**
     * @return array<string, array{label: string, group: string}>
     */
    public static function all(): array
    {
        return [
            // Shipments
            'shipments.view' => ['label' => 'عرض شحنات الفرع', 'group' => 'الشحنات'],
            'shipments.create' => ['label' => 'إنشاء شحنة في الفرع', 'group' => 'الشحنات'],
            'shipments.edit' => ['label' => 'تعديل الشحنات', 'group' => 'الشحنات'],
            'shipments.delete' => ['label' => 'حذف الشحنات', 'group' => 'الشحنات'],
            'shipments.cancel' => ['label' => 'إلغاء الشحنات', 'group' => 'الشحنات'],
            'shipments.hold' => ['label' => 'تعليق الشحنات واستئنافها', 'group' => 'الشحنات'],
            'shipments.assign_courier' => ['label' => 'إسناد الشحنات إلى الموصلين', 'group' => 'الشحنات'],
            'shipments.custody' => ['label' => 'استلام الشحنات في الفرع', 'group' => 'الشحنات'],
            'shipments.deliver' => ['label' => 'تأكيد التسليم للمستلم', 'group' => 'الشحنات'],
            // Accounts (customers page + employee/admin accounts) & employees.
            // Labels say «الحسابات» since 2026-12-23: the admin page
            // is «العملاء», but these codes also govern employee and
            // admin accounts, so «العملاء» alone would mislabel them.
            // Codes are unchanged.
            'users.view' => ['label' => 'عرض الحسابات', 'group' => 'الحسابات والموظفون'],
            'users.create' => ['label' => 'إنشاء الحسابات', 'group' => 'الحسابات والموظفون'],
            'users.edit' => ['label' => 'تعديل الحسابات', 'group' => 'الحسابات والموظفون'],
            // Split from users.edit (2026-12-21): activating /
            // suspending an account is its own permission, so an
            // employee may be allowed to edit users without being
            // able to activate or suspend them, and vice versa.
            // The migration backfills users.activate for everyone
            // who held the old combined users.edit, so nobody's
            // access changes until an admin separates them.
            'users.activate' => ['label' => 'تفعيل الحسابات وإيقافها', 'group' => 'الحسابات والموظفون'],
            'users.delete' => ['label' => 'حذف الحسابات', 'group' => 'الحسابات والموظفون'],
            'employees.view' => ['label' => 'عرض الموظفين', 'group' => 'الحسابات والموظفون'],
            'employees.create' => ['label' => 'إنشاء الموظفين', 'group' => 'الحسابات والموظفون'],
            'employees.edit' => ['label' => 'تعديل الموظفين', 'group' => 'الحسابات والموظفون'],
            'employees.delete' => ['label' => 'حذف الموظفين', 'group' => 'الحسابات والموظفون'],
            'jobs.manage' => ['label' => 'إدارة الوظائف', 'group' => 'الحسابات والموظفون'],
            // Locations & pricing
            'branches.view' => ['label' => 'عرض الفروع', 'group' => 'الفروع والمواقع'],
            'branches.manage' => ['label' => 'إدارة الفروع', 'group' => 'الفروع والمواقع'],
            'locations.manage' => ['label' => 'إدارة المدن والمديريات', 'group' => 'الفروع والمواقع'],
            'prices.manage' => ['label' => 'إدارة أسعار الشحن', 'group' => 'الفروع والمواقع'],
            'schedules.manage' => ['label' => 'إدارة مواعيد الفروع والإجازات', 'group' => 'الفروع والمواقع'],
            // Catalogs & fleet
            'parcel_types.manage' => ['label' => 'إدارة أنواع الطرود', 'group' => 'الكتالوجات والأسطول'],
            'vehicle_types.manage' => ['label' => 'إدارة أنواع المركبات', 'group' => 'الكتالوجات والأسطول'],
            'vehicles.manage' => ['label' => 'إدارة المركبات', 'group' => 'الكتالوجات والأسطول'],
            'drivers.view' => ['label' => 'عرض السائقين', 'group' => 'الكتالوجات والأسطول'],
            // Trips & warehouse
            'trips.manage' => ['label' => 'إدارة الرحلات', 'group' => 'الرحلات والمخزن'],
            'trips.transition' => ['label' => 'بدء الرحلات وإلغاؤها', 'group' => 'الرحلات والمخزن'],
            'trips.arrive' => ['label' => 'تأكيد وصول الرحلات', 'group' => 'الرحلات والمخزن'],
            'trips.handover' => ['label' => 'تسليم الرحلة للسائق', 'group' => 'الرحلات والمخزن'],
            'warehouse.manage' => ['label' => 'إدارة تحويلات المخزن', 'group' => 'الرحلات والمخزن'],
            'warehouse.transfer' => ['label' => 'تحويل الشحنات إلى المخزن', 'group' => 'الرحلات والمخزن'],
            // Self-service surfaces
            'employee.self' => ['label' => 'الملف الشخصي للموظف', 'group' => 'الخدمة الذاتية'],
            'courier.self' => ['label' => 'مهام الموصل', 'group' => 'الخدمة الذاتية'],
            'driver.self' => ['label' => 'رحلات السائق ومركبته', 'group' => 'الخدمة الذاتية'],
            // Oversight
            'reports.view' => ['label' => 'عرض التقارير ولوحة المعلومات', 'group' => 'الإشراف'],
            'activity_logs.view' => ['label' => 'عرض سجل النشاط', 'group' => 'الإشراف'],
            // إدارة الصلاحيات: view/edit role defaults and per-employee
            // / per-job overrides. Granted to NO role by default — the
            // admin grants it to a specific employee (or withholds it,
            // including from another admin, who is then blocked like
            // anyone else). See PermissionController for the
            // anti-escalation guards.
            'permissions.manage' => ['label' => 'إدارة الصلاحيات', 'group' => 'الإشراف'],
            // إدارة الإعدادات: the settings surfaces, including the
            // SMS gateway admin controls (role:admin + this code).
            'settings.manage' => ['label' => 'إدارة الإعدادات', 'group' => 'الإشراف'],
        ];
    }

    /**
     * Default grants per role — the access the old role middleware
     * gave each role, plus shipments.view for branch managers (own
     * branch only, enforced by the shipment handlers). Admin is not
     * listed: the admin default is everything minus explicit denies.
     *
     * @return array<string, list<string>>
     */
    public static function roleDefaults(): array
    {
        return [
            'branch_manager' => [
                'employees.view', 'employees.create', 'employees.edit',
                'schedules.manage',
                'trips.manage', 'trips.transition', 'trips.arrive',
                // Own-branch shipment lists (branch shipments page,
                // courier assignment, trip shipment assignment) —
                // handlers scope visibility to the manager's branch.
                'shipments.view', 'shipments.assign_courier',
                'shipments.edit', 'shipments.delete',
            ],
            'employee' => [
                'employee.self',
                'shipments.view', 'shipments.create', 'shipments.edit',
                'shipments.delete', 'shipments.custody',
                'shipments.deliver', 'shipments.assign_courier',
                'warehouse.transfer',
                'trips.manage', 'trips.transition', 'trips.arrive', 'trips.handover',
            ],
            'warehouse_keeper' => [
                'warehouse.manage', 'trips.arrive', 'trips.handover',
            ],
            'courier' => [
                'courier.self', 'shipments.deliver',
            ],
            'driver' => [
                'driver.self', 'trips.transition', 'trips.arrive',
            ],
            'customer' => [],
        ];
    }

    public static function exists(string $code): bool
    {
        return isset(self::all()[$code]);
    }
}
