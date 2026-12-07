<?php

namespace Tests\Feature;

use App\Models\AccountsBankAccount;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountsBankAccountApiTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected Company $company;
    protected User $user;
    protected User $coWorker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::create(['name' => 'Mos Org']);
        $this->company = Company::create([
            'organization_id' => $this->organization->id,
            'name' => 'Mos Tech',
        ]);

        $this->user = User::factory()->create([
            'company_id' => $this->company->id,
        ]);

        $this->coWorker = User::factory()->create([
            'company_id' => $this->company->id,
        ]);
    }

    public function test_store_creates_bank_account_with_users_and_primary_flag(): void
    {
        $payload = [
            'account_type' => 'bank',
            'account_name' => 'HDFC Operating Account',
            'account_code' => 'BANK-001',
            'currency' => 'INR',
            'account_number' => '50200012345678',
            'bank_name' => 'HDFC Bank',
            'ifsc' => 'HDFC0001234',
            'user_ids' => [$this->user->id, $this->coWorker->id],
            'description' => 'Primary business operating account',
            'is_primary' => true,
        ];

        $response = $this->actingAs($this->user, 'api')
            ->postJson('/api/admin/accounts/banking/accounts', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.account_type', 'bank')
            ->assertJsonPath('data.account_name', 'HDFC Operating Account')
            ->assertJsonPath('data.is_primary', true)
            ->assertJsonCount(2, 'data.users');

        $this->assertDatabaseHas('accounts_bank_accounts', [
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'HDFC Operating Account',
            'ifsc' => 'HDFC0001234',
            'is_primary' => true,
        ]);

        $bankAccountId = $response->json('data.id');
        $this->assertDatabaseHas('accounts_bank_account_users', [
            'bank_account_id' => $bankAccountId,
            'user_id' => $this->coWorker->id,
        ]);
    }

    public function test_store_credit_card_as_primary_resets_previous_primary_account(): void
    {
        $existingPrimary = AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'Old Primary Bank',
            'currency' => 'INR',
            'is_primary' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->postJson('/api/accounts/banking/accounts', [
                'accountType' => 'Credit Card',
                'accountName' => 'Corporate Amex',
                'currency' => 'INR',
                'isPrimary' => true,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.account_type', 'credit_card')
            ->assertJsonPath('data.is_primary', true);

        $this->assertFalse((bool) $existingPrimary->fresh()->is_primary);
    }

    public function test_store_validates_required_fields_and_description_length(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->postJson('/api/admin/accounts/banking/accounts', [
                'account_type' => 'invalid_type',
                'description' => str_repeat('a', 501),
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'account_type',
                'account_name',
                'currency',
                'description',
            ]);
    }

    public function test_index_lists_company_accounts_with_filters_and_search(): void
    {
        $otherOrg = Organization::create(['name' => 'Other Org']);
        $otherCompany = Company::create([
            'organization_id' => $otherOrg->id,
            'name' => 'Other Tech',
        ]);

        AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'HDFC Operating',
            'bank_name' => 'HDFC Bank',
            'currency' => 'INR',
            'is_primary' => true,
            'is_active' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'credit_card',
            'account_name' => 'Corporate Visa',
            'bank_name' => 'ICICI Bank',
            'currency' => 'USD',
            'is_primary' => false,
            'is_active' => false,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        AccountsBankAccount::create([
            'company_id' => $otherCompany->id,
            'account_type' => 'bank',
            'account_name' => 'Foreign Company Account',
            'currency' => 'INR',
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/admin/accounts/banking/accounts?account_type=bank&search=HDFC');

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.account_name', 'HDFC Operating');

        $inactiveResponse = $this->actingAs($this->user, 'api')
            ->getJson('/api/accounts/banking/accounts?is_active=false');

        $inactiveResponse->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.account_name', 'Corporate Visa');
    }

    public function test_show_returns_single_account_and_404_for_other_company(): void
    {
        $account = AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'SBI Current',
            'currency' => 'INR',
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);
        $account->users()->sync([$this->user->id]);

        $otherOrg = Organization::create(['name' => 'Other Org']);
        $otherCompany = Company::create([
            'organization_id' => $otherOrg->id,
            'name' => 'Other Tech',
        ]);
        $otherAccount = AccountsBankAccount::create([
            'company_id' => $otherCompany->id,
            'account_type' => 'bank',
            'account_name' => 'Hidden Account',
            'currency' => 'INR',
        ]);

        $this->actingAs($this->user, 'api')
            ->getJson("/api/admin/accounts/banking/accounts/{$account->id}")
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.account_name', 'SBI Current')
            ->assertJsonCount(1, 'data.users');

        $this->actingAs($this->user, 'api')
            ->getJson("/api/admin/accounts/banking/accounts/{$otherAccount->id}")
            ->assertStatus(404);
    }

    public function test_update_put_and_patch_updates_fields_users_and_primary_flag(): void
    {
        $first = AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'Primary Bank',
            'currency' => 'INR',
            'is_primary' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $second = AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'Secondary Bank',
            'currency' => 'INR',
            'is_primary' => false,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $putResponse = $this->actingAs($this->user, 'api')
            ->putJson("/api/admin/accounts/banking/accounts/{$second->id}", [
                'account_type' => 'credit_card',
                'account_name' => 'Updated Corporate Card',
                'currency' => 'usd',
                'ifsc' => 'icic0000123',
                'user_ids' => [$this->coWorker->id],
                'is_primary' => true,
            ]);

        $putResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.account_type', 'credit_card')
            ->assertJsonPath('data.account_name', 'Updated Corporate Card')
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.ifsc', 'ICIC0000123')
            ->assertJsonPath('data.is_primary', true)
            ->assertJsonCount(1, 'data.users');

        $this->assertFalse((bool) $first->fresh()->is_primary);

        $patchResponse = $this->actingAs($this->user, 'api')
            ->patchJson("/api/admin/accounts/bank-accounts/{$second->id}", [
                'accountName' => 'Patched Card Name',
                'isActive' => false,
            ]);

        $patchResponse->assertStatus(200)
            ->assertJsonPath('data.account_name', 'Patched Card Name')
            ->assertJsonPath('data.is_active', false);
    }

    public function test_update_status_and_set_primary_endpoints(): void
    {
        $first = AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'First Bank',
            'currency' => 'INR',
            'is_primary' => true,
            'is_active' => true,
        ]);

        $second = AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'Second Bank',
            'currency' => 'INR',
            'is_primary' => false,
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'api')
            ->patchJson("/api/admin/accounts/banking/accounts/{$second->id}/status", [
                'is_active' => false,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);

        $this->actingAs($this->user, 'api')
            ->patchJson("/api/admin/accounts/banking/accounts/{$second->id}/primary")
            ->assertStatus(200)
            ->assertJsonPath('data.is_primary', true);

        $this->assertFalse((bool) $first->fresh()->is_primary);
    }

    public function test_destroy_soft_deletes_bank_account(): void
    {
        $account = AccountsBankAccount::create([
            'company_id' => $this->company->id,
            'account_type' => 'bank',
            'account_name' => 'Disposable Account',
            'currency' => 'INR',
        ]);

        $this->actingAs($this->user, 'api')
            ->deleteJson("/api/admin/accounts/banking/accounts/{$account->id}")
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->assertSoftDeleted('accounts_bank_accounts', [
            'id' => $account->id,
        ]);

        $this->actingAs($this->user, 'api')
            ->getJson("/api/admin/accounts/banking/accounts/{$account->id}")
            ->assertStatus(404);
    }
}
