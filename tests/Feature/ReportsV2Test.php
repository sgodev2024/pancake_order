<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ReportsV2Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->integer('shop_id');
            $table->integer('customer_id')->nullable();
            $table->string('pancake_customer_id')->nullable();
            $table->string('pancake_order_id')->nullable();
            $table->integer('created_by_user_id')->nullable();
            $table->string('user_creator_id')->nullable();
            $table->integer('province_id')->nullable();
            $table->integer('cash')->default(0);
            $table->integer('status');
            $table->integer('cod');
            $table->integer('prepaid_amount')->nullable()->default(0);
            $table->string('origin');
            $table->string('pancake_order_page_id')->nullable();
            $table->string('pancake_order_page_name')->nullable();
            $table->text('pancake_full_data')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('shops', function (Blueprint $table) { $table->id(); $table->string('name'); $table->softDeletes(); });
        Schema::create('customers', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->integer('shop_id');
            $table->string('pancake_customer_id')->nullable(); $table->integer('loyalty_tier_id')->nullable();
        });
        Schema::create('users', function (Blueprint $table) { $table->id(); $table->string('name'); $table->string('pancake_user_id')->nullable(); });
        Schema::create('provinces', function (Blueprint $table) { $table->id(); $table->string('name'); $table->timestamps(); });
        Schema::create('loyalty_tiers', function (Blueprint $table) { $table->id(); $table->string('name'); });
        Schema::create('customer_cares', function (Blueprint $table) {
            $table->id(); $table->integer('shop_id'); $table->string('pancake_order_id')->nullable();
            $table->date('date_care'); $table->integer('status'); $table->dateTime('time_care')->nullable();
        });
        Schema::create('customer_care_assignments', function (Blueprint $table) {
            $table->id(); $table->integer('customer_care_id'); $table->integer('assignee_user_id');
            $table->dateTime('cared_at')->nullable();
        });
        Schema::create('order_source_aliases', function (Blueprint $table) { $table->integer('shop_id'); $table->string('source_id'); $table->string('alias'); });
        Schema::create('staff_account_states', function (Blueprint $table) { $table->integer('user_id'); });
        Schema::create('settings', function (Blueprint $table) { $table->string('code'); $table->text('data'); });
        DB::table('shops')->insert([['id'=>1,'name'=>'Cửa hàng A'],['id'=>2,'name'=>'Cửa hàng B']]);
        $base = ['shop_id'=>1,'status'=>3,'cod'=>80000,'prepaid_amount'=>20000,'origin'=>'pancake','pancake_order_page_id'=>'page-a','pancake_order_page_name'=>'Trùng tên','created_at'=>'2026-11-10 10:00:00'];
        DB::table('orders')->insert($base);
        DB::table('orders')->insert(array_merge($base,['status'=>16,'origin'=>'local_pos','pancake_order_page_id'=>'page-b']));
        DB::table('orders')->insert(array_merge($base,['status'=>0]));
        DB::table('orders')->insert(array_merge($base,['deleted_at'=>'2026-11-11 10:00:00']));
        DB::table('orders')->insert(array_merge($base,['shop_id'=>2]));
    }

    private function loginAs(string $role): void
    {
        $user = new User;
        $user->id = 999;
        $user->setRelation('role', new Role(['slug'=>$role]));
        Passport::actingAs($user, ['full-access']);
    }

    public function test_totals_sources_and_filters_use_crm_orders(): void
    {
        $this->loginAs('admin');
        $response = $this->getJson('/api/v1/reports-v2?from=2026-11-01&to=2026-11-30&shop_id=1');
        $response->assertOk()->assertJsonPath('metrics.orders',3)->assertJsonPath('metrics.delivered',2)->assertJsonPath('metrics.revenue',200000);
        $this->assertCount(2,$response->json('sources'));
        DB::table('order_source_aliases')->insert(['shop_id'=>1,'source_id'=>'page-a','alias'=>'Tên gợi ý']);
        $aliases = $this->getJson('/api/v1/reports-v2?from=2026-11-01&to=2026-11-30&shop_id=1')->assertOk();
        $this->assertStringContainsString('Tên gợi ý', collect($aliases->json('sources'))->firstWhere('id','page-a')['label']);
        $this->getJson('/api/v1/reports-v2?from=2026-11-01&to=2026-11-30&shop_id=1&origin=local_pos')->assertOk()->assertJsonPath('metrics.orders',1);
    }

    public function test_staff_and_anonymous_are_rejected(): void
    {
        $this->getJson('/api/v1/reports-v2?from=2026-11-01&to=2026-11-30')->assertUnauthorized();
        $this->loginAs('staff-cskh');
        $this->getJson('/api/v1/reports-v2?from=2026-11-01&to=2026-11-30')->assertForbidden();
    }

    public function test_invalid_date_and_excessive_period_are_rejected(): void
    {
        $this->loginAs('director');
        $this->getJson('/api/v1/reports-v2?from=invalid&to=2026-11-30')->assertUnprocessable();
        $this->getJson('/api/v1/reports-v2?from=2024-01-01&to=2026-11-30')->assertUnprocessable();
    }

    public function test_customer_history_and_legacy_links_respect_shop_and_unique_identity(): void
    {
        $this->loginAs('admin');
        DB::table('orders')->delete();
        DB::table('customers')->insert([
            ['id'=>1,'shop_id'=>1,'name'=>'Khách quay lại','pancake_customer_id'=>'old','loyalty_tier_id'=>1],
            ['id'=>2,'shop_id'=>1,'name'=>'Khách mới','pancake_customer_id'=>'new','loyalty_tier_id'=>null],
            ['id'=>3,'shop_id'=>1,'name'=>'Trùng 1','pancake_customer_id'=>'duplicate','loyalty_tier_id'=>null],
            ['id'=>4,'shop_id'=>1,'name'=>'Trùng 2','pancake_customer_id'=>'duplicate','loyalty_tier_id'=>null],
            ['id'=>5,'shop_id'=>2,'name'=>'Khác shop','pancake_customer_id'=>'new','loyalty_tier_id'=>null],
        ]);
        DB::table('loyalty_tiers')->insert(['id'=>1,'name'=>'Vàng']);
        $base = ['shop_id'=>1,'status'=>3,'cod'=>100000,'origin'=>'pancake','created_at'=>'2026-11-10 10:00:00'];
        DB::table('orders')->insert(array_merge($base,['customer_id'=>1,'created_at'=>'2026-10-10 10:00:00','origin'=>'local_pos']));
        DB::table('orders')->insert(array_merge($base,['pancake_customer_id'=>'old']));
        DB::table('orders')->insert(array_merge($base,['customer_id'=>2]));
        DB::table('orders')->insert(array_merge($base,['pancake_customer_id'=>'duplicate']));
        DB::table('orders')->insert(array_merge($base,['customer_id'=>5,'pancake_customer_id'=>'new']));
        DB::table('orders')->insert(array_merge($base,['customer_id'=>2,'created_at'=>'2026-10-11 10:00:00','deleted_at'=>'2026-10-12 10:00:00']));
        $this->getJson('/api/v1/reports-v2?from=2026-11-01&to=2026-11-30&shop_id=1&origin=pancake')
            ->assertOk()->assertJsonPath('buyer_metrics.total',2)
            ->assertJsonPath('buyer_metrics.new',1)->assertJsonPath('buyer_metrics.returning',1)
            ->assertJsonPath('buyer_metrics.unlinked_delivered_orders',2)
            ->assertJsonPath('buyer_metrics.new_revenue',100000)
            ->assertJsonPath('buyer_metrics.returning_revenue',100000);
    }

    public function test_staff_mapping_and_geography_keep_missing_and_ambiguous_sources_visible(): void
    {
        $this->loginAs('admin');
        DB::table('users')->insert([
            ['id'=>10,'name'=>'Tạo POS','pancake_user_id'=>'external-pos'],
            ['id'=>11,'name'=>'Tạo Pancake','pancake_user_id'=>'legacy'],
            ['id'=>12,'name'=>'Trùng 1','pancake_user_id'=>'duplicate'],
            ['id'=>13,'name'=>'Trùng 2','pancake_user_id'=>'duplicate'],
        ]);
        DB::table('provinces')->insert(['id'=>1,'name'=>'Hà Nội']);
        DB::table('orders')->where('origin','local_pos')->update(['created_by_user_id'=>10,'user_creator_id'=>'legacy','province_id'=>1]);
        DB::table('orders')->where('status',0)->update(['user_creator_id'=>'legacy']);
        DB::table('orders')->where('status',3)->update(['user_creator_id'=>'duplicate']);
        $response = $this->getJson('/api/v1/reports-v2?from=2026-11-01&to=2026-11-30&shop_id=1')->assertOk();
        $staff = collect($response->json('staff'))->keyBy('id');
        $this->assertEquals(100000,$staff[10]['revenue']);
        $this->assertEquals(1,$staff[11]['orders']);
        $this->assertEquals(100000,$staff[11]['sales']);
        $this->assertEquals(0,$staff[11]['revenue']);
        $this->assertEquals(1,$response->json('staff_unlinked_orders'));
        $this->assertEquals('Hà Nội', collect($response->json('regions'))->firstWhere('id',1)['label']);
    }

    public function test_care_counts_use_schedule_or_completion_time_and_never_join_another_shop(): void
    {
        $this->loginAs('admin');
        DB::table('orders')->where('shop_id',1)->update(['pancake_order_id'=>'shared-order']);
        DB::table('orders')->where('shop_id',2)->update(['pancake_order_id'=>'shop-two-order']);
        DB::table('users')->insert(['id'=>10,'name'=>'CSKH','pancake_user_id'=>'care']);
        DB::table('customer_cares')->insert([
            ['id'=>1,'shop_id'=>1,'pancake_order_id'=>'shared-order','date_care'=>'2026-11-10','status'=>1,'time_care'=>'2026-11-10 09:00:00'],
            ['id'=>2,'shop_id'=>1,'pancake_order_id'=>null,'date_care'=>'2026-11-10','status'=>1,'time_care'=>null],
            ['id'=>3,'shop_id'=>1,'pancake_order_id'=>'shop-two-order','date_care'=>'2026-11-10','status'=>0,'time_care'=>null],
            ['id'=>4,'shop_id'=>1,'pancake_order_id'=>null,'date_care'=>'2026-10-31','status'=>1,'time_care'=>'2026-11-01 10:00:00'],
        ]);
        DB::table('customer_care_assignments')->insert(['customer_care_id'=>1,'assignee_user_id'=>10,'cared_at'=>'2026-11-10 09:00:00']);
        $this->getJson('/api/v1/reports-v2?from=2026-11-01&to=2026-11-30&shop_id=1')
            ->assertOk()->assertJsonPath('care.scheduled',3)->assertJsonPath('care.completed_in_period',2)
            ->assertJsonPath('care.missing_completion_time',1);
        $filtered = $this->getJson('/api/v1/reports-v2?from=2026-11-01&to=2026-11-30&shop_id=1&origin=pancake')
            ->assertOk()->assertJsonPath('care.scheduled',1)->assertJsonPath('care.completed_in_period',1);
        $this->assertEquals(10,$filtered->json('care.staff.0.id'));
        $this->assertNotEmpty($filtered->json('missing_sources'));
        $this->assertNotEmpty($filtered->json('source_notes'));
    }
}
