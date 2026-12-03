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
}
