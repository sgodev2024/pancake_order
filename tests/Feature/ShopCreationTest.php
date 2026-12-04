<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ShopController;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Services\ShopAccessService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShopCreationTest extends TestCase
{
    private ShopController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false, 'cache.default' => 'array', 'logging.default' => 'null',
            'database.default' => 'shop_creation_testing',
            'database.connections.shop_creation_testing' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
        ]);
        DB::purge('shop_creation_testing');
        DB::setDefaultConnection('shop_creation_testing');
        Schema::create('staff_account_states', fn (Blueprint $table) => $table->unsignedBigInteger('user_id'));
        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->string('pancake_shop_id')->unique();
            $table->string('name');
            $table->string('api_key');
            $table->string('avatar_url')->nullable();
            $table->integer('care_cycle_days')->default(5);
            $table->json('pancake_full_data')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        $actor = (new User)->forceFill(['id' => 1, 'name' => 'Offline Admin']);
        $actor->setRelation('role', (new Role)->forceFill(['slug' => 'admin']));
        $this->actingAs($actor, 'api');
        Http::preventStrayRequests();
        $this->controller = Mockery::mock(ShopController::class, [new ShopAccessService])->makePartial();
        (new \ReflectionProperty(ShopController::class, 'apiUrl'))->setValue($this->controller, 'https://pancake.example.test/api/v1/');
        foreach (['getEmployee', 'getCustomer', 'getOrder', 'getProduct'] as $method) {
            $this->controller->shouldReceive($method)->andReturnNull()->byDefault();
        }
        $this->app->instance(ShopController::class, $this->controller);
    }

    #[DataProvider('invalidUpstream')]
    public function test_upstream_failures_never_report_success_or_create_shops(mixed $body, int $httpStatus, int $expectedStatus): void
    {
        Http::fake(['*' => Http::response($body, $httpStatus)]);
        $this->postJson('/api/v1/shops', ['api_key' => 'fake-secret'])
            ->assertStatus($expectedStatus)->assertJsonPath('success', false)
            ->assertDontSee('fake-secret')->assertDontSee('private upstream detail');
        $this->assertDatabaseCount('shops', 0);
        Http::assertSentCount(1);
    }

    public static function invalidUpstream(): array
    {
        return [
            'empty shops' => [['shops' => []], 200, 422],
            'rejected key' => [['message' => 'private upstream detail'], 401, 422],
            'missing permissions' => [[], 403, 422],
            'server error' => [[], 500, 502],
            'business error' => [['success' => false, 'shops' => []], 200, 502],
            'html' => ['<html>private upstream detail</html>', 200, 502],
            'missing shops' => [['data' => []], 200, 502],
            'missing name' => [['shops' => [['id' => 123]]], 200, 502],
            'invalid id' => [['shops' => [['id' => ['bad'], 'name' => 'Shop']]], 200, 502],
        ];
    }

    public function test_timeout_reports_failure_without_exposing_key(): void
    {
        Http::fake(['*' => Http::failedConnection('private upstream detail fake-secret')]);
        $this->postJson('/api/v1/shops', ['api_key' => 'fake-secret'])
            ->assertStatus(504)->assertJsonPath('success', false)
            ->assertDontSee('fake-secret')->assertDontSee('private upstream detail');
        $this->assertDatabaseCount('shops', 0);
    }

    public function test_missing_configuration_reports_failure_before_http(): void
    {
        (new \ReflectionProperty(ShopController::class, 'apiUrl'))->setValue($this->controller, null);
        $this->postJson('/api/v1/shops', ['api_key' => 'fake-secret'])
            ->assertStatus(503)->assertJsonPath('success', false);
        Http::assertNothingSent();
    }

    public function test_non_admin_cannot_import_shops(): void
    {
        $actor = (new User)->forceFill(['id' => 2, 'name' => 'Offline Manager']);
        $actor->setRelation('role', (new Role)->forceFill(['slug' => 'manager-sale']));
        $this->withoutMiddleware(\App\Http\Middleware\WebsiteMaintenanceMiddleware::class);
        $this->actingAs($actor, 'api')->postJson('/api/v1/shops', ['api_key' => 'fake-secret'])->assertForbidden();
        Http::assertNothingSent();
        $this->assertDatabaseCount('shops', 0);
    }

    public function test_saves_api_name_and_reports_existing_shop_without_duplicates(): void
    {
        Http::fake(['*' => Http::response(['shops' => [['id' => 123, 'name' => 'Cửa hàng từ Pancake']]])]);
        $payload = ['api_key' => ' fake-secret ', 'care_cycle_days' => 7];
        $this->postJson('/api/v1/shops', $payload)->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('data.created_count', 1)->assertJsonPath('data.existing_count', 0);
        $this->assertDatabaseHas('shops', ['pancake_shop_id' => '123', 'name' => 'Cửa hàng từ Pancake',
            'api_key' => 'fake-secret', 'care_cycle_days' => 7]);
        $this->postJson('/api/v1/shops', $payload)->assertOk()->assertJsonPath('data.created_count', 0)
            ->assertJsonPath('data.existing_count', 1);
        $this->assertDatabaseCount('shops', 1);
        Http::assertSent(fn ($request) => $request->url() === 'https://pancake.example.test/api/v1/shops?api_key=fake-secret');
    }

    public function test_invalid_input_is_422_before_any_network_request(): void
    {
        $this->postJson('/api/v1/shops', ['api_key' => ' ', 'care_cycle_days' => -1])
            ->assertUnprocessable()->assertJsonPath('success', false);
        Http::assertNothingSent();
        $this->assertDatabaseCount('shops', 0);
    }

    public function test_real_controller_saves_shop_and_starts_sync_with_fake_http_only(): void
    {
        $controller = new ShopController(new ShopAccessService);
        (new \ReflectionProperty(ShopController::class, 'apiUrl'))->setValue($controller, 'https://pancake.example.test/api/v1/');
        $this->app->instance(ShopController::class, $controller);
        Queue::fake();
        Http::fake([
            'https://pancake.example.test/api/v1/shops?*' => Http::response(['shops' => [['id' => 123, 'name' => 'Shop']]]),
            '*' => Http::response(['data' => [], 'total_pages' => 0]),
        ]);
        $this->postJson('/api/v1/shops', ['api_key' => 'fake-secret'])
            ->assertOk()->assertJsonPath('data.created_count', 1)->assertJsonPath('warning', null);
        $this->assertDatabaseCount('shops', 1);
        Http::assertSentCount(5);
    }

    public function test_sync_failure_reports_saved_shop_with_warning(): void
    {
        Http::fake(['*' => Http::response(['shops' => [['id' => 123, 'name' => 'Shop']]])]);
        $this->controller->shouldReceive('getEmployee')->once()->andThrow(new \RuntimeException('private upstream detail'));
        $result = $this->postJson('/api/v1/shops', ['api_key' => 'fake-secret'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.created_count', 1)
            ->assertDontSee('private upstream detail');
        $this->assertNotEmpty($result->json('warning'));
        $this->assertDatabaseCount('shops', 1);
    }

    public function test_storage_failure_rolls_back_all_shops_and_reports_failure(): void
    {
        Http::fake(['*' => Http::response(['shops' => [
            ['id' => 123, 'name' => 'First'], ['id' => 456, 'name' => 'Second'],
        ]])]);
        Shop::creating(function ($shop) {
            if ($shop->name === 'Second') {
                throw new \RuntimeException('private upstream detail');
            }
        });
        try {
            $this->postJson('/api/v1/shops', ['api_key' => 'fake-secret'])
                ->assertStatus(500)->assertJsonPath('success', false)->assertDontSee('private upstream detail');
            $this->assertDatabaseCount('shops', 0);
        } finally {
            Shop::flushEventListeners();
        }
    }
}
