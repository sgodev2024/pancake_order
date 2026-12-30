<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Shop;
use Illuminate\Http\Request;

class ReportsV2Controller extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->isAdmin() || $request->user()?->isDirector(), 403);
        $filters = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'shop_id' => 'nullable|integer|exists:shops,id',
            'origin' => 'nullable|in:local_pos,pancake,huongchat_web',
        ]);
        abort_if(\Carbon\Carbon::parse($filters['from'])->diffInDays($filters['to']) > 366, 422, 'Vui lòng chọn tối đa 12 tháng.');
        $query = Order::query()->where('orders.created_at', '>=', $filters['from'].' 00:00:00')
            ->where('orders.created_at', '<', \Carbon\Carbon::parse($filters['to'])->addDay()->startOfDay())
            ->when($filters['shop_id'] ?? null, fn ($q, $id) => $q->where('orders.shop_id', $id))
            ->when($filters['origin'] ?? null, fn ($q, $origin) => $q->where('orders.origin', $origin));

        $amount = '(COALESCE(cod,0) + COALESCE(prepaid_amount,0))';
        $delivered = 'status IN (3,16)';
        $metrics = (clone $query)->selectRaw("COUNT(*) AS orders, COALESCE(SUM(CASE WHEN $delivered THEN 1 ELSE 0 END),0) AS delivered, COALESCE(SUM(CASE WHEN $delivered THEN $amount ELSE 0 END),0) AS revenue, COALESCE(SUM($amount),0) AS sales")->first();
        $group = function (string $expression) use ($query, $amount, $delivered) {
            return (clone $query)->selectRaw("$expression AS label, COUNT(*) AS orders, SUM(CASE WHEN $delivered THEN 1 ELSE 0 END) AS delivered, SUM(CASE WHEN $delivered THEN $amount ELSE 0 END) AS revenue, SUM($amount) AS sales")
                ->groupBy('label')->orderByDesc('revenue')->get();
        };
        $products = [];
        (clone $query)->whereIn('status', [3,16])->select(['id','pancake_full_data'])->chunkById(300, function ($orders) use (&$products) {
            foreach ($orders as $order) {
                $seen = [];
                foreach ($order->pancake_full_data['items'] ?? [] as $item) {
                    $name = trim((string) (data_get($item, 'variation_info.name') ?: ($item['name'] ?? '')));
                    $quantity = $item['quantity'] ?? null;
                    if ($name === '' || !is_numeric($quantity) || $quantity <= 0) continue;
                    $key = mb_strtolower($name);
                    $products[$key] ??= ['label'=>$name,'quantity'=>0,'orders'=>0];
                    $products[$key]['quantity'] += (float) $quantity;
                    if (!isset($seen[$key])) $products[$key]['orders']++;
                    $seen[$key] = true;
                }
            }
        });
        usort($products, fn ($a,$b) => $b['quantity'] <=> $a['quantity']);
        $shops = Shop::query()->pluck('name','id');
        $byShop = $group('shop_id')->map(function ($row) use ($shops) {
            $row->label = $shops[$row->label] ?? 'Cửa hàng '.$row->label;
            return $row;
        });
        $sources = (clone $query)->selectRaw("shop_id, COALESCE(pancake_order_page_id,'') AS id, COALESCE(MAX(NULLIF(pancake_order_page_name,'')), 'Chưa có nguồn') AS name, COUNT(*) AS orders, SUM(CASE WHEN $delivered THEN 1 ELSE 0 END) AS delivered, SUM(CASE WHEN $delivered THEN $amount ELSE 0 END) AS revenue")
            ->groupBy('shop_id','pancake_order_page_id')->orderByDesc('revenue')->toBase()->get();
        $sources = app(\App\Services\OrderSourceAliasService::class)->decorate($sources)->map(function ($row) use ($shops) {
            $row['label'] = $row['name'].' · '.($shops[$row['shop_id']] ?? $row['shop_id']).' · ID '.$row['id'];
            return $row;
        });
        return response()->json([
            'metrics' => $metrics,
            'days' => $group('DATE(created_at)')->sortBy('label')->values(),
            'shops' => $byShop,
            'sources' => $sources,
            'pos_shops' => (clone $query)->where('orders.origin', 'local_pos')->selectRaw("shop_id, COUNT(*) AS orders, SUM(CASE WHEN $delivered THEN 1 ELSE 0 END) AS delivered, SUM(CASE WHEN $delivered THEN $amount ELSE 0 END) AS revenue")->groupBy('shop_id')->orderByDesc('revenue')->get()->map(function ($row) use ($shops) { $row->label = $shops[$row->shop_id] ?? 'Cửa hàng '.$row->shop_id; return $row; }),
            'channels' => $group("COALESCE(NULLIF(origin,''),'Chưa xác định')"),
            'statuses' => $group('status'),
            'products' => array_slice($products,0,50),
            'shop_options' => Shop::query()->get(['id','name']),
            ...app(\App\Services\ReportsV2DataService::class)->build($query, $filters),
        ]);
    }
}
