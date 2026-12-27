<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** laravel-auth 3.1 menu: config -> sync-menu -> GET api/me/menu (filtered, ETag/304), tenant override. Works with the envelope on or off. */
class MenuTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(\ElgiborSolution\Authentication\Models\MenuItem::class)) {
            $this->markTestSkipped('needs laravel-auth >= 3.1 (menu)');
        }
    }

    private function syncMenu(): void
    {
        config(['authentication.menu' => [
            ['key' => 'it', 'label' => 'Integration', 'order' => 1],
            ['key' => 'it.a', 'label' => 'A', 'parent' => 'it', 'url' => '/it/a', 'permission' => 'It.A.View'],
            ['key' => 'it.b', 'label' => 'B', 'parent' => 'it', 'url' => '/it/b', 'permission' => 'It.B.View'],
        ]]);
        $this->assertSame(0, Artisan::call('authentication:sync-menu'), Artisan::output());
    }

    /** The `it` node wherever the tree sits in the body. */
    private function itNode(array $body): ?array
    {
        foreach ([$body['data'] ?? null, $body] as $tree) {
            foreach ((array) $tree as $node) {
                if (is_array($node) && ($node['key'] ?? null) === 'it') {
                    return $node;
                }
            }
        }

        return null;
    }

    public function test_tree_is_filtered_by_permission_and_supports_304(): void
    {
        $this->syncMenu();
        $headers = $this->bearer($this->userWith(['It.A.View']));

        $res = $this->getJson('api/me/menu', $headers)->assertOk();
        $node = $this->itNode($res->json());
        $this->assertNotNull($node, $res->getContent());
        $this->assertSame(['it.a'], array_column($node['children'], 'key'));
        $this->assertSame('/it/a', $node['children'][0]['url']);

        $etag = $res->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $this->app['auth']->forgetGuards();
        $this->getJson('api/me/menu', $headers + ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function test_tenant_override_renames_but_cannot_change_permission(): void
    {
        $this->syncMenu();
        $admin = $this->userWith(['It.A.View', 'System.Menus.Edit']);

        $this->as($admin, 'POST', 'api/menus', ['scope' => 'tenant', 'key' => 'it.a', 'permission' => 'It.B.View'])->assertStatus(422);
        $this->as($admin, 'POST', 'api/menus', ['scope' => 'tenant', 'key' => 'it.a', 'label' => 'Renamed'])->assertStatus(201);

        $res = $this->as($this->userWith(['It.A.View']), 'GET', 'api/me/menu')->assertOk();
        $this->assertSame(['Renamed'], array_column($this->itNode($res->json())['children'], 'label'));

        $res = $this->as($this->userWith(['It.B.View']), 'GET', 'api/me/menu')->assertOk();
        $this->assertSame(['it.b'], array_column($this->itNode($res->json())['children'], 'key'));
    }

    public function test_unsafe_url_is_rejected(): void
    {
        $admin = $this->userWith(['System.Menus.Manage']);
        $this->as($admin, 'POST', 'api/menus', ['scope' => 'base', 'label' => 'X', 'url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->as($admin, 'POST', 'api/menus', ['scope' => 'base', 'label' => 'X', 'url' => '//evil.example'])->assertStatus(422);
    }
}
