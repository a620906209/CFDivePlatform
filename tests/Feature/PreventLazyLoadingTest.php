<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * N+1 查詢原本只靠審查時自我申報，容易漏看。
 * 非正式環境開啟 preventLazyLoading 後，列表在迴圈中 lazy load relation 會直接拋例外，
 * 讓測試與本機開發立即失敗；正式環境不開啟，避免把效能問題變成 500。
 */
class PreventLazyLoadingTest extends TestCase
{
    use RefreshDatabase;

    public function test_lazy_loading_a_relation_on_a_collection_throws_outside_production(): void
    {
        User::factory()->count(2)->create(['role' => 'member']);

        $members = User::where('role', 'member')->get();

        $this->expectException(LazyLoadingViolationException::class);

        $members->first()->memberProfile;
    }

    public function test_eager_loaded_relation_is_allowed(): void
    {
        User::factory()->count(2)->create(['role' => 'member']);

        $members = User::where('role', 'member')->with('memberProfile')->get();

        $this->assertNull($members->first()->memberProfile);
    }

    public function test_lazy_loading_is_not_prevented_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->app->getProvider(AppServiceProvider::class)->boot();

        $this->assertFalse(Model::preventsLazyLoading());
    }
}
