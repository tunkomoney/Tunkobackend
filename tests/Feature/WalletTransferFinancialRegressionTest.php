<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransfer;
use App\Services\PlatformFeeLedger;
use App\Services\TransferMoney;
use App\Services\WalletTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Throwable;

class WalletTransferFinancialRegressionTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_transfer_attempt_lookup_is_read_only_and_scoped_to_sender(): void
    {
        [$sender, $senderWallet] = $this->party('attempt_sender', '5000.00', 'NGN');
        [$recipient, $recipientWallet] = $this->party('attempt_recipient', '0.00', 'NGN');
        $key = '550e8400-e29b-41d4-a716-446655440000';
        $result = app(WalletTransferService::class)->send($sender, [
            'recipient' => $recipientWallet->wallet_number,
            'amount' => '1000.00',
            'pin' => '1234',
            'idempotency_key' => $key,
        ]);
        \Laravel\Sanctum\Sanctum::actingAs($sender);
        $this->getJson("/api/v1/transfer-attempts/wallet/{$key}")
            ->assertOk()
            ->assertJsonPath('data.reference', $result['reference'])
            ->assertJsonPath('data.currency', 'NGN');
        \Laravel\Sanctum\Sanctum::actingAs($recipient);
        $this->getJson("/api/v1/transfer-attempts/wallet/{$key}")
            ->assertNotFound()
            ->assertJsonPath('code', 'attempt_not_found');
        $this->assertSame('3990.00', $senderWallet->fresh()->balance);
        $this->assertSame('1000.00', $recipientWallet->fresh()->balance);
    }
    public function test_recipient_verification_does_not_expose_internal_errors(): void
    {
        [$user] = $this->party('verify_sender', '1000.00', 'NGN');
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $this->mock(WalletTransferService::class, function ($mock): void {
            $mock->shouldReceive('verifyRecipient')->once()->andThrow(new \RuntimeException('Internal diagnostic'));
        });

        $this->postJson('/api/v1/wallet-transfer/verify', ['recipient' => 'synthetic'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Unable to verify recipient.')
            ->assertJsonMissingPath('file')
            ->assertJsonMissingPath('line');
    }
    public function test_transfer_charges_one_percent_balances_journal_and_replays_idempotently(): void
    {
        [$sender, $senderWallet] = $this->party('sender', '5000.00', 'NGN');
        [$recipient, $recipientWallet] = $this->party('recipient', '0.00', 'NGN');
        $payload = [
            'recipient' => $recipientWallet->wallet_number,
            'amount' => '1000.00',
            'pin' => '1234',
            'idempotency_key' => 'wallet-replay-001',
        ];

        $service = app(WalletTransferService::class);
        $first = $service->send($sender, $payload);
        $replay = $service->send($sender->fresh(), $payload);

        $this->assertSame('10.00', $first['fee']);
        $this->assertSame('1010.00', $first['total']);
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertSame($first['reference'], $replay['reference']);
        $this->assertSame('3990.00', $senderWallet->fresh()->balance);
        $this->assertSame('1000.00', $recipientWallet->fresh()->balance);
        $this->assertSame(1, WalletTransfer::query()->count());

        $revenue = DB::table('platform_revenue_accounts')
            ->join('admin_wallets', 'admin_wallets.id', '=', 'platform_revenue_accounts.admin_wallet_id')
            ->where('platform_revenue_accounts.currency', 'NGN')
            ->first();
        $this->assertNotNull($revenue);
        $this->assertSame('10.00', $revenue->balance);

        $entries = DB::table('financial_journals')
            ->join('financial_journal_entries', 'financial_journal_entries.journal_id', '=', 'financial_journals.id')
            ->where('financial_journals.reference', $first['reference'])
            ->get(['financial_journal_entries.side', 'financial_journal_entries.amount']);
        $this->assertCount(3, $entries);
        $debits = $entries->where('side', 'debit')->sum(fn ($entry) => TransferMoney::balanceUnits((string) $entry->amount, 'NGN'));
        $credits = $entries->where('side', 'credit')->sum(fn ($entry) => TransferMoney::balanceUnits((string) $entry->amount, 'NGN'));
        $this->assertSame($debits, $credits);
        $this->assertSame(101000, $debits);
    }

    public function test_wallet_transfer_preserves_xof_and_xaf_precision(): void
    {
        [$xofSender, $xofSenderWallet] = $this->party('xof_sender', '20000.00', 'XOF');
        [$xofRecipient, $xofRecipientWallet] = $this->party('xof_recipient', '0.00', 'XOF');
        $xof = app(WalletTransferService::class)->send($xofSender, [
            'recipient' => $xofRecipientWallet->wallet_number,
            'amount' => '10000',
            'pin' => '1234',
        ]);

        $this->assertSame('100', $xof['fee']);
        $this->assertSame('10100', $xof['total']);
        $this->assertSame('9900.00', $xofSenderWallet->fresh()->balance);
        $this->assertSame('10000.00', $xofRecipientWallet->fresh()->balance);

        [$xafSender, $xafSenderWallet] = $this->party('xaf_sender', '2000.00', 'XAF');
        [$xafRecipient, $xafRecipientWallet] = $this->party('xaf_recipient', '0.00', 'XAF');
        $xaf = app(WalletTransferService::class)->send($xafSender, [
            'recipient' => $xafRecipientWallet->wallet_number,
            'amount' => '1000.55',
            'pin' => '1234',
        ]);

        $this->assertSame('10.01', $xaf['fee']);
        $this->assertSame('1010.56', $xaf['total']);
        $this->assertSame('989.44', $xafSenderWallet->fresh()->balance);
        $this->assertSame('1000.55', $xafRecipientWallet->fresh()->balance);
    }

    public function test_insufficient_and_nonpositive_transfers_leave_balances_unchanged(): void
    {
        [$sender, $senderWallet] = $this->party('small_sender', '100.00', 'NGN');
        [$recipient, $recipientWallet] = $this->party('small_recipient', '0.00', 'NGN');
        $service = app(WalletTransferService::class);

        try {
            $service->send($sender, [
                'recipient' => $recipientWallet->wallet_number,
                'amount' => '100.00',
                'pin' => '1234',
            ]);
            $this->fail('A transfer that cannot cover principal and fee must be rejected.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('Insufficient', $exception->getMessage());
        }

        try {
            $service->send($sender, [
                'recipient' => $recipientWallet->wallet_number,
                'amount' => '0.00',
                'pin' => '1234',
            ]);
            $this->fail('Zero-value transfers must be rejected.');
        } catch (Throwable $exception) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $exception);
        }

        $this->assertSame('100.00', $senderWallet->fresh()->balance);
        $this->assertSame('0.00', $recipientWallet->fresh()->balance);
        $this->assertSame(0, WalletTransfer::query()->count());
        $this->assertSame(0, DB::table('financial_journals')->count());
    }

    public function test_wallet_and_ledger_changes_roll_back_together_when_ledger_posting_fails(): void
    {
        [$sender, $senderWallet] = $this->party('rollback_sender', '500.00', 'NGN');
        [$recipient, $recipientWallet] = $this->party('rollback_recipient', '0.00', 'NGN');
        $this->inactiveRevenueAccount('NGN');

        try {
            app(WalletTransferService::class)->send($sender, [
                'recipient' => $recipientWallet->wallet_number,
                'amount' => '100.00',
                'pin' => '1234',
            ]);
            $this->fail('The injected ledger failure must abort the transfer.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('inactive', $exception->getMessage());
        }

        $this->assertSame('500.00', $senderWallet->fresh()->balance);
        $this->assertSame('0.00', $recipientWallet->fresh()->balance);
        $this->assertSame(0, WalletTransfer::query()->count());
        $this->assertSame(0, DB::table('financial_journals')->count());
        $this->assertSame(0, DB::table('transactions')->count());
    }

    private function party(string $prefix, string $balance, string $currency): array
    {
        $suffix = (string) ++$this->sequence;
        $user = User::create([
            'first_name' => ucfirst($prefix),
            'last_name' => 'Regression',
            'username' => $prefix.'_'.$suffix,
            'email' => $prefix.'_'.$suffix.'@example.test',
            'phone' => '+234800000'.str_pad($suffix, 4, '0', STR_PAD_LEFT),
            'country' => 'Syntheticland',
            'password' => 'synthetic-test-password',
            'transaction_pin' => Hash::make('1234'),
            'is_verified' => true,
            'is_active' => true,
        ]);
        $wallet = Wallet::create([
            'user_id' => $user->id,
            'wallet_number' => 'SYNTHETIC-'.$prefix.'-'.$suffix,
            'balance' => $balance,
            'currency' => $currency,
            'is_active' => true,
        ]);

        return [$user->fresh(), $wallet];
    }

    private function inactiveRevenueAccount(string $currency): void
    {
        $now = now();
        $walletId = DB::table('admin_wallets')->insertGetId([
            'wallet_name' => 'Synthetic inactive revenue',
            'wallet_number' => 'SYNTHETIC-REVENUE-'.$currency,
            'currency' => $currency,
            'account_type' => 'platform_revenue',
            'balance' => '0.00',
            'status' => 'inactive',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('platform_revenue_accounts')->insert([
            'currency' => $currency,
            'admin_wallet_id' => $walletId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
