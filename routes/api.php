<?php

use App\Features\Audit\Presentation\Http\Controllers\ActivityLogController;
use App\Features\Customers\Presentation\Http\Controllers\AdminParcelTypeController;
use App\Features\Customers\Presentation\Http\Controllers\AdminParcelTypeRequestController;
use App\Features\Customers\Presentation\Http\Controllers\AdminShipmentController;
use App\Features\Customers\Presentation\Http\Controllers\BranchPickupTrackingController;
use App\Features\Customers\Presentation\Http\Controllers\CourierTaskController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerAddressController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerDashboardController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerHomeDeliveryController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerNotificationController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerOtpController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerParcelTypeRequestController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerProfileController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerReferenceController;
use App\Features\Customers\Presentation\Http\Controllers\CustomerShipmentController;
use App\Features\Customers\Presentation\Http\Controllers\EmployeeShipmentController;
use App\Features\Customers\Presentation\Http\Controllers\NotificationController;
use App\Features\Customers\Presentation\Http\Controllers\PickupQueueController;
use App\Features\Customers\Presentation\Http\Controllers\RecipientController;
use App\Features\Customers\Presentation\Http\Controllers\ShipmentCourierAssignmentController;
use App\Features\Customers\Presentation\Http\Controllers\ShipmentCustodyController;
use App\Features\Customers\Presentation\Http\Controllers\WarehouseTransferController;
use App\Features\Employees\Presentation\Http\Controllers\BranchManagerEmployeeController;
use App\Features\Employees\Presentation\Http\Controllers\BranchManagerRosterController;
use App\Features\Employees\Presentation\Http\Controllers\EmployeeController;
use App\Features\Employees\Presentation\Http\Controllers\EmployeeProfileController;
use App\Features\Employees\Presentation\Http\Controllers\JobController;
use App\Features\Fleet\Presentation\Http\Controllers\DriverController;
use App\Features\Fleet\Presentation\Http\Controllers\DriverVehicleController;
use App\Features\Fleet\Presentation\Http\Controllers\VehicleController;
use App\Features\Fleet\Presentation\Http\Controllers\VehicleTypeController;
use App\Features\Locations\Presentation\Http\Controllers\AvailableDatesController;
use App\Features\Locations\Presentation\Http\Controllers\BranchController;
use App\Features\Locations\Presentation\Http\Controllers\BranchProfileController;
use App\Features\Locations\Presentation\Http\Controllers\CityController;
use App\Features\Locations\Presentation\Http\Controllers\DistrictController;
use App\Features\Locations\Presentation\Http\Controllers\HolidayController;
use App\Features\Locations\Presentation\Http\Controllers\ShippingPriceController;
use App\Features\Locations\Presentation\Http\Controllers\WorkingDayController;
use App\Features\Permissions\Presentation\Http\Controllers\PermissionController;
use App\Features\Reports\Presentation\Http\Controllers\AdminDashboardController;
use App\Features\Reports\Presentation\Http\Controllers\AdminReportController;
use App\Features\SmsGateway\Presentation\Http\Controllers\AdminSmsGatewayController;
use App\Features\SmsGateway\Presentation\Http\Controllers\SmsGatewayController;
use App\Features\SmsGateway\Presentation\Http\Middleware\VerifySmsGatewayKey;
use App\Features\Trips\Presentation\Http\Controllers\DriverTripController;
use App\Features\Trips\Presentation\Http\Controllers\KeeperTripController;
use App\Features\Trips\Presentation\Http\Controllers\TripController;
use App\Features\Users\Infrastructure\Persistence\Mappers\UserMapper;
use App\Features\Users\Presentation\Http\Controllers\AuthController;
use App\Features\Users\Presentation\Http\Controllers\DirectUploadController;
use App\Features\Users\Presentation\Http\Controllers\PasswordController;
use App\Features\Users\Presentation\Http\Controllers\PhoneVerificationController;
use App\Features\Users\Presentation\Http\Controllers\UserController;
use App\Features\Users\Presentation\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Public auth endpoints (Sanctum + rotating refresh tokens)
// Creation endpoints carry the `idempotent` double-submit guard:
// a repeated submit with the same Idempotency-Key replays the first
// response instead of creating a duplicate. Clients send one key
// (UUID) per form submission and reuse it only when retrying that
// submission; without a key, behaviour is unchanged, so legitimate
// identical repeats (e.g. a second identical shipment) still work.
// See App\Http\Middleware\EnsureIdempotency.
// Auth endpoints are rate-limited inside the controllers/use cases,
// AFTER validation and keyed by phone number + action
// (AuthRateLimiter / RegistrationRateLimiter): a per-IP route
// throttle made everyone on a shared network (carrier NAT / Wi-Fi)
// share one bucket and counted typos. One phone is blocked for a
// fixed duration, told exactly in the 429; nobody else is affected.
// The single /login serves customer, courier, driver and staff.
Route::post('/register', [AuthController::class, 'register'])->middleware('idempotent');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/auth/refresh', [AuthController::class, 'refresh']);

// Pre-registration phone verification: request a code, verify it, then
// register with the returned token. Codes are stored only — nothing here
// sends an SMS.
Route::post('/auth/forgot-password', [PasswordController::class, 'forgot']);
Route::post('/auth/reset-password', [PasswordController::class, 'reset']);
Route::post('/auth/phone/send-code', [PhoneVerificationController::class, 'sendCode']);
Route::post('/auth/phone/verify', [PhoneVerificationController::class, 'verifyCode']);

// Self-hosted Android SMS Gateway ("يد بيد SMS Sender") — protected by X-SMS-GATEWAY-KEY
Route::prefix('sms-gateway')
    ->middleware(VerifySmsGatewayKey::class)
    ->group(function () {
        // First-open device-account login; limited per username in
        // the controller, so device polling can never lock it out.
        Route::post('/devices/login', [SmsGatewayController::class, 'login']);
        // Machine polling endpoints keep a wide per-IP ceiling.
        Route::middleware('throttle:60,1')->group(function () {
            Route::post('/devices/register', [SmsGatewayController::class, 'register']);
            Route::get('/config', [SmsGatewayController::class, 'config']);
            Route::get('/pending', [SmsGatewayController::class, 'pending']);
            Route::post('/{id}/report', [SmsGatewayController::class, 'report'])->whereNumber('id');
        });
    });

// Direct-to-Cloudflare-R2 presigned PUT upload (pre-registration; requires verified phone token)
Route::post('/uploads/presign-registration', [DirectUploadController::class, 'presignRegistration']); // per-phone limit in controller

// Public reference data for registration & guest browsing (cities, branches, prices, parcel types)
Route::prefix('customer/reference')->group(function () {
    // Cheap freshness probe + ETag/X-Reference-Version on every list:
    // a mutation bumps the version, so approved types/branches/prices
    // appear on the next read without heavy polling.
    Route::get('/version', [CustomerReferenceController::class, 'version']);
    Route::get('/cities', [CustomerReferenceController::class, 'cities']);
    Route::get('/branches', [CustomerReferenceController::class, 'branches']);
    Route::get('/prices', [CustomerReferenceController::class, 'prices']);
    Route::get('/parcel-types', [CustomerReferenceController::class, 'parcelTypes']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/logout-all', [AuthController::class, 'logoutEverywhere']);

    Route::middleware('account.active')->group(function () {
        Route::get('/user', function (Request $request) {
            return new UserResource(UserMapper::toEntity($request->user()->load('customer')));
        });
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/me/permissions', [PermissionController::class, 'mine']);
        Route::post('/me/password', [PasswordController::class, 'change']); // per-phone limit in controller
        // Direct-to-Cloudflare-R2 presigned PUT upload for authenticated staff/users
        Route::post('/uploads/presign', [DirectUploadController::class, 'presignAuthenticated'])->middleware('throttle:20,1');

        // Admin SMS Gateway controls (SIM 1/2 selection, lock override, logs, test SMS).
        // إدارة الإعدادات (settings.manage) is required on top of the
        // admin role: an admin explicitly denied settings.manage is
        // blocked from every SMS endpoint, like any other user.
        Route::prefix('admin/sms-gateway')->middleware(['role:admin', 'permission:settings.manage'])->group(function () {
            Route::get('/settings', [AdminSmsGatewayController::class, 'settings']);
            Route::get('/live', [AdminSmsGatewayController::class, 'live']);
            Route::patch('/settings', [AdminSmsGatewayController::class, 'updateSettings']);
            Route::get('/messages', [AdminSmsGatewayController::class, 'messages']);
            Route::post('/test', [AdminSmsGatewayController::class, 'sendTest'])->middleware('throttle:10,1');
            Route::post('/messages/{id}/retry', [AdminSmsGatewayController::class, 'retry'])->whereNumber('id');
            // Multi-device management: each sender phone separately
            Route::get('/devices', [AdminSmsGatewayController::class, 'devices']);
            Route::post('/devices', [AdminSmsGatewayController::class, 'storeDevice']);
            Route::put('/devices/{id}', [AdminSmsGatewayController::class, 'updateDevice'])->whereNumber('id');
            Route::patch('/devices/{id}', [AdminSmsGatewayController::class, 'updateDevice'])->whereNumber('id');
            Route::delete('/devices/{id}', [AdminSmsGatewayController::class, 'destroyDevice'])->whereNumber('id');
            Route::post('/devices/{id}/test', [AdminSmsGatewayController::class, 'sendDeviceTest'])->whereNumber('id')->middleware('throttle:10,1');
            Route::post('/devices/{id}/approve', [AdminSmsGatewayController::class, 'approveDevice'])->whereNumber('id');
            Route::post('/devices/{id}/revoke', [AdminSmsGatewayController::class, 'revokeDevice'])->whereNumber('id');
        });

        // Admin user management
        Route::group([], function () {
            Route::apiResource('users', UserController::class)->only(['index', 'show'])->middleware('permission:users.view');
            Route::apiResource('users', UserController::class)->only(['store'])->middleware(['permission:users.create', 'idempotent']);
            Route::apiResource('users', UserController::class)->only(['update'])->middleware('permission:users.edit');
            Route::apiResource('users', UserController::class)->only(['destroy'])->middleware('permission:users.delete');
            // Activation/suspension is its own permission, split from
            // users.edit: editing a user no longer implies being able
            // to activate or suspend him, and vice versa.
            Route::patch('/users/{user}/activate', [UserController::class, 'activate'])->middleware('permission:users.activate');
            Route::patch('/users/{user}/suspend', [UserController::class, 'suspend'])->middleware('permission:users.activate');
            // Account protection flag: no permission middleware — the
            // guards inside decide (system admin with an explicit
            // permissions.manage grant only; off = the owner himself,
            // still holding that grant).
            Route::patch('/users/{user}/protection', [UserController::class, 'protection']);

            // Admin job-title management (jobs table backing employee profiles)
            Route::apiResource('jobs', JobController::class)->middleware(['permission:jobs.manage', 'idempotent']);

            // Admin parcel-type catalog + customer requests for new types
            Route::get('/admin/parcel-types', [AdminParcelTypeController::class, 'index'])->middleware('permission:parcel_types.manage');
            Route::post('/admin/parcel-types', [AdminParcelTypeController::class, 'store'])->middleware(['permission:parcel_types.manage', 'idempotent']);
            Route::put('/admin/parcel-types/{parcelType}', [AdminParcelTypeController::class, 'update'])->middleware('permission:parcel_types.manage');
            Route::patch('/admin/parcel-types/{parcelType}', [AdminParcelTypeController::class, 'update'])->middleware('permission:parcel_types.manage');
            Route::delete('/admin/parcel-types/{parcelType}', [AdminParcelTypeController::class, 'destroy'])->middleware('permission:parcel_types.manage');
            Route::get('/admin/parcel-types/requests', [AdminParcelTypeRequestController::class, 'index'])->middleware('permission:parcel_types.manage');
            Route::post('/admin/parcel-types/requests/{request}/approve', [AdminParcelTypeRequestController::class, 'approve'])->middleware('permission:parcel_types.manage');
            Route::post('/admin/parcel-types/requests/{request}/reject', [AdminParcelTypeRequestController::class, 'reject'])->middleware('permission:parcel_types.manage');

            // Admin locations & pricing management (branches, cities, districts, shipping prices)
            Route::apiResource('branches', BranchController::class)->only(['index', 'show'])->middleware('permission:branches.view');
            Route::apiResource('branches', BranchController::class)->only(['store', 'update', 'destroy'])->middleware(['permission:branches.manage', 'idempotent']);
            // Per-branch shipment permission matrix for branch staff
            // (view/create/edit/delete x all|branch|warehouse|district|city).
            Route::patch('/admin/branches/{branch}/shipment-permissions', [BranchController::class, 'updateShipmentPermissions'])->middleware('permission:branches.manage');
            Route::apiResource('cities', CityController::class)->middleware(['permission:locations.manage', 'idempotent']);
            Route::apiResource('districts', DistrictController::class)->middleware(['permission:locations.manage', 'idempotent']);
            Route::apiResource('prices', ShippingPriceController::class)->middleware(['permission:prices.manage', 'idempotent']);

            // Admin fleet management (vehicles + driver list)
            Route::apiResource('vehicles', VehicleController::class)->middleware(['permission:vehicles.manage', 'idempotent']);
            Route::get('/admin/vehicle-types', [VehicleTypeController::class, 'index'])->middleware('permission:vehicle_types.manage');
            Route::post('/admin/vehicle-types', [VehicleTypeController::class, 'store'])->middleware(['permission:vehicle_types.manage', 'idempotent']);
            Route::delete('/admin/vehicle-types/{vehicleType}', [VehicleTypeController::class, 'destroy'])->middleware('permission:vehicle_types.manage');
            Route::get('/drivers', [DriverController::class, 'index'])->middleware('permission:drivers.view');

            // Admin analytics (dashboard KPIs + reports)
            Route::get('/admin/dashboard', AdminDashboardController::class)->middleware('permission:reports.view');
            Route::get('/admin/reports/branches', [AdminReportController::class, 'branches'])->middleware('permission:reports.view');
            Route::get('/admin/reports/shipments', [AdminReportController::class, 'shipments'])->middleware('permission:reports.view');
            Route::get('/admin/reports/revenue', [AdminReportController::class, 'revenue'])->middleware('permission:reports.view');

            // Admin activity log: every operation in the system
            Route::get('/admin/activity-logs', [ActivityLogController::class, 'index'])->middleware('permission:activity_logs.view');

            // Granular permissions: catalog + role defaults + per-employee
            // and per-job overrides. إدارة الصلاحيات (permissions.manage):
            // admin, or an employee the admin granted it to — nobody else.
            Route::get('/admin/permissions', [PermissionController::class, 'index'])->middleware('permission:permissions.manage');
            Route::get('/admin/users/{user}/permissions', [PermissionController::class, 'showForUser'])->middleware('permission:permissions.manage');
            Route::put('/admin/users/{user}/permissions', [PermissionController::class, 'updateForUser'])->middleware('permission:permissions.manage');
            Route::get('/admin/jobs/{job}/permissions', [PermissionController::class, 'showForJob'])->middleware('permission:permissions.manage');
            Route::put('/admin/jobs/{job}/permissions', [PermissionController::class, 'updateForJob'])->middleware('permission:permissions.manage');
            Route::get('/admin/roles/{role}/permissions', [PermissionController::class, 'showForRole'])->middleware('permission:permissions.manage');
            Route::put('/admin/roles/{role}/permissions', [PermissionController::class, 'updateForRole'])->middleware('permission:permissions.manage');

            // Admin shipment status actions (cancel / hold / resume)
            Route::post('/admin/shipments/{shipment}/cancel', [AdminShipmentController::class, 'cancel'])->middleware('permission:shipments.cancel');
            Route::post('/admin/shipments/{shipment}/uncancel', [AdminShipmentController::class, 'uncancel'])->middleware('permission:shipments.cancel');
            Route::post('/admin/shipments/{shipment}/hold', [AdminShipmentController::class, 'hold'])->middleware('permission:shipments.hold');
            Route::post('/admin/shipments/{shipment}/resume', [AdminShipmentController::class, 'resume'])->middleware('permission:shipments.hold');
        });

        // Employee management (profiles linked 1:1 to employee users):
        // admins manage any branch; branch managers manage the employees
        // of their own branch (list/show/create/update). Deletion stays
        // admin-only.
        Route::group([], function () {
            Route::apiResource('employees', EmployeeController::class)->only(['index', 'show'])->middleware('permission:employees.view');
            Route::apiResource('employees', EmployeeController::class)->only(['store'])->middleware(['permission:employees.create', 'idempotent']);
            Route::apiResource('employees', EmployeeController::class)->only(['update'])->middleware('permission:employees.edit');
        });
        Route::group([], function () {
            Route::delete('/employees/{employee}', [EmployeeController::class, 'destroy'])->middleware('permission:employees.delete');
        });

        // Branch-manager one-step employee creation (account + profile
        // in the manager's own branch; role derived from the job) and
        // the job catalog for its dropdown — no raw IDs in the form.
        // The courier/driver rosters serve the same rule for the
        // assignment dropdowns and the trip form: pick by name, never
        // type a courier, driver, or vehicle ID.
        Route::group([], function () {
            Route::post('/branch-manager/employees', [BranchManagerEmployeeController::class, 'store'])->middleware(['permission:employees.create', 'idempotent']);
            Route::get('/branch-manager/available-users', [BranchManagerEmployeeController::class, 'availableUsers'])->middleware('permission:employees.create');
            Route::post('/branch-manager/employees/existing', [BranchManagerEmployeeController::class, 'storeExisting'])->middleware(['permission:employees.create', 'idempotent']);
            Route::post('/admin/employees/with-account', [EmployeeController::class, 'storeWithAccount'])->middleware(['permission:employees.create', 'idempotent']);
            Route::get('/branch-manager/branch-profile', [BranchProfileController::class, 'show']);
            Route::get('/employee/branch-profile', [BranchProfileController::class, 'show']);
            Route::get('/branch-manager/jobs', [BranchManagerEmployeeController::class, 'jobs'])->middleware('permission:employees.create');
            Route::get('/branch-manager/couriers', [BranchManagerRosterController::class, 'couriers'])->middleware('permission:shipments.assign_courier');
            Route::get('/branch-manager/drivers', [BranchManagerRosterController::class, 'drivers'])->middleware('permission:trips.manage');
        });

        // Pickup-scheduling dates for a branch (holidays + closed days
        // excluded; any authenticated active user)
        Route::get('/branches/{branch}/available-dates', [AvailableDatesController::class, 'show']);

        // Branch schedules (holidays + working days): admins manage any
        // branch, branch managers only their own branch
        Route::group([], function () {
            Route::apiResource('holidays', HolidayController::class)->only(['index', 'store', 'destroy'])->middleware(['permission:schedules.manage', 'idempotent']);
            Route::get('/working-days', [WorkingDayController::class, 'index'])->middleware('permission:schedules.manage');
            Route::post('/working-days', [WorkingDayController::class, 'store'])->middleware(['permission:schedules.manage', 'idempotent']);
        });

        // Shared notifications (every authenticated active user — staff
        // included; the store is keyed by user_id)
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead']);

        // Trips management (admin + branch employees + branch managers of
        // their own branch; fine-grained branch authorization lives in the
        // trip use cases)
        Route::group([], function () {
            Route::apiResource('trips', TripController::class)->middleware(['permission:trips.manage', 'idempotent']);
            Route::post('/trips/{trip}/shipments', [TripController::class, 'assignShipment'])->middleware(['permission:trips.manage', 'idempotent']);
            Route::delete('/trips/{trip}/shipments/{shipment}', [TripController::class, 'unassignShipment'])->middleware('permission:trips.manage');
        });

        // Trip lifecycle transitions (branch employees and branch managers,
        // the assigned driver, and — for cancellation — admins; enforced
        // per action in use cases)
        Route::group([], function () {
            Route::post('/trips/{trip}/depart', [TripController::class, 'depart'])->middleware('permission:trips.transition');
            Route::post('/trips/{trip}/cancel', [TripController::class, 'cancel'])->middleware('permission:trips.transition');
        });

        // Destination receipt: arrival IS the destination-branch receipt,
        // and the warehouse keeper of the destination branch is a receipt
        // party alongside the driver and the branch staff.
        Route::group([], function () {
            Route::post('/trips/{trip}/arrive', [TripController::class, 'arrive'])->middleware(['permission:trips.arrive', 'throttle:10,1']);
        });

        // Source-branch handover to the driver: a branch employee or a
        // warehouse keeper of the source branch verifies the trip OTP.
        Route::group([], function () {
            Route::post('/trips/{trip}/verify-driver-handover', [TripController::class, 'verifyDriverHandover'])->middleware(['permission:trips.handover', 'throttle:10,1']);
        });

        // Driver self vehicle(s) + own trips
        Route::group([], function () {
            Route::get('/driver/vehicle', [DriverVehicleController::class, 'show'])->middleware('permission:driver.self');
            Route::get('/driver/trips', [DriverTripController::class, 'index'])->middleware('permission:driver.self');
            Route::get('/driver/trips/{trip}', [DriverTripController::class, 'show'])->middleware('permission:driver.self');
        });

        // Employee self profile + branch shipment operations (search,
        // detail, warehouse transfer, in-branch creation) — everything is
        // scoped to the employee's own branch inside the handlers
        Route::group([], function () {
            Route::get('/employee/profile', [EmployeeProfileController::class, 'show'])->middleware('permission:employee.self');
            Route::get('/employee/shipments/search', [EmployeeShipmentController::class, 'search'])->middleware('permission:shipments.view');
            Route::get('/employee/shipments/{shipment}', [EmployeeShipmentController::class, 'show'])->middleware('permission:shipments.view');
            // Bulk first: the single-transfer route would otherwise shadow
            // it (Laravel matches routes in registration order).
            Route::post('/employee/shipments/transfer-to-warehouse', [EmployeeShipmentController::class, 'bulkTransferToWarehouse'])->middleware('permission:warehouse.transfer');
            Route::post('/employee/shipments/{shipment}/transfer-to-warehouse', [EmployeeShipmentController::class, 'transferToWarehouse'])->middleware('permission:warehouse.transfer');
            Route::post('/employee/shipments', [EmployeeShipmentController::class, 'store'])->middleware(['permission:shipments.create', 'idempotent']);
            Route::patch('/employee/shipments/{shipment}', [EmployeeShipmentController::class, 'update'])->middleware('permission:shipments.edit');
            Route::delete('/employee/shipments/{shipment}', [EmployeeShipmentController::class, 'destroy'])->middleware('permission:shipments.delete');
        });

        // Warehouse keeper: pending transfers at their own branch + confirm,
        // plus the trips touching their branch (source handover + receipt)
        Route::group([], function () {
            Route::get('/warehouse/transfers', [WarehouseTransferController::class, 'index'])->middleware('permission:warehouse.manage');
            Route::post('/warehouse/transfers/{transfer}/confirm', [WarehouseTransferController::class, 'confirm'])->middleware('permission:warehouse.manage');
            Route::get('/warehouse/trips', [KeeperTripController::class, 'index'])->middleware('permission:warehouse.manage');
            Route::get('/warehouse/trips/{trip}', [KeeperTripController::class, 'show'])->middleware('permission:warehouse.manage');
        });

        // Shipment custody handovers (branch employee receives at branch / final delivery)
        Route::group([], function () {
            Route::post('/shipments/{shipment}/verify-branch-handover', [ShipmentCustodyController::class, 'verifyBranchHandover'])->middleware(['permission:shipments.custody', 'throttle:10,1']);
            // Actual weight entry at the branch (price calculated from
            // it); weighing never assigns the sender branch.
            Route::post('/shipments/{shipment}/actual-weight', [ShipmentCustodyController::class, 'recordActualWeight'])->middleware('permission:shipments.custody');
        });
        Route::group([], function () {
            Route::post('/shipments/{shipment}/verify-delivery', [ShipmentCustodyController::class, 'verifyDelivery'])->middleware(['permission:shipments.deliver', 'throttle:10,1']);
        });

        // Courier assignment (admin, or an employee / branch manager of
        // the branch that organizes the pickup / the delivery)
        Route::group([], function () {
            Route::get('/branch/pickup-queue', [PickupQueueController::class, 'index'])->middleware('permission:shipments.assign_courier');
            Route::get('/branch-manager/pickup-tracking', [BranchPickupTrackingController::class, 'index'])->middleware('permission:shipments.assign_courier');
            Route::post('/shipments/{shipment}/assign-pickup-courier', [ShipmentCourierAssignmentController::class, 'assignPickupCourier'])->middleware('permission:shipments.assign_courier');
            Route::post('/shipments/{shipment}/assign-delivery-courier', [ShipmentCourierAssignmentController::class, 'assignDeliveryCourier'])->middleware('permission:shipments.assign_courier');
        });

        // Courier self tasks (pickup from the sender, delivery to the recipient)
        Route::group([], function () {
            Route::get('/courier/tasks', [CourierTaskController::class, 'index'])->middleware('permission:courier.self');
            Route::get('/courier/tasks/{shipment}', [CourierTaskController::class, 'show'])->middleware('permission:courier.self');
            Route::post('/courier/tasks/{shipment}/price-preview', [CourierTaskController::class, 'pricePreview'])->middleware('permission:courier.self');
            Route::post('/courier/tasks/{shipment}/verify-pickup', [CourierTaskController::class, 'verifyPickup'])->middleware('permission:courier.self');
            Route::post('/courier/tasks/{shipment}/start-delivery', [CourierTaskController::class, 'startDelivery'])->middleware('permission:courier.self');
        });

        // Customer resource CRUD (admin / owner-scoped)
        Route::apiResource('customers', CustomerController::class)->middleware('idempotent');

        // Customer mobile app feature endpoints
        Route::prefix('customer')->group(function () {
            // Recipient lookup + parcel-type requests (customers only)
            Route::middleware('role:customer')->group(function () {
                Route::get('/recipients/search', [RecipientController::class, 'search']);
                Route::post('/parcel-types/request', [CustomerParcelTypeRequestController::class, 'store'])->middleware('idempotent');
            });

            // Home dashboard (stats + latest shipments + unread count)
            Route::get('/dashboard', CustomerDashboardController::class);

            // Profile & address update
            Route::get('/profile', [CustomerProfileController::class, 'show']);
            Route::put('/profile', [CustomerProfileController::class, 'update']);
            Route::patch('/profile', [CustomerProfileController::class, 'update']);

            // Phone OTP verification
            Route::post('/phone/send-otp', [CustomerOtpController::class, 'send']); // per-phone limit in controller
            Route::post('/phone/verify-otp', [CustomerOtpController::class, 'verify']); // per-phone limit in controller

            // Saved addresses
            Route::get('/addresses', [CustomerAddressController::class, 'index']);
            Route::post('/addresses', [CustomerAddressController::class, 'store'])->middleware('idempotent');
            Route::put('/addresses/{address}', [CustomerAddressController::class, 'update']);
            Route::delete('/addresses/{address}', [CustomerAddressController::class, 'destroy']);

            // Shipments lifecycle (create wizard, history/search/filter, track, favorite, verify receipt)
            Route::get('/shipments', [CustomerShipmentController::class, 'index']);
            Route::post('/shipments', [CustomerShipmentController::class, 'store'])->middleware('idempotent');
            Route::get('/shipments/track/{trackingNumber}', [CustomerShipmentController::class, 'track']);
            Route::get('/shipments/{shipment}', [CustomerShipmentController::class, 'show']);
            Route::put('/shipments/{shipment}', [CustomerShipmentController::class, 'update']);
            Route::patch('/shipments/{shipment}', [CustomerShipmentController::class, 'update']);
            Route::delete('/shipments/{shipment}', [CustomerShipmentController::class, 'destroy']);
            Route::post('/shipments/{shipment}/cancel', [CustomerShipmentController::class, 'cancel']);
            Route::post('/shipments/{shipment}/uncancel', [CustomerShipmentController::class, 'uncancel']);
            Route::post('/shipments/{shipment}/favorite', [CustomerShipmentController::class, 'toggleFavorite']);
            Route::post('/shipments/{shipment}/verify-receipt', [CustomerShipmentController::class, 'verifyReceipt']);

            // Home delivery (request once the shipment reaches the
            // destination branch, cancel while it still waits there)
            Route::post('/shipments/{shipment}/request-home-delivery', [CustomerHomeDeliveryController::class, 'request']);
            Route::post('/shipments/{shipment}/cancel-home-delivery', [CustomerHomeDeliveryController::class, 'cancel']);

            // Notifications
            Route::get('/notifications', [CustomerNotificationController::class, 'index']);
            Route::patch('/notifications/{notification}/read', [CustomerNotificationController::class, 'markRead']);
            Route::match(['post', 'patch'], '/notifications/read-all', [CustomerNotificationController::class, 'markAllRead']);
        });
    });
});
