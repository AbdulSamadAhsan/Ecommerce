<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class GroqInventoryAgentTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = 'pages::admin.inventory-agent';

    private function signIn(): User
    {
        $admin = User::factory()->create(['role_id' => Role::unguarded(fn () => Role::firstOrCreate(['name' => 'Admin']))->id]);
        $this->actingAs($admin, 'admin');
        config(['services.groq.key' => 'test-key']);
        Http::preventStrayRequests();

        return $admin;
    }

    private function plan(string $report, string $product = '', string $warehouse = '', int $limit = 10): array
    {
        return ['choices' => [['finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'tool_calls' => [[
            'id' => 'call_test', 'type' => 'function', 'function' => ['name' => 'inventory_report',
                'arguments' => json_encode(compact('report', 'product', 'warehouse', 'limit'))],
        ]]]]]];
    }

    private function inventory(): void
    {
        $warehouse = DB::table('warehouses')->insertGetId(['name' => 'Karachi', 'code' => 'KHI']);
        $category = DB::table('categories')->insertGetId(['name' => 'Accessories']);
        $brand = DB::table('brands')->insertGetId(['title' => 'Example']);
        $supplier = DB::table('suppliers')->insertGetId(['company_name' => 'Private Supplier']);
        foreach ([['A_1', 2], ['AB1', 5], ['C01', 0], ['D01', 15]] as [$sku, $qty]) {
            $id = DB::table('products')->insertGetId(['sku' => $sku, 'name' => "Private item $sku", 'quantity' => $qty,
                'minimum_stock' => 5, 'warehouse_id' => $warehouse, 'supplier_id' => $supplier, 'category_id' => $category,
                'brand_id' => $brand, 'purchase_price' => 1, 'selling_price' => 2]);
            if ($sku === 'A_1') {
                DB::table('stocks')->insert(['product_id' => $id, 'warehouse_id' => $warehouse, 'quantity' => 9, 'minimum_stock' => 3, 'action' => 'purchase']);
                DB::table('stock_movements')->insert(['product_id' => $id, 'warehouse_id' => $warehouse, 'type' => 'purchase',
                    'stock_before' => 4, 'stock_after' => 9, 'quantity' => 5, 'created_at' => now()]);
            }
        }
    }

    public function test_admin_can_sign_in_from_the_inventory_agent_when_staff_registration_is_disabled(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['role_id' => Role::unguarded(fn () => Role::create(['name' => 'Admin']))->id]);

        $this->get(route('admin.inventory-agent'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk()->assertSeeText('Welcome Back');
        $this->get(route('register'))->assertRedirect(route('customer.register'));
        $this->post('/register', [])->assertStatus(405);
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('admin.inventory-agent'));
        $this->assertAuthenticatedAs($user, 'admin');
        $this->get(route('dashboard'))->assertOk()->assertSee(route('admin.inventory-agent'));
        $this->get(route('admin.inventory-agent'))->assertOk()->assertSeeText('Groq inventory agent');
    }

    public function test_only_admin_guard_and_admin_role_can_open_and_use_agent(): void
    {
        Http::fake();
        $this->get(route('admin.inventory-agent'))->assertRedirect();
        $customer = User::factory()->create(['role_id' => Role::unguarded(fn () => Role::create(['name' => 'Customer']))->id]);
        $this->actingAs($customer, 'customer')->get(route('admin.inventory-agent'))->assertRedirect();
        Livewire::test(self::PAGE)->assertForbidden();
        $this->actingAs($customer, 'admin')->get(route('admin.inventory-agent'))->assertForbidden();
        $this->signIn();
        $this->get(route('admin.inventory-agent'))->assertOk()->assertSee('Groq inventory agent');
        $page = Livewire::test(self::PAGE)->set('question', 'Show all stock');
        auth('admin')->logout();
        $page->call('ask')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_reorders_are_ranked_and_only_the_question_and_schema_leave_the_server(): void
    {
        $this->signIn();
        $this->inventory();
        Http::fake(['api.groq.com/*' => Http::response($this->plan('reorder', limit: 2))]);
        Livewire::test(self::PAGE)->set('question', 'What should I reorder first?')->call('ask')
            ->assertHasNoErrors()->assertSeeInOrder(['Private item C01', 'Private item A_1'])
            ->assertSee('Showing the first 2 matches')->assertDontSee('Private item D01');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.groq.com/openai/v1/chat/completions'
            && $r->hasHeader('Authorization', 'Bearer test-key') && $r['tool_choice']['function']['name'] === 'inventory_report'
            && $r['tools'][0]['type'] === 'function' && $r['tools'][0]['function']['name'] === 'inventory_report'
            && $r['parallel_tool_calls'] === false
            && $r['messages'][1] === ['role' => 'user', 'content' => 'What should I reorder first?'] && $r['model'] === 'llama-3.3-70b-versatile'
            && ! str_contains($r->body(), 'Private item') && ! str_contains($r->body(), 'Private Supplier'));
    }

    public function test_catalog_warehouse_and_movement_reports_use_the_correct_balances(): void
    {
        $this->signIn();
        $this->inventory();
        Http::fakeSequence()->push($this->plan('overview'))->push($this->plan('product_stock', 'A_1', 'KHI'))
            ->push($this->plan('movements', 'A_1', 'Karachi'))->push($this->plan('product_stock', 'A_1'))
            ->push($this->plan('out_of_stock'))->push($this->plan('product_stock', 'No matches'))
            ->push($this->plan('overview', warehouse: 'Unknown'));
        $page = Livewire::test(self::PAGE)->set('question', 'Show stock totals')->call('ask')
            ->assertHasNoErrors()->assertSet('report.rows.0', [4, 22, 3, 1]);
        $page->set('question', 'Stock of A_1 in KHI')->call('ask')->assertSet('report.rows.0', ['A_1', 'Private item A_1', 9, 3])
            ->assertDontSee('Private item AB1');
        $page->set('question', 'Recent movements for A_1 in Karachi')->call('ask')->assertSee('purchase')
            ->assertSet('report.rows.0.4', 4)->assertSet('report.rows.0.5', 9);
        $page->set('question', 'Find A_1')->call('ask')->assertSet('report.rows', [['A_1', 'Private item A_1', 2, 5]]);
        $page->set('question', 'List out of stock items')->call('ask')->assertSet('report.rows', [['C01', 'Private item C01', 0, 5]]);
        $page->call('ask')->assertSee('five questions per minute');
        Http::assertSentCount(5);
        // A second administrator has a separate allowance.
        $this->signIn();
        Livewire::test(self::PAGE)->set('question', 'Find unknown item')->call('ask')->assertSee('No matching inventory records')
            ->set('question', 'Show warehouse Unknown')->call('ask')->assertHasErrors('question')->assertSet('report', null);
    }

    public function test_invalid_plans_write_requests_and_provider_failures_show_errors_without_changes(): void
    {
        $this->signIn();
        $this->inventory();
        Http::fakeSequence()->push($this->plan('unsupported'))->push($this->plan('adjust_stock'))
            ->push($this->plan('product_stock', limit: 500))->push(['choices' => [['finish_reason' => 'length', 'message' => ['content' => 'Incomplete']]]])
            ->push(['detail' => 'private upstream message'], 429);
        $page = Livewire::test(self::PAGE)->set('question', 'Add five units');
        foreach (range(1, 5) as $attempt) {
            $page->call('ask')->assertHasErrors('question')->assertSet('report', null);
        }
        $page->assertSee('Groq usage limit')->assertDontSee('private upstream message');
        $this->assertDatabaseHas('products', ['sku' => 'A_1', 'quantity' => 2]);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_connection_errors_and_malformed_tool_calls_do_not_render_reports(): void
    {
        $this->signIn();
        $invalid = $this->plan('overview');
        $invalid['choices'][0]['message']['tool_calls'][0]['function']['arguments'] = '{';
        $multiple = $this->plan('overview');
        $multiple['choices'][0]['message']['tool_calls'][] = $multiple['choices'][0]['message']['tool_calls'][0];
        Http::fakeSequence()->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'made-up total']]]])
            ->push($invalid)->push($multiple)->pushFailedConnection();

        $page = Livewire::test(self::PAGE)->set('question', 'Show stock totals');
        foreach (range(1, 3) as $attempt) {
            $page->call('ask')->assertHasErrors('question')->assertSet('report', null)->assertDontSee('made-up total');
        }
        $page->call('ask')->assertHasErrors('question')->assertSee('Could not reach Groq')->assertSet('report', null);
    }

    public function test_setup_validation_and_local_limits_prevent_paid_requests(): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::response($this->plan('overview'))]);
        config(['services.groq.key' => '', 'services.groq.daily_questions' => 1]);
        $page = Livewire::test(self::PAGE)->set('question', '   ')->call('ask')->assertHasErrors('question')
            ->set('question', 'Show totals')->call('ask')->assertSee('GROQ_API_KEY');
        Http::assertNothingSent();
        config(['services.groq.key' => 'test-key']);
        $page->call('ask')->assertHasNoErrors()->call('ask')->assertHasErrors('question')->assertSee('daily question limit');
        Http::assertSentCount(1);
    }
}
