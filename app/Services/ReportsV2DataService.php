<?php

namespace App\Services;

use App\Models\CustomerCare;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ReportsV2DataService
{
    public function build(Builder $orders, array $filters): array
    {
        $customerId = $this->customerIdExpression('orders');
        $linkedOrders = (clone $orders)->select('orders.*')->selectRaw("$customerId AS resolved_customer_id");
        $buyers = DB::query()->fromSub((clone $linkedOrders)->whereIn('status', [3, 16]), 'purchases');
        $customerRows = (clone $buyers)->whereNotNull('resolved_customer_id')
            ->selectRaw('resolved_customer_id AS id, COUNT(*) AS orders, SUM(COALESCE(cod,0) + COALESCE(prepaid_amount,0)) AS revenue')
            ->groupBy('resolved_customer_id')->orderByDesc('revenue')->get();

        $customerIds = $customerRows->pluck('id');
        $profiles = DB::table('customers')->whereIntegerInRaw('id', $customerIds)->get(['id', 'shop_id', 'name', 'loyalty_tier_id'])->keyBy('id');
        $previousId = $this->customerIdExpression('orders');
        $previousOrders = Order::query()->whereIn('status', [3, 16])->where('created_at', '<', $filters['from'].' 00:00:00')
            ->whereIn('shop_id', $profiles->pluck('shop_id')->unique())->selectRaw("$previousId AS resolved_customer_id");
        $previousBuyers = DB::query()->fromSub($previousOrders, 'previous_purchases')
            ->whereIntegerInRaw('resolved_customer_id', $customerIds)->distinct()->pluck('resolved_customer_id')->flip();

        $segments = ['new' => 0, 'returning' => 0];
        $tiers = [];
        $tierNames = DB::table('loyalty_tiers')->pluck('name', 'id');
        foreach ($customerRows as $row) {
            $profile = $profiles->get($row->id);
            $row->label = ($profile?->name ?: 'Khách hàng').' · #'.$row->id;
            $row->delivered = $row->orders;
            $row->segment = $previousBuyers->has($row->id) ? 'returning' : 'new';
            $segments[$row->segment]++;
            $tier = $profile?->loyalty_tier_id;
            $key = $tier ?? 'unknown';
            $tiers[$key] ??= ['label' => $tierNames[$tier] ?? 'Chưa có hạng thành viên', 'count' => 0];
            $tiers[$key]['count']++;
        }

        $staff = $this->staff($orders);
        $care = $this->care($filters);
        $regions = (clone $orders)->leftJoin('provinces', 'provinces.id', '=', 'orders.province_id')
            ->selectRaw("orders.province_id AS id, COALESCE(MAX(provinces.name), 'Chưa có tỉnh/thành') AS label, COUNT(*) AS orders, SUM(CASE WHEN orders.status IN (3,16) THEN 1 ELSE 0 END) AS delivered, SUM(CASE WHEN orders.status IN (3,16) THEN COALESCE(orders.cod,0)+COALESCE(orders.prepaid_amount,0) ELSE 0 END) AS revenue")
            ->groupBy('orders.province_id')->orderByDesc('revenue')->get();
        $unlinked = (clone $buyers)->whereNull('resolved_customer_id')->count();

        return [
            'staff' => $staff['rows'],
            'staff_unlinked_orders' => $staff['unlinked'],
            'customers' => $customerRows->take(50)->values(),
            'buyer_metrics' => [
                'total' => $customerRows->count(),
                'new' => $segments['new'],
                'returning' => $segments['returning'],
                'new_revenue' => (float) $customerRows->where('segment', 'new')->sum('revenue'),
                'returning_revenue' => (float) $customerRows->where('segment', 'returning')->sum('revenue'),
                'unlinked_delivered_orders' => $unlinked,
            ],
            'buyer_segments' => [
                ['label' => 'Mua mới trong kỳ', 'count' => $segments['new']],
                ['label' => 'Quay lại từ kỳ trước', 'count' => $segments['returning']],
            ],
            'customer_tiers' => array_values($tiers),
            'regions' => $regions,
            'care' => $care,
            'finance' => [
                'recorded_cash' => (float) (clone $orders)->sum('cash'),
                'recorded_prepaid' => (float) (clone $orders)->sum('prepaid_amount'),
                'missing_prepaid_orders' => (clone $orders)->whereNull('prepaid_amount')->count(),
            ],
            'source_notes' => $this->sourceNotes($unlinked, $staff['unlinked'], $care['missing_completion_time']),
            'missing_sources' => [
                ['report' => 'Chuyển đổi cơ hội → đơn mới', 'reason' => 'Lịch chăm sóc có thể xuất phát từ đơn mua trước. Chưa có khóa liên kết xác nhận lịch nào tạo ra đơn mua mới để tính chuyển đổi.'],
                ['report' => 'Giới tính', 'reason' => 'Hồ sơ khách hàng chưa có trường giới tính được chuẩn hóa.'],
                ['report' => 'Lấp đầy / công suất', 'reason' => 'Chưa có danh mục chỗ đặt, công suất và thời gian sử dụng thực tế.'],
                ['report' => 'Doanh thu dịch vụ', 'reason' => 'Chưa có phân loại dịch vụ thống nhất trên từng dòng đơn.'],
                ['report' => 'Giá vốn / lợi nhuận / giá nhập', 'reason' => 'Chưa có giá vốn theo thời điểm bán và dữ liệu nhập kho đủ để đối soát từng đơn.'],
                ['report' => 'Marketing / phí sàn / hoa hồng', 'reason' => 'Chưa có chi phí quảng cáo, chi tiết phí sàn, click, hiển thị và quy tắc hoa hồng được đối soát.'],
                ['report' => 'Cuộc gọi / thời gian phản hồi', 'reason' => 'Chưa có nhật ký tổng đài và thời điểm nhận – trả lời liên hệ đủ để tính.'],
            ],
        ];
    }

    private function customerIdExpression(string $table): string
    {
        return "CASE WHEN $table.customer_id IS NOT NULL THEN
            (SELECT c.id FROM customers c WHERE c.id = $table.customer_id AND c.shop_id = $table.shop_id)
            ELSE (SELECT CASE WHEN COUNT(*) = 1 THEN MIN(c.id) ELSE NULL END FROM customers c WHERE c.shop_id = $table.shop_id
                AND c.pancake_customer_id = $table.pancake_customer_id
                AND c.pancake_customer_id IS NOT NULL AND c.pancake_customer_id <> '') END";
    }

    private function staff(Builder $orders): array
    {
        $staffId = "CASE WHEN orders.created_by_user_id IS NOT NULL THEN
            (SELECT u.id FROM users u WHERE u.id = orders.created_by_user_id)
            ELSE (SELECT CASE WHEN COUNT(*) = 1 THEN MIN(u.id) ELSE NULL END FROM users u WHERE u.pancake_user_id = orders.user_creator_id
                AND u.pancake_user_id IS NOT NULL AND u.pancake_user_id <> '') END";
        $resolved = (clone $orders)->select('orders.*')->selectRaw("$staffId AS resolved_staff_id");
        $rows = DB::query()->fromSub($resolved, 'staff_orders')->selectRaw('resolved_staff_id AS id, COUNT(*) AS orders,
            SUM(CASE WHEN status IN (3,16) THEN 1 ELSE 0 END) AS delivered,
            SUM(CASE WHEN status IN (3,16) THEN COALESCE(cod,0)+COALESCE(prepaid_amount,0) ELSE 0 END) AS revenue,
            SUM(COALESCE(cod,0)+COALESCE(prepaid_amount,0)) AS sales,
            SUM(CASE WHEN status = 5 THEN 1 ELSE 0 END) AS returned')
            ->groupBy('resolved_staff_id')->orderByDesc('revenue')->get();
        $names = DB::table('users')->whereIn('id', $rows->pluck('id')->filter())->pluck('name', 'id');
        $rows->each(function ($row) use ($names) {
            $row->label = $row->id ? ($names[$row->id] ?? 'Nhân viên').' · #'.$row->id : 'Chưa liên kết người tạo đơn';
        });

        return ['rows' => $rows, 'unlinked' => (int) ($rows->firstWhere('id', null)?->orders ?? 0)];
    }

    private function care(array $filters): array
    {
        $base = CustomerCare::query()->when($filters['shop_id'] ?? null, fn ($q, $id) => $q->where('shop_id', $id));
        if (!empty($filters['origin'])) {
            $base->whereExists(function ($query) use ($filters) {
                $query->selectRaw('1')->from('orders')->whereNull('orders.deleted_at')
                    ->whereColumn('orders.shop_id', 'customer_cares.shop_id')
                    ->whereColumn('orders.pancake_order_id', 'customer_cares.pancake_order_id')
                    ->where('orders.origin', $filters['origin']);
            });
        }
        $scheduled = (clone $base)->where('date_care', '>=', $filters['from'])->where('date_care', '<=', $filters['to']);
        $completed = (clone $base)->where('status', 1)->where('time_care', '>=', $filters['from'].' 00:00:00')
            ->where('time_care', '<', Carbon::parse($filters['to'])->addDay()->startOfDay());
        $calendar = (clone $scheduled)->selectRaw('date_care AS label, COUNT(*) AS count')->groupBy('date_care')->orderBy('date_care')->get();
        $interactions = (clone $completed)->selectRaw('DATE(time_care) AS label, COUNT(*) AS count')->groupByRaw('DATE(time_care)')->orderBy('label')->get();
        $assignmentId = '(SELECT CASE WHEN COUNT(*) = 1 THEN MIN(a.assignee_user_id) ELSE NULL END
            FROM customer_care_assignments a WHERE a.customer_care_id = customer_cares.id AND a.cared_at IS NOT NULL)';
        $careStaff = DB::query()->fromSub((clone $completed)->select('customer_cares.id')->selectRaw("$assignmentId AS resolved_staff_id"), 'care_staff')
            ->selectRaw('resolved_staff_id AS id, COUNT(*) AS count')->groupBy('resolved_staff_id')->orderByDesc('count')->get();
        $names = DB::table('users')->whereIn('id', $careStaff->pluck('id')->filter())->pluck('name', 'id');
        $careStaff->each(function ($row) use ($names) {
            $row->label = $row->id ? ($names[$row->id] ?? 'Nhân viên').' · #'.$row->id : 'Chưa liên kết người chăm sóc';
        });
        $today = now()->toDateString();
        $total = (clone $scheduled)->count();
        $done = (clone $scheduled)->where('status', 1)->count();
        $overdue = (clone $scheduled)->where('status', 0)->where('date_care', '<', $today)->count();
        $pending = (clone $scheduled)->where('status', 0)->where('date_care', '>=', $today)->count();

        return [
            'scheduled' => $total,
            'completed_by_schedule' => $done,
            'completed_in_period' => (clone $completed)->count(),
            'overdue' => $overdue,
            'pending' => $pending,
            'other' => $total - $done - $overdue - $pending,
            'days' => $calendar,
            'interaction_days' => $interactions,
            'staff' => $careStaff,
            'missing_completion_time' => (clone $scheduled)->where('status', 1)->whereNull('time_care')->count(),
        ];
    }

    private function sourceNotes(int $unlinkedCustomers, int $unlinkedStaff, int $missingCareTime): array
    {
        return [
            'Đơn hàng / doanh thu: orders.created_at, status, cod và prepaid_amount; chỉ trạng thái 3, 16 tính doanh thu.',
            'Nhân viên: người tạo đơn từ created_by_user_id; dữ liệu cũ đối chiếu duy nhất user_creator_id với users.pancake_user_id. '.$unlinkedStaff.' đơn chưa liên kết được.',
            'Khách mua mới/quay lại: chỉ tính khách đã mua thành công, liên kết đúng cửa hàng; xét lịch sử giao thành công trước kỳ trên tất cả kênh. '.$unlinkedCustomers.' đơn giao thành công thiếu liên kết duy nhất với hồ sơ.',
            'Khách mua mới nghĩa là chưa có đơn giao thành công trước kỳ trong dữ liệu CRM hiện lưu. Dữ liệu lịch sử thiếu có thể làm thay đổi phân loại.',
            'Hạng thành viên là hạng hiện tại trong customers.loyalty_tier_id; địa chỉ thống kê theo province_id trên đơn, không suy đoán từ địa chỉ chữ.',
            'Lịch chăm sóc theo date_care; lượt đã chăm sóc theo time_care và status=1. '.$missingCareTime.' lịch hoàn tất thiếu time_care trong kỳ lịch được chọn.',
            'Khi lọc kênh, lịch chăm sóc chỉ tính những lịch liên kết đúng đơn nguồn cùng cửa hàng và kênh. Lịch import hoặc Lọc CSKH chưa có đơn liên kết được loại khỏi bộ lọc kênh.',
            'Lịch CSKH phản ánh chăm sóc khách hàng; không có dữ liệu xác nhận khách đến cửa hàng hay sử dụng dịch vụ.',
            'Tiền nhận đã ghi nhận là tổng orders.cash; đây là giá trị đang lưu trên đơn, chưa phải đối soát ngân hàng hay COD từ đơn vị vận chuyển.',
        ];
    }
}
