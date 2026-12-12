<?php

declare(strict_types=1);

namespace Bavix\Wallet\Test\Units\Domain;

use Bavix\Wallet\Models\Wallet;
use Bavix\Wallet\Services\BookkeeperServiceInterface;
use Bavix\Wallet\Test\Infra\Factories\BuyerFactory;
use Bavix\Wallet\Test\Infra\Models\Buyer;
use Bavix\Wallet\Test\Infra\TestCase;

use function app;

/**
 * @internal
 */
final class ConcurrentPaymentTest extends TestCase
{
    public function test_transfer_keeps_a_payment_committed_into_the_receiver_meanwhile(): void
    {
        /** @var Buyer $payer */
        $payer = BuyerFactory::new()->create();
        /** @var Buyer $receiver */
        $receiver = BuyerFactory::new()->create();
        if ($receiver->wallet->getConnection()->getDriverName() === 'sqlite') {
            self::markTestSkipped('Balances are written as is on SQLite.');
        }

        $payer->deposit(100);
        $receiver->deposit(100);

        // The receiver is not locked by this transfer, so another process can pay into it at the same time.
        $this->commitPaymentBeforeBalancesAreWritten($receiver->wallet, 10);
        $payer->transfer($receiver, 10);

        self::assertSame(120, $this->storedBalance($receiver->wallet));
        self::assertSame(120, $receiver->wallet->balanceInt);
        self::assertSame(90, $this->storedBalance($payer->wallet));
    }

    /**
     * Stands in for a payment from another process: it adds to the stored and the cached balance right before
     * this process writes the balances it read earlier.
     */
    private function commitPaymentBeforeBalancesAreWritten(Wallet $wallet, int $amount): void
    {
        $table = $wallet->getConnection()
            ->getTablePrefix().$wallet->getTable();
        $committed = false;

        $wallet->getConnection()
            ->beforeExecuting(function (string $query) use (&$committed, $table, $wallet, $amount): void {
                if ($committed || ! str_starts_with(strtolower($query), 'update') || ! str_contains($query, $table)) {
                    return;
                }

                $committed = true;
                Wallet::query()->whereKey($wallet->getKey())->increment('balance', $amount);
                app(BookkeeperServiceInterface::class)->increase($wallet, $amount);
            });
    }

    private function storedBalance(Wallet $wallet): int
    {
        $balance = Wallet::query()->whereKey($wallet->getKey())->toBase()->value('balance');
        self::assertIsNumeric($balance);

        return (int) $balance;
    }
}
