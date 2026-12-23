<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminMerchantDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function paidOrder(User $merchant, string $reference, string $environment, int $amount): Order
    {
        $order = $merchant->orders()->make([
            'order_no' => $reference,
            'client_order_id' => $reference,
            'amount' => $amount,
            'status' => Order::PAID,
        ]);
        $order->environment = $environment;
        $order->paid_at = now();
        $order->save();

        return $order;
    }

    public function test_preview_requires_an_admin_session_and_recent_password_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $merchant = User::factory()->create();
        $order = $this->paidOrder($merchant, 'ORD-TEST', Order::SANDBOX, 1);
        $urls = [
            route('admin.merchants.dashboard', $merchant),
            route('admin.merchants.subscription', $merchant),
            route('admin.merchants.orders', $merchant),
            route('admin.merchants.orders.show', [$merchant, $order]),
        ];

        foreach ($urls as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        $this->actingAs($merchant);
        foreach ($urls as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->actingAs($admin);
        foreach ($urls as $url) {
            $this->get($url)->assertRedirect(route('password.confirm'));
        }

        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach (['dashboard', 'subscription', 'orders'] as $page) {
            $this->get(route('admin.merchants.'.$page, $admin))->assertNotFound();
        }
    }

    public function test_admin_can_browse_one_merchants_dashboard_subscription_and_orders_in_both_environments(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $merchant = User::factory()->create(['business_name' => 'Lotus Shop', 'subscription_ends_at' => now()->addDays(28)]);
        $other = User::factory()->create();
        $live = $this->paidOrder($merchant, 'ORD-LOTUS-LIVE', Order::LIVE, 138);
        $test = $this->paidOrder($merchant, 'ORD-LOTUS-TEST', Order::SANDBOX, 19);
        $foreign = $this->paidOrder($other, 'ORD-FOREIGN', Order::LIVE, 91);
        $own = $this->paidOrder($admin, 'ORD-OPERATOR', Order::LIVE, 30);

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('admin.merchants'))->assertOk()->assertSee(route('admin.merchants.dashboard', $merchant));

        foreach ([[$live, $test], [$test, $live]] as [$order, $excluded]) {
            $parameters = ['merchant' => $merchant, 'environment' => $order->environment];
            $dashboard = $this->get(route('admin.merchants.dashboard', $parameters))->assertOk()
                ->assertSee('Lotus Shop')->assertSee('Read-only preview')->assertSee('Your SaaS plan')
                ->assertSee('Getting started')->assertSee('Recent orders')->assertSee($order->order_no)
                ->assertDontSee($excluded->order_no)->assertDontSee($foreign->order_no)->assertDontSee($own->order_no)
                ->assertSee(route('admin.merchants.orders', $parameters))
                ->assertSee(route('admin.merchants.subscription', $parameters))
                ->assertDontSee(route('orders.create'))->assertDontSee(route('settings'));
            $this->assertEquals($order->amount, $dashboard->viewData('stats')['total_amount']);
            $this->assertEquals($order->amount, $dashboard->viewData('weekTotal'));
            $this->assertSame(1, $dashboard->viewData('monthOrders'));

            $detail = route('admin.merchants.orders.show', [$merchant, $order]);
            $this->get(route('admin.merchants.orders', $parameters + ['status' => 'paid']))->assertOk()
                ->assertSee($detail)->assertSee($order->order_no)->assertDontSee($excluded->order_no)
                ->assertDontSee($foreign->order_no)->assertDontSee($own->order_no)->assertDontSee(route('orders.create'));
            $this->get($detail)->assertOk()->assertSee('Read-only preview')
                ->assertSee(route('admin.merchants.orders', $parameters))->assertDontSee('Open checkout')
                ->assertViewHas('readOnly', true);
            $this->get(route('admin.merchants.subscription', $parameters))->assertOk()
                ->assertSee('Plan usage')->assertSee($merchant->subscription_ends_at->copy()->utc()->format('d M Y'))
                ->assertSee(route('admin.merchants.dashboard', $parameters))->assertDontSee('View plans and pay');
        }

        $this->get(route('admin.merchants.orders.show', [$merchant, $foreign]))->assertNotFound();
        $this->get(route('admin.merchants.orders', ['merchant' => $merchant, 'q' => $foreign->order_no]))
            ->assertOk()->assertSee('No orders yet')->assertDontSee('Create payment link');
        $this->assertAuthenticatedAs($admin);
        $this->get(route('dashboard'))->assertOk()->assertSee($own->order_no)->assertDontSee($live->order_no);
    }

    public function test_personal_dashboard_ignores_merchant_query_parameters_and_keeps_merchant_actions(): void
    {
        $merchant = User::factory()->create();
        $other = User::factory()->create();
        $order = $this->paidOrder($other, 'ORD-PRIVATE', Order::LIVE, 50);

        $this->actingAs($merchant);
        foreach (['dashboard', 'orders.index'] as $page) {
            $this->get(route($page, ['merchant' => $other->id]))->assertOk()
                ->assertSee(route('orders.create'))->assertSee('No orders yet')
                ->assertDontSee('Read-only preview')->assertDontSee($order->order_no);
        }
        $this->get(route('subscription', ['merchant' => $other->id]))->assertOk()->assertSee('View plans and pay');
    }
}
