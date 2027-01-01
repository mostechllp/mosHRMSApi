<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Subscriptions\Mail\SubscriptionMail;
use App\Modules\Subscriptions\Models\Client;
use App\Modules\Subscriptions\Models\Plan;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SubscriptionModuleTest extends TestCase
{
    private const API = '/api/admin/subscriptions/';

    private object $migration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\TrackAccountsReportVisit::class);

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id');
            $table->string('username');
            $table->string('email');
            $table->string('password');
            $table->string('status');
            $table->timestamps();
            $table->softDeletes();
        });
        // Read by the app-wide view composer when an email is rendered.
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id');
            $table->morphs('notifiable');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        $this->migration = require app_path('Modules/Subscriptions/database/migrations/2026_12_31_000001_create_subscription_module_tables.php');
        $this->migration->up();

        DB::table('roles')->insert([['name' => 'Super Admin'], ['name' => 'Employee']]);
        $this->actingAs($this->user(1), 'api');
        $this->travelTo('2026-12-31 06:00:00');
        Mail::fake();
        Storage::fake('private');
    }

    private function user(int $role): User
    {
        return User::create([
            'role_id' => $role, 'username' => "user{$role}", 'email' => "u{$role}@test.dev", 'password' => 'secret', 'status' => 'active',
        ]);
    }

    private function plan(string $name = 'Basic', string $cycle = 'monthly', float $price = 999): Plan
    {
        return Plan::create(['name' => $name, 'billing_cycle' => $cycle, 'price' => $price, 'employee_limit' => 25]);
    }

    private function client(string $name = 'Acme', ?string $email = 'acme@test.dev'): Client
    {
        return Client::create(['name' => $name, 'email' => $email]);
    }

    private function assign(Client $client, Plan $plan, string $start, string $payment = 'approved', array $extra = [])
    {
        return $this->postJson(self::API . 'assignments', $extra + [
            'client_id' => $client->id, 'plan_id' => $plan->id, 'start_date' => $start, 'payment_status' => $payment,
        ]);
    }

    private function state(Client $client): array
    {
        return $this->getJson(self::API . "clients/{$client->id}")->assertOk()->json('data');
    }

    public function test_only_active_configured_roles_have_access(): void
    {
        $this->actingAs($this->user(2), 'api')->getJson(self::API . 'dashboard')->assertForbidden();

        config(['subscriptions.roles' => ['Super Admin', 'Employee']]);
        $this->getJson(self::API . 'dashboard')->assertOk();

        auth('api')->user()->update(['status' => 'inactive']);
        $this->getJson(self::API . 'dashboard')->assertForbidden();
    }

    public function test_guests_are_rejected(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson(self::API . 'dashboard')->assertUnauthorized();
    }

    public function test_plans_are_unique_per_cycle_and_edits_do_not_change_sold_periods(): void
    {
        $body = ['name' => 'Pro', 'billing_cycle' => 'monthly', 'price' => 2499, 'employee_limit' => 100];
        $id = $this->postJson(self::API . 'plans', $body)->assertCreated()
            ->assertJsonPath('data.display_name', 'Monthly Pro')->assertJsonPath('data.status', 'active')->json('data.id');
        $this->postJson(self::API . 'plans', $body)->assertUnprocessable();
        $this->postJson(self::API . 'plans', ['billing_cycle' => 'yearly'] + $body)->assertCreated();

        $client = $this->client();
        $this->assign($client, Plan::find($id), '2026-12-31');
        $this->putJson(self::API . "plans/{$id}", ['employee_limit' => 5, 'status' => 'inactive'] + $body)->assertOk();

        $this->assertSame(100, $this->state($client)['employee_limit']);
        $this->assertCount(1, $this->getJson(self::API . 'plans?billing_cycle=yearly')->json('data'));
        $this->assign($this->client('Other'), Plan::find($id), '2026-12-31')->assertJsonValidationErrors('plan_id');
    }

    public function test_assigning_calculates_dates_and_amount_and_notifies(): void
    {
        $this->assign($this->client(), $this->plan(), '2026-12-31', 'pending', ['discount' => 99, 'notify_client' => true])
            ->assertCreated()
            ->assertJsonPath('data.end_date', '2027-01-30')
            ->assertJsonPath('data.final_amount', 900)
            ->assertJsonPath('data.grace_days', 7)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.client_notified', true);

        Mail::assertSent(SubscriptionMail::class, fn ($mail) => $mail->hasTo('acme@test.dev')
            && str_contains($mail->render(), 'Monthly Basic'));
    }

    public function test_invalid_assignments_are_rejected(): void
    {
        $client = $this->client();
        $plan = $this->plan();

        $this->assign($client, $plan, '2026-12-31', 'pending', ['discount' => 1000])->assertJsonValidationErrors('discount');
        $this->assign($client, $plan, '2026-12-31', 'pending', ['billing_cycle' => 'yearly'])->assertJsonValidationErrors('billing_cycle');
        $this->assertDatabaseCount('subscriptions', 0);

        $this->assign($client, $plan, '2026-12-31')->assertCreated();
        $this->assign($client, $plan, '2027-01-30')->assertJsonValidationErrors('start_date');
        $this->assign($client, $plan, '2027-01-31')->assertCreated();
    }

    public function test_approval_activates_and_can_happen_only_once(): void
    {
        $client = $this->client();
        $this->assign($client, $this->plan(), '2026-12-31', 'pending', ['transaction_reference' => 'UPI1']);
        $this->assertSame('pending', $this->state($client)['status']);

        $this->postJson(self::API . 'payments/1/approve')->assertOk()->assertJsonPath('data.reviewer.username', 'user1');
        $this->assertSame('expiring', $this->state($client)['status']);
        $this->postJson(self::API . 'payments/1/reject', ['remarks' => 'x'])->assertUnprocessable();
        $this->assertSame('expiring', $this->state($client)['status']);
    }

    public function test_rejected_payment_can_be_resubmitted_and_references_are_not_reused(): void
    {
        $client = $this->client();
        $plan = $this->plan();
        $this->assign($client, $plan, '2026-12-31', 'pending', ['transaction_reference' => 'UPI1']);
        $this->postJson(self::API . 'payments/1/reject')->assertJsonValidationErrors('remarks');
        $this->postJson(self::API . 'payments/1/reject', ['remarks' => 'Not received'])->assertOk();
        $this->assertSame('none', $this->state($client)['status']);

        $this->postJson(self::API . 'assignments/1/payment', ['transaction_reference' => 'UPI2'])->assertOk()
            ->assertJsonPath('data.id', 2);
        $this->assign($this->client('Other'), $plan, '2026-12-31', 'pending', ['transaction_reference' => 'UPI2'])
            ->assertJsonValidationErrors('transaction_reference');

        $this->postJson(self::API . 'payments/2/approve')->assertOk();
        $this->postJson(self::API . 'assignments/1/payment', [])->assertUnprocessable();

        $rows = $this->getJson(self::API . 'renewals')->assertOk()->json('data.data');
        $this->assertSame(['approved', 'rejected'], array_column($rows, 'decision'));
        $this->assertSame(['2026-12-31', null], array_column($rows, 'valid_from'));
        $this->assertCount(1, $this->getJson(self::API . 'renewals?decision=rejected&search=acme&date_from=2026-12-31&date_to=2026-12-31')->json('data.data'));
        $this->assertCount(0, $this->getJson(self::API . 'renewals?date_from=2027-01-01')->json('data.data'));
    }

    public function test_drafts_stay_out_of_lists_until_assigned(): void
    {
        $client = $this->client();
        $plan = $this->plan();
        $this->assign($client, $plan, '2026-12-31', 'approved', ['save_as_draft' => true, 'notify_client' => true])
            ->assertCreated()->assertJsonPath('data.status', 'draft');
        Mail::assertNothingSent();
        $this->assertSame('none', $this->state($client)['status']);
        $this->assertSame(0, $this->getJson(self::API . 'payments')->json('data.payments.total'));

        $body = ['client_id' => $client->id, 'plan_id' => $plan->id, 'start_date' => '2026-12-31', 'payment_status' => 'approved'];
        $this->putJson(self::API . 'assignments/1', $body)->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertDatabaseCount('subscription_payments', 1);
        $this->putJson(self::API . 'assignments/1', $body)->assertUnprocessable();
        $this->deleteJson(self::API . 'assignments/1')->assertUnprocessable();

        $this->assign($client, $plan, '2027-06-01', 'pending', ['save_as_draft' => true]);
        $this->deleteJson(self::API . 'assignments/2')->assertOk();
        $this->assertDatabaseCount('subscription_payments', 1);
    }

    public function test_statuses_follow_the_dates(): void
    {
        $client = $this->client();
        $yearly = $this->plan('Pro', 'yearly');
        $this->assign($client, $yearly, '2026-01-06'); // ends 2027-01-05

        $this->assertSame(['expiring', 5], [$this->state($client)['status'], $this->state($client)['days_left']]);

        $dates = ['2026-12-06 06:00' => 'expiring', '2026-12-05 06:00' => 'active', '2027-01-05 06:00' => 'expiring',
            '2027-01-06 06:00' => 'grace', '2027-01-12 06:00' => 'grace', '2027-01-13 06:00' => 'expired',
            '2027-01-05 19:00' => 'grace']; // already 6 Jan in India
        foreach ($dates as $now => $expected) {
            $this->travelTo($now);
            $this->assertSame($expected, $this->state($client)['status'], $now);
        }
    }

    public function test_a_following_renewal_extends_validity_but_a_later_one_does_not(): void
    {
        $yearly = $this->plan('Pro', 'yearly');
        $client = $this->client();
        $this->assign($client, $yearly, '2026-01-06');
        $this->assign($client, $yearly, '2027-01-06');
        $state = $this->state($client);
        $this->assertSame(['active', '2028-01-05', '2027-01-05'], [$state['status'], $state['valid_until'], $state['end_date']]);

        $gap = $this->client('Gap');
        $this->assign($gap, $yearly, '2026-01-06');
        $this->assign($gap, $yearly, '2027-03-01');
        $this->assertSame('2027-01-05', $this->state($gap)['valid_until']);
    }

    public function test_save_validity_edits_the_current_period_or_adds_the_next(): void
    {
        $client = $this->client();
        $plan = $this->plan('Pro', 'yearly');
        $url = self::API . "clients/{$client->id}/validity";
        $this->assign($client, $plan, '2026-01-06');

        $this->putJson($url, ['plan_id' => $plan->id, 'start_date' => '2027-01-02', 'end_date' => '2028-01-01'])
            ->assertJsonValidationErrors('start_date');
        $this->putJson($url, ['plan_id' => $plan->id, 'start_date' => '2026-01-06', 'end_date' => '2027-01-10'])
            ->assertOk()->assertJsonPath('data.valid_until', '2027-01-10');
        $this->assertDatabaseCount('subscriptions', 1);
        $this->putJson($url, ['plan_id' => $plan->id, 'start_date' => '2027-01-11', 'end_date' => '2028-01-10'])
            ->assertOk()->assertJsonPath('data.valid_until', '2028-01-10')->assertJsonPath('data.status', 'active');
        $this->assertDatabaseCount('subscriptions', 2);

        // History keeps the period that was paid for.
        $this->assertSame('2027-01-05', $this->getJson(self::API . 'renewals')->json('data.data.0.valid_to'));
    }

    public function test_suspend_filter_and_dashboard(): void
    {
        $yearly = $this->plan('Pro', 'yearly');
        foreach (['Acme' => '2026-01-06', 'Orbit' => '2026-08-15', 'Hill' => '2025-12-03', 'Verdant' => '2025-12-29'] as $name => $start) {
            $this->assign($this->client($name), $yearly, $start);
        }
        $this->assign($this->client('New'), $yearly, '2026-12-31', 'pending');

        $data = $this->getJson(self::API . 'dashboard')->assertOk()->json('data');
        $this->assertSame(['active_clients' => 3, 'expiring_in_30_days' => 1, 'expired' => 1, 'pending_payments' => 1], $data['summary']);
        $this->assertSame(['Verdant', 'Acme'], array_column($data['upcoming_expirations'], 'client'));
        $this->assertSame(0, $data['upcoming_expirations'][0]['days_left']);

        $list = $this->getJson(self::API . 'clients?status=expired&search=hi')->assertOk()->json('data');
        $this->assertSame([1, 'Hill'], [$list['total'], $list['data'][0]['client']]);

        $this->postJson(self::API . 'clients/2/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->assertSame(2, $this->getJson(self::API . 'dashboard')->json('data.summary.active_clients'));
        $this->postJson(self::API . 'clients/2/resume')->assertOk()->assertJsonPath('data.status', 'active');
    }

    public function test_screenshots_and_exports(): void
    {
        $client = $this->client('=cmd()');
        $this->post(self::API . 'assignments', [
            'client_id' => $client->id, 'plan_id' => $this->plan()->id, 'start_date' => '2026-12-31', 'payment_status' => 'pending',
            'screenshot' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $payment = $this->getJson(self::API . 'payments?status=pending')->assertOk()
            ->assertJsonPath('data.summary.pending', 1)->json('data.payments.data.0');
        $this->assertTrue($payment['has_screenshot']);
        $this->assertArrayNotHasKey('screenshot_path', $payment);
        $this->get(self::API . 'payments/1/screenshot')->assertOk();
        $this->assertStringContainsString("'=cmd()", $this->get(self::API . 'payments/export')->assertOk()->streamedContent());

        $this->postJson(self::API . 'payments/1/approve');
        $this->assertStringContainsString('2026-12-31', $this->get(self::API . 'renewals/export')->assertOk()->streamedContent());
    }

    public function test_settings_are_saved_and_used_as_defaults(): void
    {
        $this->getJson(self::API . 'settings')->assertOk()
            ->assertJsonPath('data.grace_days', 7)->assertJsonPath('data.reminder_days', [30, 7, 1]);
        $this->assertDatabaseCount('subscription_settings', 0);

        $this->putJson(self::API . 'settings', ['upi_id' => 'pay@bank', 'grace_days' => 3, 'reminder_days' => [1, 15], 'disable_payroll' => true])
            ->assertOk()->assertJsonPath('data.reminder_days', [15, 1])->assertJsonPath('data.disable_payroll', true);
        $this->putJson(self::API . 'settings', ['payee_name' => 'Us'])->assertOk()->assertJsonPath('data.upi_id', 'pay@bank');
        $this->assertDatabaseCount('subscription_settings', 1);
        $this->getJson(self::API . 'settings/qr-code')->assertNotFound();
        $this->getJson(self::API . 'assignments/form-options')->assertOk()->assertJsonPath('data.default_grace_days', 3);
    }

    public function test_reminders_are_sent_once_on_the_configured_day(): void
    {
        $yearly = $this->plan('Pro', 'yearly');
        $this->assign($this->client('Due'), $yearly, '2026-01-08'); // 7 days left
        $this->assign($this->client('Not due'), $yearly, '2026-01-09');

        $this->artisan('subscriptions:send-reminders')->assertSuccessful();
        $this->artisan('subscriptions:send-reminders')->assertSuccessful();
        Mail::assertSentCount(1);
    }

    public function test_clients_validation_and_rollback(): void
    {
        $id = $this->postJson(self::API . 'clients', ['name' => 'Acme', 'domain' => 'hrms.acme.com'])->assertCreated()->json('data.client_id');
        $this->postJson(self::API . 'clients', ['name' => 'Acme'])->assertUnprocessable();
        $this->putJson(self::API . "clients/{$id}", ['name' => 'Acme', 'domain' => 'https://x'])->assertJsonValidationErrors('domain');
        $this->putJson(self::API . "clients/{$id}", ['name' => 'Acme Ltd'])->assertOk();
        $this->getJson(self::API . 'clients/99')->assertNotFound();

        $this->migration->down();
        $this->assertFalse(Schema::hasTable('subscriptions'));
    }
}
