<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AdminOnlyMiddleware;
use App\Http\Middleware\PermissionCheckMiddleware;
use App\Jobs\CustomerByShopChunkJob;
use App\Jobs\GetEmployeeByShopJob;
use App\Jobs\OrderByShopChunkJob;
use App\Jobs\ProductByShopChunkJob;
use App\Models\Shop;
use App\Services\ShopAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Routing\Controllers\Middleware;

class ShopController extends Controller implements HasMiddleware
{
    protected $apiUrl;

    /**
     * Khai báo middleware cho Controller
     */
    public static function middleware(): array
    {
        return [
            // Khai báo lần lượt từng middleware và chỉ định áp dụng cho method 'store'
            new Middleware(AdminOnlyMiddleware::class, only: ['store', 'getDataPancake', 'updateEmployeeFromPancake']),
            new Middleware(PermissionCheckMiddleware::class . ':delete-shop,strict', only: ['destroy']),
            new Middleware(PermissionCheckMiddleware::class . ':update-shop,strict', only: ['update']),
            // new Middleware(PermissionCheckMiddleware::class . ':list-shop', only: ['index']),
        ];
    }

    public function __construct(private readonly ShopAccessService $shopAccessService)
    {
        $this->apiUrl = env("PANCAKE_API_V1");
    }

    public function index(Request $request)
    {
        try {
            $user = $request->user() ?? auth()->user();
            if ($request->query('view') === 'summary') {
                $shops = Shop::query()->select(['shops.id', 'shops.name']);
                if (! $user->isAdmin() && ! $user->isDirector()) {
                    $shops->whereHas('users', function ($userQuery) use ($user): void {
                        $userQuery->where('users.id', $user->getKey());
                    });
                }

                return response()->json([
                    'success' => true,
                    'data' => $shops->orderBy('shops.name')->get(),
                ]);
            }

            $inputs = $request->only("date_from", "date_to");
            $shops = Shop::query()->select([
                'shops.id',
                'shops.name',
                'shops.pancake_shop_id',
                'shops.care_cycle_days',
                'shops.created_at',
            ]);
            $shops->with([
                "users" => function ($q) {
                    $q->select("users.id", "users.name", "users.email", "users.role_id")
                    ->with(["role" => function ($query) {
                        $query->select("roles.id", "roles.name");
                    }]);
                }
            ]);
            $shops->withSum([
                "orders as total_cod" => function ($q) use ($inputs) {
                    if (!empty($inputs["date_from"])) {
                        $q->where("created_at", ">=", $inputs["date_from"] . " 00:00:00");
                    }
                    if (!empty($inputs["date_to"])) {
                        $q->where("created_at", "<=", $inputs["date_to"] . " 23:59:59");
                    }
                }
            ], "cod");
            $shops->withCount(["orders" => function ($q) use ($inputs) {
                if (!empty($inputs["date_from"])) {
                    $q->where("created_at", ">=", $inputs["date_from"] . " 00:00:00");
                }
                if (!empty($inputs["date_to"])) {
                    $q->where("created_at", "<=", $inputs["date_to"] . " 23:59:59");
                }
            }]);
            if (!$user->isAdmin() && !$user->isDirector()) {
                $shops->whereHas('users', function ($userQuery) {
                    $userQuery->where('users.id', auth()->id());
                });
            }
            $rows = $shops->latest()->get();
            $snapshots = \App\Models\Order::query()->whereIn('shop_id', $rows->pluck('id'))
                ->whereNotNull('pancake_order_page_id')->whereRaw("TRIM(pancake_order_page_id) <> ''")
                ->select(['shop_id', 'pancake_order_page_id', 'pancake_order_page_name'])
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY shop_id, pancake_order_page_id ORDER BY created_at DESC, id DESC) AS source_rank');
            $sources = \Illuminate\Support\Facades\DB::query()->fromSub($snapshots->toBase(), 'shop_sources')
                ->where('source_rank', 1)
                ->selectRaw("shop_id, pancake_order_page_id AS id, COALESCE(NULLIF(TRIM(pancake_order_page_name), ''), pancake_order_page_id) AS name")
                ->orderBy('name')->orderBy('id')->get()->groupBy('shop_id');
            $sources = app(\App\Services\OrderSourceAliasService::class)->decorate($sources->flatten(1))->groupBy('shop_id');
            foreach ($rows as $shop) {
                $shop->setAttribute('order_pages', $sources->get($shop->id, collect())->map(
                    fn ($source) => array_merge($source, ['id' => (string) $source['id']])
                )->values());
            }

            return response()->json([
                'success' => true,
                'data' => $rows,
            ]);
        } catch (\Throwable $th) {
            return response()->json([ 
                "success" => false,
                "message" => $th->getMessage()
            ]);
        }
    }

    public function store(Request $request)
    {
        $inputs = $request->validate([
            'api_key' => ['required', 'string', 'max:500'],
            'care_cycle_days' => ['nullable', 'integer', 'min:0'],
        ]);
        $inputs['api_key'] = trim($inputs['api_key']);
        abort_if($inputs['api_key'] === '', 422, 'Vui lòng nhập API key.');
        abort_if(! is_string($this->apiUrl) || trim($this->apiUrl) === '', 503,
            'Chưa cấu hình kết nối Pancake. Vui lòng liên hệ quản trị viên.');

        try {
            $http = Http::connectTimeout(5)->timeout(15)->get(rtrim($this->apiUrl, '/').'/shops', [
                'api_key' => $inputs['api_key'],
            ]);
        } catch (ConnectionException) {
            return response()->json(['success' => false,
                'message' => 'Không kết nối được Pancake hoặc đã hết thời gian chờ. Vui lòng thử lại.'], 504);
        }
        if (in_array($http->status(), [401, 403], true)) {
            return response()->json(['success' => false,
                'message' => 'Pancake từ chối API key. Vui lòng kiểm tra API key và quyền truy cập cửa hàng.'], 422);
        }
        $body = $http->json();
        if (! $http->successful() || ! is_array($body) || ($body['success'] ?? null) === false) {
            return response()->json(['success' => false,
                'message' => 'Không lấy được cửa hàng từ Pancake. Vui lòng kiểm tra API key hoặc thử lại sau.'], 502);
        }
        $validator = Validator::make($body, [
            'shops' => ['required', 'array', 'list'],
            'shops.*' => ['required', 'array'],
            'shops.*.id' => ['required', function ($attribute, $value, $fail) {
                if (! is_int($value) && ! is_string($value)) {
                    $fail('ID cửa hàng không hợp lệ.');
                }
            }, 'max:255'],
            'shops.*.name' => ['required', 'string', 'max:255'],
            'shops.*.avatar_url' => ['nullable', 'string', 'max:500'],
        ]);
        if (($body['shops'] ?? null) === []) {
            return response()->json(['success' => false,
                'message' => 'Không tìm thấy cửa hàng với API key này. Vui lòng kiểm tra API key và quyền truy cập cửa hàng.'], 422);
        }
        if ($validator->fails()) {
            return response()->json(['success' => false,
                'message' => 'Dữ liệu cửa hàng Pancake trả về không hợp lệ. Vui lòng thử lại sau.'], 502);
        }

        try {
            $shops = DB::transaction(function () use ($body, $inputs) {
                return collect($body['shops'])->unique('id')->map(function ($item) use ($inputs) {
                    return Shop::firstOrCreate(['pancake_shop_id' => $item['id']], [
                        'avatar_url' => $item['avatar_url'] ?? null,
                        'name' => $item['name'],
                        'api_key' => $inputs['api_key'],
                        'care_cycle_days' => $inputs['care_cycle_days'] ?? 5,
                        'pancake_full_data' => $item,
                    ]);
                });
            });
        } catch (\Throwable) {
            return response()->json(['success' => false,
                'message' => 'Không lưu được cửa hàng. Vui lòng thử lại hoặc liên hệ quản trị viên.'], 500);
        }

        $created = $shops->filter(fn ($shop) => $shop->wasRecentlyCreated)->count();
        $existing = $shops->count() - $created;
        $syncFailed = false;
        foreach ($shops as $shop) {
            try {
                $this->getEmployee($shop);
                $this->getCustomer($shop);
                $this->getOrder($shop);
                $this->getProduct($shop);
            } catch (\Throwable) {
                // The shop is already committed; a sync failure must not masquerade as a failed save.
                $syncFailed = true;
            }
        }
        $message = $created > 0 ? "Đã thêm {$created} cửa hàng. Có {$existing} cửa hàng đã tồn tại."
            : "{$existing} cửa hàng đã tồn tại, không thêm cửa hàng mới.";

        return response()->json(['success' => true, 'message' => $message,
            'warning' => $syncFailed ? 'Cửa hàng đã được lưu nhưng chưa hoàn tất đồng bộ dữ liệu. Vui lòng dùng chức năng Đồng bộ để kiểm tra lại.' : null,
            'data' => ['created_count' => $created, 'existing_count' => $existing]]);
    }

    public function update(Request $request, Shop $shop)
    {
        if (! $this->shopAccessService->canAccessShop($request->user(), $shop)) {
            throw new AuthorizationException('You do not have access to this shop.');
        }

        try {
            $shop->update([
                "care_cycle_days" => $request->care_cycle_days
            ]);

            return response()->json([
                "success" => true,
                "message" => "Cập nhật thành công"
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                "success" => false,
                "message" => $th->getMessage()
            ]);
        }
    }

    public function getCustomer($shop)
    {
        if ($shop && $shop->pancake_shop_id === 'huongchat_web') { throw new \RuntimeException('Cửa hàng Hương Chất Web đồng bộ tự động từ Web; nhân viên được gán trong CRM.'); }
        Log::info("======================getCustomer=====================");
        try {
            $page_size = 20;
            $response = Http::get($this->apiUrl . "shops/{$shop->pancake_shop_id}/customers?api_key={$shop->api_key}&page_size={$page_size}&page_number=1")->json();
            if (!empty($response["total_pages"])) {
                $total_pages = $response["total_pages"];
                $pages = collect(range(1, $total_pages));
                $chunks = $pages->chunk(5);
                foreach ($chunks as $index => $chunk) {
                    CustomerByShopChunkJob::dispatch(
                        $shop->id,
                        $shop->pancake_shop_id,
                        $shop->api_key,
                        $chunk,
                        $page_size,
                        $this->apiUrl
                    )->onQueue("get-customer-chunk");
                }
            }

            return;
        } catch (\Throwable $th) {
            Log::info($th->getMessage());
        }
    }

    public function getProduct($shop)
    {
        if ($shop && $shop->pancake_shop_id === 'huongchat_web') { throw new \RuntimeException('Cửa hàng Hương Chất Web đồng bộ tự động từ Web; nhân viên được gán trong CRM.'); }
        Log::info("======================getProduct=====================");
        try {
            $page_size = 20;
            $response = Http::get($this->apiUrl . "shops/{$shop->pancake_shop_id}/products/variations?api_key={$shop->api_key}&page_size={$page_size}&page_number=1")->json();
            if (!empty($response["total_pages"])) {
                $total_pages = $response["total_pages"];
                $pages = collect(range(1, $total_pages));
                $chunks = $pages->chunk(5);
                foreach ($chunks as $index => $chunk) {
                    ProductByShopChunkJob::dispatch(
                        $shop->id,
                        $shop->pancake_shop_id,
                        $shop->api_key,
                        $chunk,
                        $page_size,
                        $this->apiUrl
                    )->onQueue("get-product-chunk");
                }
            }
            
            return;
        } catch (\Throwable $th) {
            Log::info($th->getMessage());
        }
    }

    public function getOrder($shop, $date_from = NULL, $date_to = NULL)
    {
        if ($shop && $shop->pancake_shop_id === 'huongchat_web') { throw new \RuntimeException('Cửa hàng Hương Chất Web đồng bộ tự động từ Web; nhân viên được gán trong CRM.'); }
        Log::info("======================getOrder=====================");
        try {
            $page_size = 20;
            $param_bonus = '';
            if (!empty($date_from) && !empty($date_to)) {
                $startDateTime = strtotime($date_from . " 00:00:00");
                $endDateTime   = strtotime($date_to . " 23:59:59");
                $param_bonus   = "&startDateTime={$startDateTime}&endDateTime={$endDateTime}";
            }
            $response = Http::get($this->apiUrl . "shops/{$shop->pancake_shop_id}/orders?api_key={$shop->api_key}&page_size={$page_size}&page_number=1{$param_bonus}")->json();
            if (!empty($response["total_pages"])) {
                $total_pages = $response["total_pages"];
                $pages = collect(range(1, $total_pages));
                $chunks = $pages->chunk(5);
                foreach ($chunks as $index => $chunk) {
                    OrderByShopChunkJob::dispatch(
                        $shop->id,
                        $shop->pancake_shop_id,
                        $shop->api_key,
                        $chunk,
                        $page_size,
                        $this->apiUrl
                    )->onQueue("get-order-chunk");
                }
            }
            
            return;
        } catch (\Throwable $th) {
            Log::info($th->getMessage());
        }
    }

    public function getDataPancake(Request $request, $shop_id)
    {
        try {
            $type = $request->type;
            $shop = Shop::find($shop_id);
            switch ($type) {
                case 'employee':
                    $this->getEmployee($shop);
                    break;
                case 'order':
                    $this->getOrder($shop, $request->date_from ?? date("Y-m-d"), $request->date_to ?? date("Y-m-d"));
                    break;
                case 'product':
                    $this->getProduct($shop);
                    break;
                case 'customer':
                    $this->getCustomer($shop);
            }

            return response()->json([
                "success" => true,
                "message" => "Dữ liệu đang được lấy, vui lòng đợi trong ít phút"
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                "success" => false,
                "message" => $th->getMessage()
            ]);
        }
    }

    public function updateEmployeeFromPancake(Shop $shop)
    {
        try {
            $this->getEmployee($shop);

            return response()->json([
                "success" => true,
                "message" => "Dữ liệu đang được cập nhật lại, vui lòng đợi trong ít phút"
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                "success" => false,
                "message" => $th->getMessage()
            ]);
        }
    }

    public function getEmployee($shop)
    {
        if ($shop && $shop->pancake_shop_id === 'huongchat_web') { throw new \RuntimeException('Cửa hàng Hương Chất Web đồng bộ tự động từ Web; nhân viên được gán trong CRM.'); }
        Log::info("======================getEmployee=====================");
        $response = Http::get($this->apiUrl . "shops/{$shop->pancake_shop_id}/users?api_key={$shop->api_key}")->json();
        if (!empty($response["data"])) {
            GetEmployeeByShopJob::dispatch(
                $response["data"],
                $shop->id
            )->onQueue("get-employee");
        }
        return;
    }

    public function destroy(Request $request, Shop $shop)
    {
        if (! $this->shopAccessService->canAccessShop($request->user(), $shop)) {
            throw new AuthorizationException('You do not have access to this shop.');
        }

        $shop->delete();
        return response()->json(['success' => true, 'message' => 'Đã xóa Shop thành công'], 200);
    }
}
