<?php

namespace Tests\Feature;

use App\Models\OfficeTransfer;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransactionControllerProductionCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_uses_wallet_transfer_values_and_keeps_legacy_keys(): void
    {
        [$sender, $recipient, $senderWallet, $recipientWallet] = $this->walletParties();
        $reference = 'PROD-RECEIPT-SENDER-001';
        $transaction = Transaction::create([
            'user_id' => $sender->id,
            'reference' => $reference,
            'type' => 'transfer',
            'amount' => '999.99',
            'fee' => '88.88',
            'total' => '1088.87',
            'status' => 'completed',
            'description' => 'Test transfer',
            'meta' => ['direction' => 'debit'],
        ]);
        WalletTransfer::create([
            'reference' => $reference,
            'sender_id' => $sender->id,
            'recipient_id' => $recipient->id,
            'sender_wallet_id' => $senderWallet->id,
            'recipient_wallet_id' => $recipientWallet->id,
            'amount' => '100.00',
            'fee' => '1.00',
            'total' => '101.00',
            'currency' => 'XOF',
            'status' => 'completed',
            'description' => 'Test transfer',
            'completed_at' => now(),
        ]);

        Sanctum::actingAs($sender);
        $response = $this->getJson('/api/v1/transactions/receipt/' . $reference);

        $response->assertOk()
            ->assertJsonPath('data.transaction_id', $transaction->id)
            ->assertJsonPath('data.reference', $reference)
            ->assertJsonPath('data.type', 'transfer')
            ->assertJsonPath('data.amount', '100.00')
            ->assertJsonPath('data.fee', '1.00')
            ->assertJsonPath('data.total', '101.00')
            ->assertJsonPath('data.currency', 'XOF')
            ->assertJsonPath('data.direction', 'debit')
            ->assertJsonPath('data.amount_received', '100.00')
            ->assertJsonPath('data.user.name', $sender->full_name)
            ->assertJsonPath('data.user.email', 's•••••@example.test');

        $this->assertStringEndsWith('5678', $response->json('data.wallet_number'));
        $this->assertStringEndsWith('2222', $response->json('data.recipient.phone'));
        $this->assertStringEndsWith('4321', $response->json('data.recipient.wallet_number'));
        $this->assertSame(0.0, (float) $senderWallet->fresh()->balance);
        $this->assertSame(0.0, (float) $recipientWallet->fresh()->balance);
    }

    public function test_recipient_receipt_uses_the_saved_credit_transaction_fee_and_total(): void
    {
        [$sender, $recipient, $senderWallet, $recipientWallet] = $this->walletParties();
        $reference = 'PROD-RECEIPT-CREDIT-002';
        Transaction::create([
            'user_id' => $recipient->id,
            'reference' => $reference,
            'type' => 'transfer',
            'amount' => '50.00',
            'fee' => '0.00',
            'total' => '50.00',
            'status' => 'completed',
            'meta' => ['direction' => 'credit'],
        ]);
        WalletTransfer::create([
            'reference' => $reference,
            'sender_id' => $sender->id,
            'recipient_id' => $recipient->id,
            'sender_wallet_id' => $senderWallet->id,
            'recipient_wallet_id' => $recipientWallet->id,
            'amount' => '50.00',
            'fee' => '2.00',
            'total' => '52.00',
            'currency' => 'XOF',
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        Sanctum::actingAs($recipient);
        $this->getJson('/api/v1/transactions/receipt/' . $reference)
            ->assertOk()
            ->assertJsonPath('data.amount', '50.00')
            ->assertJsonPath('data.fee', '0.00')
            ->assertJsonPath('data.total', '50.00')
            ->assertJsonPath('data.direction', 'credit')
            ->assertJsonPath('data.currency', 'XOF')
            ->assertJsonPath('data.sender.name', $sender->full_name);
    }

    public function test_pending_office_receipt_does_not_claim_cash_was_collected(): void
    {
        [$sender] = $this->walletParties();
        $reference = 'PROD-OFFICE-PENDING-003';
        Transaction::create([
            'user_id' => $sender->id,
            'reference' => $reference,
            'type' => 'transfer',
            'amount' => '5000.00',
            'fee' => '100.00',
            'total' => '5100.00',
            'status' => 'pending',
            'meta' => ['direction' => 'debit'],
        ]);
        OfficeTransfer::create([
            'reference' => $reference,
            'sender_id' => $sender->id,
            'destination_city' => 'Bamako',
            'recipient_phone' => '+22370001234',
            'recipient_first_name' => 'Aminata',
            'recipient_last_name' => 'Test',
            'amount' => '5000.00',
            'fee' => '100.00',
            'total' => '5100.00',
            'currency' => 'XOF',
            'fees_included' => false,
            'status' => 'pending',
        ]);

        Sanctum::actingAs($sender);
        $this->getJson('/api/v1/transactions/receipt/' . $reference)
            ->assertOk()
            ->assertJsonPath('data.receipt_type', 'office_transfer')
            ->assertJsonPath('data.direction', 'debit')
            ->assertJsonPath('data.collection_status', 'pending')
            ->assertJsonPath('data.amount_received', null)
            ->assertJsonPath('data.collection_completed_at', null)
            ->assertJsonPath('data.destination_office.city', 'Bamako');
    }

    public function test_incomplete_historical_receipt_returns_a_specific_error_without_currency_defaults(): void
    {
        [$sender] = $this->walletParties();
        $reference = 'PROD-INCOMPLETE-004';
        Transaction::create([
            'user_id' => $sender->id,
            'reference' => $reference,
            'type' => 'deposit',
            'amount' => '100.00',
            'fee' => '0.00',
            'total' => '100.00',
            'status' => 'completed',
            'meta' => ['direction' => 'credit'],
        ]);

        Sanctum::actingAs($sender);
        $this->getJson('/api/v1/transactions/receipt/' . $reference)
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'receipt_data_incomplete')
            ->assertJsonPath('missing_fields.0', 'currency');
    }

    public function test_receipt_is_hidden_from_other_users_and_requires_authentication(): void
    {
        [$owner] = $this->walletParties();
        Transaction::create([
            'user_id' => $owner->id,
            'reference' => 'PROD-PRIVATE-005',
            'type' => 'deposit',
            'amount' => '10.00',
            'fee' => '0.00',
            'total' => '10.00',
            'status' => 'completed',
            'meta' => ['direction' => 'credit', 'currency' => 'NGN'],
        ]);

        $this->getJson('/api/v1/transactions/receipt/PROD-PRIVATE-005')
            ->assertUnauthorized();

        Sanctum::actingAs($this->user('other'));
        $this->getJson('/api/v1/transactions/receipt/PROD-PRIVATE-005')
            ->assertNotFound();
    }

    public function test_default_history_response_stays_at_ten_without_pagination_metadata(): void
    {
        [$user] = $this->walletParties();
        $this->createTransactions($user, 12);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/transactions')->assertOk();
        $response->assertJsonStructure(['success', 'transactions']);
        $this->assertCount(10, $response->json('transactions'));
        $this->assertArrayNotHasKey('meta', $response->json());
    }

    public function test_opt_in_cursor_history_pages_are_deterministic_and_do_not_repeat_rows(): void
    {
        [$user] = $this->walletParties();
        $this->createTransactions($user, 23);
        Sanctum::actingAs($user);

        $first = $this->getJson('/api/v1/transactions?paginate=1&per_page=10')
            ->assertOk();
        $first->assertJsonStructure([
            'success',
            'transactions',
            'meta' => ['pagination' => ['per_page', 'has_more', 'next_cursor']],
        ]);
        $ids = array_column($first->json('transactions'), 'id');
        $cursor = $first->json('meta.pagination.next_cursor');
        $this->assertCount(10, $ids);
        $this->assertTrue($first->json('meta.pagination.has_more'));
        $this->assertNotEmpty($cursor);

        $second = $this->getJson('/api/v1/transactions?' . http_build_query([
            'paginate' => 1,
            'per_page' => 10,
            'cursor' => $cursor,
        ]))->assertOk();
        $ids = array_merge($ids, array_column($second->json('transactions'), 'id'));
        $cursor = $second->json('meta.pagination.next_cursor');

        $third = $this->getJson('/api/v1/transactions?' . http_build_query([
            'paginate' => 1,
            'per_page' => 10,
            'cursor' => $cursor,
        ]))->assertOk();
        $ids = array_merge($ids, array_column($third->json('transactions'), 'id'));

        $this->assertCount(23, $ids);
        $this->assertCount(23, array_unique($ids));
        $this->assertFalse($third->json('meta.pagination.has_more'));
    }

    public function test_history_validates_page_size_and_cursor(): void
    {
        [$user] = $this->walletParties();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/transactions?paginate=1&per_page=51')
            ->assertUnprocessable();
        $this->getJson('/api/v1/transactions?paginate=1&cursor=not-a-cursor')
            ->assertUnprocessable();
    }

    public function test_admin_receipt_requires_active_administrator(): void
    {
        $user = $this->user('receiptadmin');
        $transaction = Transaction::create([
            'user_id' => $user->id,
            'reference' => 'SYNTHETIC-ADMIN-RECEIPT',
            'type' => 'refund',
            'amount' => '10.00', 'fee' => '0.00', 'total' => '10.00',
            'status' => 'completed',
            'meta' => ['direction' => 'credit', 'currency' => 'XOF'],
        ]);
        $path = '/api/admin/transactions/'.$transaction->id.'/receipt';
        $this->getJson($path)->assertUnauthorized();
        Sanctum::actingAs($user);
        $this->getJson($path)->assertForbidden();
        $admin = \App\Models\Admin::create([
            'name' => 'Synthetic Admin', 'email' => 'receipt-admin@example.test',
            'password' => 'synthetic-password', 'status' => true,
        ]);
        Sanctum::actingAs($admin);
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.transaction_id', $transaction->id)
            ->assertJsonPath('data.reference', $transaction->reference)
            ->assertJsonPath('data.direction', 'credit');
    }

    private function walletParties(): array
    {
        $sender = $this->user('sender');
        $recipient = $this->user('recipient');
        $senderWallet = Wallet::create([
            'user_id' => $sender->id,
            'wallet_number' => '12345678905678',
            'balance' => '0.00',
            'currency' => 'XOF',
            'is_active' => true,
        ]);
        $recipientWallet = Wallet::create([
            'user_id' => $recipient->id,
            'wallet_number' => '98765432104321',
            'balance' => '0.00',
            'currency' => 'XOF',
            'is_active' => true,
        ]);

        return [$sender, $recipient, $senderWallet, $recipientWallet];
    }

    private function user(string $prefix): User
    {
        $suffix = $prefix === 'sender' ? '1111' : ($prefix === 'recipient' ? '2222' : '3333');

        return User::create([
            'first_name' => ucfirst($prefix),
            'last_name' => 'Receipt',
            'username' => $prefix . '_production_receipt',
            'email' => $prefix . '@example.test',
            'phone' => '+234800000' . $suffix,
            'phone_verified_at' => now(),
            'password' => 'test-password',
            'is_verified' => true,
            'is_active' => true,
        ]);
    }

    private function createTransactions(User $user, int $count): void
    {
        for ($index = 0; $index < $count; $index++) {
            Transaction::create([
                'user_id' => $user->id,
                'reference' => 'PROD-HISTORY-' . str_pad((string) $index, 3, '0', STR_PAD_LEFT),
                'type' => $index % 2 === 0 ? 'deposit' : 'transfer',
                'amount' => '10.00',
                'fee' => '0.00',
                'total' => '10.00',
                'status' => 'completed',
                'description' => 'Pagination fixture',
                'meta' => ['direction' => 'credit', 'currency' => 'XOF'],
                'created_at' => now()->subSeconds($index),
                'updated_at' => now()->subSeconds($index),
            ]);
        }
    }
}
