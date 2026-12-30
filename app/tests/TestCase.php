<?php

namespace Tests;

use App\Models\User;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Real Passport personal access client (DB row), not Passport::actingAs().
        app(ClientRepository::class)->createPersonalAccessGrantClient('harness', 'users');
    }

    /** Account id mapped to a laravel-accounting 5 account role (`kas`, `persediaan`, ...; docs/coa.md of the package). */
    protected function roleAccount(string $role): string
    {
        return app(AccountRoleService::class)->resolveOrFail($role);
    }

    protected function driver(): string
    {
        return \DB::connection()->getDriverName();
    }

    /** User whose role holds exactly $permissions (synced via the auth package's command). */
    protected function userWith(array $permissions = [], array $attrs = []): User
    {
        if ($permissions) {
            $this->assertSame(0, Artisan::call('authentication:sync-permissions', ['names' => $permissions]), Artisan::output());
        }
        $role = Role::create(['role_name' => 'r-'.Str::random(6), 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));

        return User::factory()->create($attrs + ['roles_id' => $role->id, 'tenant_id' => '1']);
    }

    /** Bearer headers from a real Passport personal access token. */
    protected function bearer(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('t')->accessToken, 'Accept' => 'application/json'];
    }

    /** Request as $user via a real token; forget cached guard user between calls. */
    protected function as(User $user, string $method, string $uri, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $uri, $data, $this->bearer($user));
    }
}
