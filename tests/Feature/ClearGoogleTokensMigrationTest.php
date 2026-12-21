<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClearGoogleTokensMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_clears_stored_google_tokens_and_can_run_twice(): void
    {
        // 部署失敗後重新部署會再跑一次，必須可重跑且不動到綁定本身
        $user = User::factory()->create(['role' => 'member']);
        DB::table('social_accounts')->insert([
            'user_id'        => $user->id,
            'provider'       => 'google',
            'provider_id'    => 'g-legacy',
            'provider_email' => 'legacy@example.com',
            'access_token'   => 'legacy-access',
            'refresh_token'  => 'legacy-refresh',
            'expires_in'     => 3599,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $migration = require database_path('migrations/2026_12_21_000001_clear_google_tokens_from_social_accounts.php');
        $migration->up();
        $migration->up();

        $row = DB::table('social_accounts')->where('provider_id', 'g-legacy')->first();
        $this->assertNotNull($row);
        $this->assertNull($row->access_token);
        $this->assertNull($row->refresh_token);
        $this->assertNull($row->expires_in);
        $this->assertSame($user->id, (int) $row->user_id);
        $this->assertSame('google', $row->provider);
        $this->assertSame('legacy@example.com', $row->provider_email);
    }
}
