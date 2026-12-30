<?php

use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CustomerCareController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\CustomerJourneyController;
use App\Http\Controllers\Api\ImportedOpportunityController;
use App\Http\Controllers\Api\LoyaltyTierController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrderPageController;
use App\Http\Controllers\Api\OrderSourceController;
use App\Http\Controllers\Api\PancakeOrderController;

use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\PermissionGroupController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductReportController;
use App\Http\Controllers\Api\ProvinceController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\RolePermissionController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\ShopController;
use App\Http\Controllers\Api\ShopCustomerController;
use App\Http\Controllers\Api\ShopOrderController;
use App\Http\Controllers\Api\ShopUserController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Middleware\AdminOnlyMiddleware;
use App\Http\Middleware\PermissionCheckMiddleware;
use App\Models\ApiKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// --- Nhóm các Route Public (Không cần Token) ---
Route::prefix('v1/auth')->group(function () {
    // Đăng ký tài khoản mới
    Route::post('register', [AuthController::class, 'register']);

    // Đăng nhập lấy Token
    Route::post('login', [AuthController::class, 'login']);

    // Quên mật khẩu (Gửi mail reset)
    Route::post('forgot-password', [AuthController::class, 'forgotPassword']);

    // Reset mật khẩu mới
    Route::post('reset-password', [AuthController::class, 'resetPassword']);
});
Route::get('/v1/settings/{code}', [SettingController::class, 'show']);
Route::get('/v1/website-maintenance', [\App\Http\Controllers\Api\WebsiteMaintenanceController::class, 'show']);
// --- Nhóm các Route Private (Yêu cầu Passport Token) ---
Route::middleware(['auth:api', \App\Http\Middleware\EnsureStaffAccountActive::class, \App\Http\Middleware\WebsiteMaintenanceMiddleware::class])->prefix('v1')->group(function () {
    Route::get('reports-v2', [\App\Http\Controllers\Api\ReportsV2Controller::class, 'index']);
    Route::put('website-maintenance', [\App\Http\Controllers\Api\WebsiteMaintenanceController::class, 'update']);
    Route::get('care-notifications', [\App\Http\Controllers\Api\CareNotificationController::class, 'index']);
    Route::post('care-notifications/read-all', [\App\Http\Controllers\Api\CareNotificationController::class, 'readAll']);
    Route::post('care-notifications/{id}/read', [\App\Http\Controllers\Api\CareNotificationController::class, 'read'])->whereNumber('id');
    Route::get('care-notification-templates', [\App\Http\Controllers\Api\CareNotificationController::class, 'templates']);
    Route::put('care-notification-templates/{type}', [\App\Http\Controllers\Api\CareNotificationController::class, 'save']);

    Route::post('/change-first-password', [AuthController::class, 'changeFirstPassword']);
    // Nhóm tài khoản (Profile)
    Route::prefix('me')->group(function () {
        // Lấy thông tin tài khoản đang đăng nhập
        Route::get('/', [AuthController::class, 'profile']);
        Route::put('/update', [UserController::class, 'updateProfile']);

        // Cập nhật thông tin cá nhân
        // Route::put('update', [AuthController::class, 'updateProfile']);

        // Đổi mật khẩu
        // Route::post('change-password', [AuthController::class, 'changePassword']);

        // Đăng xuất (Hủy Token)
        Route::post('logout', [AuthController::class, 'logout']);
    });

    // Read-only role options for employee-list filters. Keep this before the
    // apiResource route so "options" is not treated as a role ID.
    Route::get('roles/options', [RoleController::class, 'options']);

    // Các router quản lý dự án, nhân sự khác sẽ nằm ở đây...
    Route::apiResource('roles', RoleController::class);
    Route::apiResource('permission-groups', PermissionGroupController::class);
    Route::put('permission-catalog/bulk', [PermissionController::class, 'bulkUpdate']);
    Route::apiResource('permissions', PermissionController::class);
    Route::apiResource('role-permissions', RolePermissionController::class);

    Route::post('shops/{shop_id}/update-employee-from-pancake', [ShopController::class, 'updateEmployeeFromPancake']);
    Route::post('shops/{shop_id}/get-data-pancake', [ShopController::class, 'getDataPancake']);

    Route::apiResource('shops', ShopController::class);
    Route::put('shops/{shop}/source-alias', [\App\Http\Controllers\Api\OrderSourceAliasController::class, 'update']);
    Route::apiResource('shops.customers', ShopCustomerController::class);
    Route::apiResource('shops.orders', ShopOrderController::class);
    Route::apiResource('shops.users', ShopUserController::class)
        ->middleware(AdminOnlyMiddleware::class);

    Route::get('orders/chance', [OrderController::class, 'chance'])
        ->middleware(PermissionCheckMiddleware::class.':view-chance');
    Route::get('orders/{order}/history', [OrderController::class, 'history'])
        ->middleware(PermissionCheckMiddleware::class.':view-chance,strict');
    Route::get('order-sources', [OrderSourceController::class, 'index']);
    Route::get('order-pages', [OrderPageController::class, 'index']);
    Route::get('orders/monthly-counts', [OrderController::class, 'monthlyCounts'])
        ->middleware(AdminOnlyMiddleware::class.':allow-director');
    Route::get('orders/sales-chart-data', [OrderController::class, 'salesChartData']);
    Route::post('orders/pos/delete', [OrderController::class, 'deletePosOrders']);
    Route::apiResource('orders', OrderController::class);
    Route::get('warehouse/orders', [\App\Http\Controllers\Api\WarehouseController::class, 'index']);
    Route::get('warehouse/orders/{order}', [\App\Http\Controllers\Api\WarehouseController::class, 'show']);
    Route::post('warehouse/orders/{order}/complete', [\App\Http\Controllers\Api\WarehouseController::class, 'complete']);
    Route::post('warehouse/orders/{order}/viettel-post', [\App\Http\Controllers\Api\AicrmShipmentController::class, 'store']);

    Route::post('pancake-orders/hide', [\App\Http\Controllers\Api\PancakeOrderController::class, 'hide']);
    Route::delete('pancake-orders/hidden/{id}', [\App\Http\Controllers\Api\PancakeOrderController::class, 'restore'])->whereNumber('id');
    Route::get('pancake-orders', [PancakeOrderController::class, 'index']);
    Route::get('pancake-orders/{id}', [PancakeOrderController::class, 'show']);


    Route::post('webhook-monitor/cleanup', [\App\Http\Controllers\Api\WebhookMonitorController::class, 'cleanup'])->middleware(AdminOnlyMiddleware::class);
    Route::get('webhook-monitor', [\App\Http\Controllers\Api\WebhookMonitorController::class, 'index'])->middleware(AdminOnlyMiddleware::class);

    Route::get('activity-logs', [ActivityLogController::class, 'index'])
        ->middleware(AdminOnlyMiddleware::class);

    Route::get('imported-opportunities/template', [ImportedOpportunityController::class, 'downloadTemplate']);
    Route::post('imported-opportunities/import', [ImportedOpportunityController::class, 'import']);
    Route::post('imported-opportunities/assign', [ImportedOpportunityController::class, 'assign'])
        ->middleware(PermissionCheckMiddleware::class.':asign-cskh,strict');
    Route::get('imported-opportunities', [ImportedOpportunityController::class, 'index'])
        ->middleware(PermissionCheckMiddleware::class.':view-chance,strict');

    Route::get('customers/{customer}/journey', [CustomerJourneyController::class, 'show'])
        ->middleware(PermissionCheckMiddleware::class.':list-customer,strict');
    Route::get('care-segments/customers/{customer}/care', [\App\Http\Controllers\Api\CareSegmentController::class, 'careOptions']);
    Route::post('care-segments/customers/{customer}/care', [\App\Http\Controllers\Api\CareSegmentController::class, 'saveCare']);
    Route::post('care-segments/export', [\App\Http\Controllers\Api\CareSegmentController::class, 'index']);
    Route::get('care-segments', [\App\Http\Controllers\Api\CareSegmentController::class, 'index']);
    Route::get('customers/order-insights', [CustomerController::class, 'orderInsights']);
    Route::apiResource('customers', CustomerController::class);
    Route::get('customers/{pancake_customer_id}/orders', [CustomerController::class, 'getOrder']);

    Route::get('products/sales', [ProductReportController::class, 'index'])
        ->middleware(AdminOnlyMiddleware::class.':allow-director');
    Route::get('products/period-report', [ProductReportController::class, 'periodReport'])
        ->middleware(AdminOnlyMiddleware::class.':allow-director');
    Route::get('products/monthly-quantities', [ProductReportController::class, 'monthlyQuantities'])
        ->middleware(AdminOnlyMiddleware::class.':allow-director');
    Route::apiResource('products', ProductController::class);

    Route::get('users/weekly-revenue', [UserController::class, 'weeklyRevenue']);
    Route::get('users/mornitoring', [UserController::class, 'getMornitoring']);
    Route::get('users/all-user', [UserController::class, 'getAllUser'])
        ->middleware(AdminOnlyMiddleware::class.':activity-log-query');
    Route::put('users/{user}/account-state', [\App\Http\Controllers\Api\StaffAccountController::class, 'update']);
    Route::apiResource('users', UserController::class);
    Route::get('users/{pancake_user_id}/orders', [UserController::class, 'getOrder']);

    Route::post('customer-cares/{id}/confirm', [CustomerCareController::class, 'confirmCare']);
    Route::post('customer-cares/{id}/assign', [CustomerCareController::class, 'assign'])
        ->middleware(PermissionCheckMiddleware::class.':asign-cskh,strict');
    Route::post('customer-cares/{id}/accept', [CustomerCareController::class, 'accept']);
    Route::post('customer-cares/{id}/reclaim', [CustomerCareController::class, 'reclaim']);
    Route::get('customer-cares/{id}/histories', [CustomerCareController::class, 'getHistory']);
    Route::get('customer-cares/{id}/pos-draft', [CustomerCareController::class, 'posDraft'])->whereNumber('id');
    Route::get('customer-cares/{id}/orders', [CustomerCareController::class, 'getOrder']);
    Route::apiResource('customer-cares', CustomerCareController::class);

    Route::get('provinces/charts', [ProvinceController::class, 'charts'])
        ->middleware(AdminOnlyMiddleware::class.':allow-director');
    Route::get('provinces/report', [ProvinceController::class, 'report'])
        ->middleware(AdminOnlyMiddleware::class.':allow-director');
    Route::apiResource('provinces', ProvinceController::class);

    Route::post('settings', [SettingController::class, 'store'])
        ->middleware(AdminOnlyMiddleware::class);
    Route::get('overview', [CustomerCareController::class, 'overview']);

    Route::get('loyalty-tiers/customers/pendding-upgrade-list', [LoyaltyTierController::class, 'getCustomerPenddingUpgradeList']);
    Route::get('loyalty-tiers/customers/pendding-upgrade', [LoyaltyTierController::class, 'getCustomerPenddingUpgrade']);
    Route::get('loyalty-tiers/overview', [LoyaltyTierController::class, 'overview']);
    Route::get('loyalty-tiers/shop-report', [LoyaltyTierController::class, 'shopReport']);
    Route::get('loyalty-tiers/total-discount', [LoyaltyTierController::class, 'getTotalDiscount']);
    Route::apiResource('loyalty-tiers', LoyaltyTierController::class);

    Route::get('customer-assigned-by-customer', [CustomerCareController::class, 'customerAssignedByCustomer']);
    Route::get('customer-assigned-by-staff', [CustomerCareController::class, 'customerAssignedByStaff']);

    Route::put('api-key', function () {
        ApiKey::updateOrCreate(
            [
                'id' => 1,
            ], [
                'api_key' => request()->api_key,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Cập nhật thành công',
        ]);
    })->middleware(AdminOnlyMiddleware::class);
    Route::get('api-key', function () {
        return response()->json([
            'success' => true,
            'data' => ApiKey::select('id', 'api_key')->first(),
        ]);
    })->middleware(AdminOnlyMiddleware::class);

});

Route::prefix('webhook')->group(function () {
    Route::post('/pancake', [WebhookController::class, 'recivePancake']);
});

require __DIR__.'/zalo-chat.php';
