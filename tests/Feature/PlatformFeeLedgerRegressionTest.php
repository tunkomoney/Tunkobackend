<?php

namespace Tests\Feature;

use App\Services\PlatformFeeLedger;
use App\Services\TransferMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Throwable;

class PlatformFeeLedgerRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_revenue_accounts_are_isolated_by_currency_and_journals_balance_for_xof_and_xaf(): void
    {
        $ledger = app(PlatformFeeLedger::class);
        DB::transaction(fn () => $ledger->post('LEDGER-XOF-001', 'XOF', 10000, 200, 'wallet_transfer'));
        DB::transaction(fn () => $ledger->post('LEDGER-XAF-001', 'XAF', 100000, 2000, 'office_transfer'));

        $accounts = DB::table('platform_revenue_accounts')
            ->join('admin_wallets', 'admin_wallets.id', '=', 'platform_revenue_accounts.admin_wallet_id')
            ->orderBy('platform_revenue_accounts.currency')
            ->get(['platform_revenue_accounts.currency', 'platform_revenue_accounts.admin_wallet_id', 'admin_wallets.balance']);

        $this->assertCount(2, $accounts);
        $this->assertNotSame($accounts[0]->admin_wallet_id, $accounts[1]->admin_wallet_id);
        $this->assertSame('20.00', $accounts->firstWhere('currency', 'XAF')->balance);
        $this->assertSame('200.00', $accounts->firstWhere('currency', 'XOF')->balance);
        $this->assertJournalBalanced('LEDGER-XOF-001', 'XOF', 10200);
        $this->assertJournalBalanced('LEDGER-XAF-001', 'XAF', 102000);
    }

    public function test_zero_fee_creates_no_revenue_wallet_or_journal(): void
    {
        DB::transaction(fn () => app(PlatformFeeLedger::class)->post(
            'LEDGER-ZERO-001',
            'XOF',
            100,
            0,
            'wallet_transfer',
        ));

        $this->assertSame(0, DB::table('admin_wallets')->count());
        $this->assertSame(0, DB::table('platform_revenue_accounts')->count());
        $this->assertSame(0, DB::table('financial_journals')->count());
        $this->assertSame(0, DB::table('financial_journal_entries')->count());
    }

    public function test_duplicate_journal_references_are_rejected_without_duplicate_entries(): void
    {
        $ledger = app(PlatformFeeLedger::class);
        DB::transaction(fn () => $ledger->post('LEDGER-DUP-001', 'XAF', 10000, 100, 'wallet_transfer'));

        try {
            DB::transaction(fn () => $ledger->post('LEDGER-DUP-001', 'XAF', 10000, 100, 'wallet_transfer'));
            $this->fail('A previously posted journal reference must be rejected.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('already exists', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('financial_journals')->where('reference', 'LEDGER-DUP-001')->count());
        $this->assertSame(3, DB::table('financial_journal_entries')
            ->whereIn('journal_id', DB::table('financial_journals')->select('id')->where('reference', 'LEDGER-DUP-001'))
            ->count());
    }

    public function test_revenue_and_journal_writes_roll_back_with_the_outer_transaction(): void
    {
        try {
            DB::transaction(function (): void {
                app(PlatformFeeLedger::class)->post('LEDGER-ROLLBACK-001', 'XAF', 10000, 100, 'wallet_transfer');
                throw new \RuntimeException('synthetic downstream failure');
            });
            $this->fail('The synthetic downstream error must escape the transaction.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('synthetic downstream failure', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('admin_wallets')->count());
        $this->assertSame(0, DB::table('platform_revenue_accounts')->count());
        $this->assertSame(0, DB::table('financial_journals')->count());
        $this->assertSame(0, DB::table('financial_journal_entries')->count());
    }

    private function assertJournalBalanced(string $reference, string $currency, int $expectedDebitUnits): void
    {
        $journal = DB::table('financial_journals')->where('reference', $reference)->first();
        $this->assertNotNull($journal);
        $this->assertSame($currency, $journal->currency);
        $entries = DB::table('financial_journal_entries')->where('journal_id', $journal->id)->get();
        $debits = $entries->where('side', 'debit')->sum(fn ($entry) => TransferMoney::balanceUnits((string) $entry->amount, $currency));
        $credits = $entries->where('side', 'credit')->sum(fn ($entry) => TransferMoney::balanceUnits((string) $entry->amount, $currency));
        $this->assertSame($expectedDebitUnits, $debits);
        $this->assertSame($debits, $credits);
    }
}
