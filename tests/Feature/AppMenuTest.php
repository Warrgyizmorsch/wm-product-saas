<?php

namespace Tests\Feature;

use App\Core\Navigation\MenuBuilder;
use App\Core\Tenant\TenantContext;
use App\Models\Access\Role;
use App\Models\Access\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The app-style sidebar: inside Sales you see only Sales's menu, opened on the page you are on. */
class AppMenuTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active', 'plan' => 'enterprise']);
        app(TenantContext::class)->set($this->tenant);
        $this->owner = $this->makeUser('owner@acme.test', 'tenant_owner');
        $this->withHeader('X-Tenant', 'acme');
    }

    private function makeUser(string $email, ?string $roleSlug): User
    {
        $user = User::create(['tenant_id' => $this->tenant->id, 'name' => $email, 'email' => $email, 'password' => bcrypt('password')]);

        if ($roleSlug !== null) {
            UserRole::create([
                'user_id' => $user->id,
                'role_id' => Role::query()->whereNull('tenant_id')->where('slug', $roleSlug)->firstOrFail()->id,
                'tenant_id' => $this->tenant->id,
            ]);
        }

        return $user;
    }

    private function nav(?User $user, ?string $route): array
    {
        return app(MenuBuilder::class)->navigation($user, $route);
    }

    /** @return list<string> every route the app's menu links to */
    private function routes(array $nav): array
    {
        $routes = [];
        foreach ($nav['items'] as $item) {
            $routes[] = $item['route'];
            foreach ($item['children'] as $child) {
                $routes[] = $child['route'];
            }
        }

        return array_values(array_filter($routes));
    }

    public function test_inside_sales_only_sales_menus_are_listed_and_the_current_group_is_open(): void
    {
        $nav = $this->nav($this->owner, 'sales.orders.index');

        $this->assertSame('sales', $nav['app']);
        $this->assertNotEmpty($nav['items']);

        foreach ($nav['items'] as $item) {
            $this->assertSame('sales', $item['app'], $item['label']);
        }

        $routes = $this->routes($nav);
        $this->assertContains('sales.orders.index', $routes);
        $this->assertContains('crm.customers.index', $routes);
        $this->assertNotContains('inventory.products.index', $routes);
        $this->assertNotContains('production.orders.index', $routes);
        $this->assertNotContains('accounting.dashboard', $routes);

        // The current page is highlighted, and its screens are listed directly (no "Sales" group inside the Sales app).
        $active = collect($nav['items'])->filter(fn (array $item) => $item['active']);
        $this->assertCount(1, $active);
        $this->assertSame('sales.orders.index', $active->first()['route']);
    }

    public function test_a_group_named_like_its_app_is_replaced_by_its_screens(): void
    {
        foreach (['purchase.bills.index' => 'Purchase', 'inventory.products.index' => 'Inventory', 'sales.orders.index' => 'Sales'] as $route => $app) {
            $nav = $this->nav($this->owner, $route);

            foreach ($nav['items'] as $item) {
                $this->assertFalse($item['children'] !== [] && strcasecmp($item['label'], $app) === 0, "$route still lists a '$app' group inside the $app app");
            }
        }

        // Other groups stay grouped: an active page inside one keeps that group highlighted.
        $active = collect($this->nav($this->owner, 'access.users.index')['items'])->filter(fn (array $item) => $item['active']);
        $this->assertCount(1, $active);
        $this->assertNotEmpty($active->first()['children']);
    }

    public function test_each_module_page_selects_its_own_app(): void
    {
        $expected = [
            'crm.customers.index' => 'sales',
            'sales.orders.index' => 'sales',
            'sales.dispatches.index' => 'sales',
            'transporters.index' => 'transporters',
            'supply-chain.dashboard' => 'inventory',
            'inventory.products.index' => 'inventory',
            'purchase.bills.index' => 'purchase',
            'purchase.payments.index' => 'purchase',
            'production.orders.index' => 'production',
            'qc.logs.index' => 'qc',
            'qc.parameters.index' => 'qc',
            'qc.reports.index' => 'qc',
            'hrms.org.index' => 'hrms',
            'accounting.dashboard' => 'accounting',
            'access.users.index' => 'admin',
            'platform.plans.index' => 'admin',
        ];

        foreach ($expected as $route => $app) {
            $this->assertSame($app, $this->nav($this->owner, $route)['app'], $route);
        }
    }

    public function test_a_page_outside_the_menu_still_belongs_to_its_apps_prefix(): void
    {
        $this->assertSame('hrms', $this->nav($this->owner, 'hrms.somewhere.unlisted')['app']);
        $this->assertSame('sales', $this->nav($this->owner, 'crm.somewhere.unlisted')['app']);
    }

    public function test_workspace_pages_show_the_whole_menu(): void
    {
        foreach (['dashboard', 'home', 'notifications.index', null] as $route) {
            $nav = $this->nav($this->owner, $route);

            $this->assertNull($nav['app'], (string) $route);
            $this->assertSame([], $nav['items']);
            $this->assertNotEmpty($nav['sections'], (string) $route);
        }
    }

    public function test_users_only_get_the_apps_their_role_reaches(): void
    {
        $all = array_keys($this->nav($this->owner, 'dashboard')['apps']);
        foreach (['sales', 'inventory', 'purchase', 'production', 'hrms', 'accounting'] as $app) {
            $this->assertContains($app, $all, $app);
        }

        // No role: no business app. (Administration remains only because three Tenant Console
        // links — Payment Terms, Email & SMTP, WhatsApp — carry no permission in menu.php today.)
        $none = $this->makeUser('plain@acme.test', null);
        $this->assertSame(['admin'], array_keys($this->nav($none, 'dashboard')['apps']));
        $this->assertNull($this->nav($none, 'sales.orders.index')['app']);

        $sales = array_keys($this->nav($this->makeUser('sales@acme.test', 'sales_manager'), 'dashboard')['apps']);
        $this->assertContains('sales', $sales);
        $this->assertNotContains('production', $sales);
        $this->assertNotContains('accounting', $sales);
    }

    public function test_each_app_opens_on_its_first_screen(): void
    {
        $apps = $this->nav($this->owner, 'dashboard')['apps'];

        $this->assertSame(route('crm.customers.index'), $apps['sales']['url']);
        $this->assertSame(route('supply-chain.dashboard'), $apps['inventory']['url']);

        foreach ($apps as $key => $app) {
            $this->assertNotSame('#', $app['url'], $key);
        }
    }

    public function test_the_current_app_is_marked_in_the_app_list(): void
    {
        $apps = $this->nav($this->owner, 'sales.orders.index')['apps'];

        $this->assertTrue($apps['sales']['active']);
        $this->assertFalse($apps['purchase']['active']);
    }

    public function test_the_sidebar_and_launcher_render_for_both_modes(): void
    {
        // Inside an app the sidebar expands that app under its group caption and
        // lists every other app under "Enterprise Modules" (ui-reference/code.html).
        $apps = $this->nav($this->owner, 'sales.orders.index')['apps'];
        $sales = $this->actingAs($this->owner)->get(route('sales.orders.index'))->assertOk();
        $sales->assertSee('data-nav-app="sales"', false);
        $sales->assertSee('Revenue Cycle');
        $sales->assertSee('Enterprise Modules');
        $sales->assertSee('data-app="purchase"', false);
        $sales->assertSee($apps['purchase']['url'], false);
        $sales->assertDontSee('data-app="sales"', false);

        $home = $this->actingAs($this->owner)->get(route('dashboard'))->assertOk();
        $home->assertDontSee('data-nav-app=', false);
        $home->assertSee(route('apps'), false);
    }
}
