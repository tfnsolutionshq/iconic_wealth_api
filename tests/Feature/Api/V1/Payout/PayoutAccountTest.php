<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Payout;

use App\Enums\PayoutAccountChangeStatus;
use App\Models\AuditLog;
use App\Models\PayoutBankAccount;
use App\Models\PayoutBankAccountChangeRequest;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PayoutAccountTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL = '/api/v1/payout-account';

    private const ADMIN_BASE_URL = '/api/v1/admin/payout-accounts/change-requests';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function member(): User
    {
        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    private function admin(): User
    {
        $admin = User::factory()->staff()->create();
        $admin->assignRole(Roles::ADMIN);

        return $admin;
    }

    private function superAdmin(): User
    {
        $admin = User::factory()->staff()->create();
        $admin->assignRole(Roles::SUPER_ADMIN);

        return $admin;
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test-token', ['*'])->plainTextToken;
    }

    private function authed(User $user): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($user));
    }

    private function fakePaystackResolve(
        string $accountNumber = '0123456789',
        string $accountName = 'FATIMA ABUBAKAR',
        string $bankCode = '058',
        bool $success = true
    ): void {
        Http::fake([
            'https://api.paystack.co/bank/resolve*' => $success
                ? Http::response([
                    'status' => true,
                    'message' => 'Account number resolved',
                    'data' => [
                        'account_number' => $accountNumber,
                        'account_name' => $accountName,
                        'bank_id' => 9,
                    ],
                ], 200)
                : Http::response([
                    'status' => false,
                    'message' => 'Could not resolve account name. Check parameters or try again.',
                ], 422),
            'https://api.paystack.co/bank*' => Http::response([
                'status' => true,
                'message' => 'Banks retrieved',
                'data' => [
                    [
                        'name' => 'Guaranty Trust Bank',
                        'code' => '058',
                        'active' => true,
                    ],
                    [
                        'name' => 'Zenith Bank',
                        'code' => '057',
                        'active' => true,
                    ],
                ],
            ], 200),
        ]);
    }

    // -------------------------------------------------------------------------
    // Bank verification & Bank list
    // -------------------------------------------------------------------------

    public function test_member_can_resolve_account_name_via_paystack(): void
    {
        $this->fakePaystackResolve('0123456789', 'FATIMA ABUBAKAR', '058');
        $member = $this->member();

        $this->authed($member)
            ->postJson(self::BASE_URL.'/verify', [
                'bank_code' => '058',
                'account_number' => '0123456789',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.bank_code', '058')
            ->assertJsonPath('data.bank_name', 'Guaranty Trust Bank')
            ->assertJsonPath('data.account_number', '0123456789')
            ->assertJsonPath('data.account_name', 'FATIMA ABUBAKAR');
    }

    public function test_resolve_account_fails_when_paystack_cannot_resolve(): void
    {
        $this->fakePaystackResolve(success: false);
        $member = $this->member();

        $this->authed($member)
            ->postJson(self::BASE_URL.'/verify', [
                'bank_code' => '058',
                'account_number' => '9999999999',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code.0', 'bank_account_verification_failed');
    }

    public function test_resolve_account_gracefully_bypasses_paystack_test_mode_daily_limit_in_dev(): void
    {
        Http::fake([
            'https://api.paystack.co/bank/resolve*' => Http::response([
                'status' => false,
                'message' => 'Test mode daily limit of 3 live bank resolves exceeded. Use test bank codes 001 or upgrade to live mode.',
            ], 422),
            'https://api.paystack.co/bank*' => Http::response([
                'status' => true,
                'data' => [
                    ['name' => 'Guaranty Trust Bank', 'code' => '058', 'active' => true],
                ],
            ], 200),
        ]);

        $member = $this->member();

        $this->authed($member)
            ->postJson(self::BASE_URL.'/verify', [
                'bank_code' => '058',
                'account_number' => '0123456789',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.account_name', 'TEST VERIFIED ACCOUNT');
    }

    public function test_verification_can_be_disabled_via_config(): void
    {
        config(['services.paystack.verify_accounts' => false]);

        $member = $this->member();

        $this->authed($member)
            ->postJson(self::BASE_URL.'/verify', [
                'bank_code' => '058',
                'account_number' => '0123456789',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.account_name', 'TEST VERIFIED ACCOUNT');
    }

    public function test_resolve_account_requires_ten_digit_account_number(): void
    {
        $member = $this->member();

        $this->authed($member)
            ->postJson(self::BASE_URL.'/verify', [
                'bank_code' => '058',
                'account_number' => '12345',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['account_number']);
    }

    public function test_member_can_retrieve_supported_banks(): void
    {
        $this->fakePaystackResolve();
        $member = $this->member();

        $response = $this->authed($member)
            ->getJson(self::BASE_URL.'/banks')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotEmpty($response->json('data'));
    }

    // -------------------------------------------------------------------------
    // Member Payout Account Setup
    // -------------------------------------------------------------------------

    public function test_member_can_set_up_payout_bank_account(): void
    {
        $this->fakePaystackResolve('0123456789', 'FATIMA ABUBAKAR', '058');
        $member = $this->member();

        $response = $this->authed($member)
            ->postJson(self::BASE_URL, [
                'bank_code' => '058',
                'account_number' => '0123456789',
            ])
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.bank_code', '058')
            ->assertJsonPath('data.bank_name', 'Guaranty Trust Bank')
            ->assertJsonPath('data.account_number', '0123456789')
            ->assertJsonPath('data.account_name', 'FATIMA ABUBAKAR')
            ->assertJsonPath('data.is_active', true);

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            (string) $response->json('data.id')
        );

        $this->assertDatabaseHas('payout_bank_accounts', [
            'user_id' => $member->id,
            'bank_code' => '058',
            'account_number' => '0123456789',
            'account_name' => 'FATIMA ABUBAKAR',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $member->id,
            'action' => 'payout_account.setup',
        ]);
    }

    public function test_setting_up_the_first_bank_account_does_not_pause_withdrawals(): void
    {
        $this->fakePaystackResolve('0123456789', 'FATIMA ABUBAKAR', '058');
        $member = $this->member();

        $this->authed($member)
            ->postJson(self::BASE_URL, ['bank_code' => '058', 'account_number' => '0123456789'])
            ->assertStatus(201);

        $this->assertNull($member->fresh()->securityHoldEndsAt());
    }

    public function test_member_cannot_set_up_payout_account_twice(): void
    {
        $this->fakePaystackResolve();
        $member = $this->member();

        PayoutBankAccount::factory()->create([
            'user_id' => $member->id,
        ]);

        $this->authed($member)
            ->postJson(self::BASE_URL, [
                'bank_code' => '058',
                'account_number' => '0123456789',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code.0', 'payout_account_already_exists');
    }

    public function test_member_can_view_current_payout_account(): void
    {
        $member = $this->member();

        // Not set up yet
        $this->authed($member)
            ->getJson(self::BASE_URL)
            ->assertOk()
            ->assertJsonPath('data.account', null)
            ->assertJsonPath('data.pending_change_request', null);

        // Created account
        $account = PayoutBankAccount::factory()->create([
            'user_id' => $member->id,
            'account_number' => '0123456789',
        ]);

        $this->authed($member)
            ->getJson(self::BASE_URL)
            ->assertOk()
            ->assertJsonPath('data.account.id', $account->id)
            ->assertJsonPath('data.account.masked_account_number', '******6789');
    }

    // -------------------------------------------------------------------------
    // Payout Account Change Request
    // -------------------------------------------------------------------------

    public function test_member_can_request_payout_account_change(): void
    {
        $this->fakePaystackResolve('2001234567', 'FATIMA ABUBAKAR', '057');
        $member = $this->member();

        $account = PayoutBankAccount::factory()->create([
            'user_id' => $member->id,
            'bank_code' => '058',
            'bank_name' => 'Guaranty Trust Bank',
            'account_number' => '0123456789',
            'account_name' => 'FATIMA ABUBAKAR',
        ]);

        $response = $this->authed($member)
            ->postJson(self::BASE_URL.'/change-requests', [
                'account_number' => '2001234567',
                'bank_code' => '057',
                'reason' => 'Changed my salary account to Zenith Bank.',
            ])
            ->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.current_account.account_number', '0123456789')
            ->assertJsonPath('data.new_account.account_number', '2001234567')
            ->assertJsonPath('data.new_account.bank_code', '057')
            ->assertJsonPath('data.new_account.account_name', 'FATIMA ABUBAKAR')
            ->assertJsonPath('data.reason', 'Changed my salary account to Zenith Bank.')
            ->assertJsonPath('data.status', 'pending');

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            (string) $response->json('data.id')
        );

        $this->assertDatabaseHas('payout_bank_account_change_requests', [
            'user_id' => $member->id,
            'new_account_number' => '2001234567',
            'status' => PayoutAccountChangeStatus::PENDING->value,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $member->id,
            'action' => 'payout_account.change_requested',
        ]);
    }

    public function test_change_request_defaults_to_current_bank_code_when_omitted(): void
    {
        $this->fakePaystackResolve('0987654321', 'FATIMA ABUBAKAR', '058');
        $member = $this->member();

        PayoutBankAccount::factory()->create([
            'user_id' => $member->id,
            'bank_code' => '058',
            'bank_name' => 'Guaranty Trust Bank',
            'account_number' => '0123456789',
        ]);

        $this->authed($member)
            ->postJson(self::BASE_URL.'/change-requests', [
                'account_number' => '0987654321',
                'reason' => 'Opened a new account number in the same GTBank.',
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.new_account.bank_code', '058');
    }

    public function test_cannot_request_change_if_member_has_no_payout_account(): void
    {
        $this->fakePaystackResolve();
        $member = $this->member();

        $this->authed($member)
            ->postJson(self::BASE_URL.'/change-requests', [
                'account_number' => '2001234567',
                'bank_code' => '057',
                'reason' => 'I want to add my account.',
            ])
            ->assertStatus(404)
            ->assertJsonPath('errors.code.0', 'payout_account_not_found');
    }

    public function test_cannot_request_change_with_identical_account_details(): void
    {
        $this->fakePaystackResolve();
        $member = $this->member();

        PayoutBankAccount::factory()->create([
            'user_id' => $member->id,
            'bank_code' => '058',
            'account_number' => '0123456789',
        ]);

        $this->authed($member)
            ->postJson(self::BASE_URL.'/change-requests', [
                'account_number' => '0123456789',
                'bank_code' => '058',
                'reason' => 'Same account number and same bank code.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'identical_payout_account');
    }

    public function test_cannot_have_multiple_pending_change_requests(): void
    {
        $this->fakePaystackResolve();
        $member = $this->member();

        $account = PayoutBankAccount::factory()->create(['user_id' => $member->id]);
        PayoutBankAccountChangeRequest::factory()->create([
            'user_id' => $member->id,
            'payout_bank_account_id' => $account->id,
            'status' => PayoutAccountChangeStatus::PENDING,
        ]);

        $this->authed($member)
            ->postJson(self::BASE_URL.'/change-requests', [
                'account_number' => '2001234567',
                'bank_code' => '057',
                'reason' => 'Another change request attempt.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'pending_payout_account_change_request_exists');
    }

    public function test_change_request_requires_a_reason(): void
    {
        $member = $this->member();
        PayoutBankAccount::factory()->create(['user_id' => $member->id]);

        $this->authed($member)
            ->postJson(self::BASE_URL.'/change-requests', [
                'account_number' => '2001234567',
                'reason' => '',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
    }

    public function test_member_can_list_their_change_requests_paginated_and_searchable(): void
    {
        $member = $this->member();
        $account = PayoutBankAccount::factory()->create(['user_id' => $member->id]);

        PayoutBankAccountChangeRequest::factory()->create([
            'user_id' => $member->id,
            'payout_bank_account_id' => $account->id,
            'reason' => 'First reason for testing search',
        ]);
        PayoutBankAccountChangeRequest::factory()->create([
            'user_id' => $member->id,
            'payout_bank_account_id' => $account->id,
            'reason' => 'Second reason unrelated',
        ]);

        $response = $this->authed($member)
            ->getJson(self::BASE_URL.'/change-requests?per_page=1&search=testing')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reason', 'First reason for testing search');

        $this->assertCount(1, $response->json('data'));
    }

    // -------------------------------------------------------------------------
    // Admin Review (Approve / Reject)
    // -------------------------------------------------------------------------

    public function test_admin_can_list_change_requests_paginated_and_filterable(): void
    {
        $member = $this->member();
        $account = PayoutBankAccount::factory()->create(['user_id' => $member->id]);
        $change = PayoutBankAccountChangeRequest::factory()->create([
            'user_id' => $member->id,
            'payout_bank_account_id' => $account->id,
            'status' => PayoutAccountChangeStatus::PENDING,
            'reason' => 'Corporate salary change',
        ]);

        $admin = $this->admin();

        $response = $this->authed($admin)
            ->getJson(self::ADMIN_BASE_URL.'?status=pending&search=Corporate')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $change->id);

        $this->assertCount(1, $response->json('data'));
    }

    public function test_member_cannot_access_admin_change_requests(): void
    {
        $member = $this->member();

        $this->authed($member)
            ->getJson(self::ADMIN_BASE_URL)
            ->assertStatus(403);
    }

    public function test_admin_can_view_single_change_request(): void
    {
        $member = $this->member();
        $account = PayoutBankAccount::factory()->create(['user_id' => $member->id]);
        $change = PayoutBankAccountChangeRequest::factory()->create([
            'user_id' => $member->id,
            'payout_bank_account_id' => $account->id,
        ]);

        $admin = $this->admin();

        $this->authed($admin)
            ->getJson(self::ADMIN_BASE_URL.'/'.$change->id)
            ->assertOk()
            ->assertJsonPath('data.id', $change->id)
            ->assertJsonPath('data.member.id', $member->id);
    }

    public function test_admin_can_approve_change_request_and_account_is_updated(): void
    {
        $member = $this->member();
        $account = PayoutBankAccount::factory()->create([
            'user_id' => $member->id,
            'bank_name' => 'Guaranty Trust Bank',
            'bank_code' => '058',
            'account_number' => '0123456789',
            'account_name' => 'FATIMA ABUBAKAR',
        ]);

        $change = PayoutBankAccountChangeRequest::factory()->create([
            'user_id' => $member->id,
            'payout_bank_account_id' => $account->id,
            'new_bank_name' => 'Zenith Bank',
            'new_bank_code' => '057',
            'new_account_number' => '2001234567',
            'new_account_name' => 'FATIMA BELLO ABUBAKAR',
            'status' => PayoutAccountChangeStatus::PENDING,
        ]);

        $admin = $this->admin();

        $this->authed($admin)
            ->postJson(self::ADMIN_BASE_URL.'/'.$change->id.'/approve')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reviewed_by.id', $admin->id);

        $account->refresh();
        $this->assertSame('Zenith Bank', $account->bank_name);
        $this->assertSame('057', $account->bank_code);
        $this->assertSame('2001234567', $account->account_number);
        $this->assertSame('FATIMA BELLO ABUBAKAR', $account->account_name);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'payout_account.change_approved',
        ]);
    }

    public function test_admin_can_reject_change_request_with_reason(): void
    {
        $member = $this->member();
        $account = PayoutBankAccount::factory()->create([
            'user_id' => $member->id,
            'bank_name' => 'Guaranty Trust Bank',
            'bank_code' => '058',
            'account_number' => '0123456789',
            'account_name' => 'FATIMA ABUBAKAR',
        ]);

        $change = PayoutBankAccountChangeRequest::factory()->create([
            'user_id' => $member->id,
            'payout_bank_account_id' => $account->id,
            'new_account_number' => '2001234567',
            'status' => PayoutAccountChangeStatus::PENDING,
        ]);

        $admin = $this->admin();

        $this->authed($admin)
            ->postJson(self::ADMIN_BASE_URL.'/'.$change->id.'/reject', [
                'reason' => 'The account name provided does not match your official cooperative membership record.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.decision_reason', 'The account name provided does not match your official cooperative membership record.');

        // Account was NOT changed
        $account->refresh();
        $this->assertSame('0123456789', $account->account_number);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'payout_account.change_rejected',
        ]);
    }

    public function test_reject_requires_a_decision_reason(): void
    {
        $change = PayoutBankAccountChangeRequest::factory()->create([
            'status' => PayoutAccountChangeStatus::PENDING,
        ]);

        $admin = $this->admin();

        $this->authed($admin)
            ->postJson(self::ADMIN_BASE_URL.'/'.$change->id.'/reject', [
                'reason' => '',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
    }

    public function test_cannot_approve_or_reject_an_already_processed_change_request(): void
    {
        $change = PayoutBankAccountChangeRequest::factory()->create([
            'status' => PayoutAccountChangeStatus::APPROVED,
        ]);

        $admin = $this->admin();

        $this->authed($admin)
            ->postJson(self::ADMIN_BASE_URL.'/'.$change->id.'/approve')
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_change_request_status');
    }

    public function test_super_admin_has_all_permissions_and_can_approve(): void
    {
        $member = $this->member();
        $account = PayoutBankAccount::factory()->create(['user_id' => $member->id]);
        $change = PayoutBankAccountChangeRequest::factory()->create([
            'user_id' => $member->id,
            'payout_bank_account_id' => $account->id,
            'status' => PayoutAccountChangeStatus::PENDING,
        ]);

        $superAdmin = $this->superAdmin();

        $this->authed($superAdmin)
            ->postJson(self::ADMIN_BASE_URL.'/'.$change->id.'/approve')
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson(self::BASE_URL)->assertStatus(401);
        $this->postJson(self::BASE_URL, [])->assertStatus(401);
        $this->postJson(self::BASE_URL.'/verify', [])->assertStatus(401);
        $this->getJson(self::ADMIN_BASE_URL)->assertStatus(401);
    }
}
