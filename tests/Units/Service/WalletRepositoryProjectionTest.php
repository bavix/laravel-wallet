<?php

declare(strict_types=1);

namespace Bavix\Wallet\Test\Units\Service;

use Bavix\Wallet\Internal\Repository\WalletRepositoryInterface;
use Bavix\Wallet\Models\Wallet;
use Bavix\Wallet\Test\Infra\Factories\BuyerFactory;
use Bavix\Wallet\Test\Infra\Models\Buyer;
use Bavix\Wallet\Test\Infra\TestCase;

/**
 * @internal
 */
final class WalletRepositoryProjectionTest extends TestCase
{
    public function test_update_balances_projects_extra_columns_for_batch(): void
    {
        /** @var Buyer $first */
        $first = BuyerFactory::new()->create();
        /** @var Buyer $second */
        $second = BuyerFactory::new()->create();

        $firstWallet = $first->wallet;
        $secondWallet = $second->wallet;

        $firstWallet->forceFill([
            'meta' => null,
        ])->saveQuietly();
        $secondWallet->forceFill([
            'meta' => null,
        ])->saveQuietly();

        $walletRepository = app(WalletRepositoryInterface::class);
        $walletRepository->updateBalances(
            [
                $firstWallet->getKey() => '111',
                $secondWallet->getKey() => '222',
            ],
            [
                999_999 => [
                    'name' => 'must-be-skipped',
                ],
                $firstWallet->getKey() => [
                    'meta' => '{"projection":true}',
                ],
            ],
        );

        $firstWallet->refresh();
        $secondWallet->refresh();

        self::assertSame(111, $firstWallet->balanceInt);
        self::assertSame(222, $secondWallet->balanceInt);

        $meta = $firstWallet->getRawOriginal('meta');
        self::assertIsString($meta);

        self::assertJsonStringEqualsJsonString('{"projection":true}', $meta);
        self::assertNull($secondWallet->getRawOriginal('meta'));
    }

    public function test_update_balances_overwrites_and_increment_balances_adds(): void
    {
        /** @var Buyer $first */
        $first = BuyerFactory::new()->create();
        /** @var Buyer $second */
        $second = BuyerFactory::new()->create();
        $first->deposit(100);
        $second->deposit(100);

        $firstWallet = $first->wallet;
        $secondWallet = $second->wallet;

        $walletRepository = app(WalletRepositoryInterface::class);
        $walletRepository->updateBalances([
            $firstWallet->getKey() => '7',
        ]);
        $walletRepository->incrementBalances(
            [
                $secondWallet->getKey() => '-5',
            ],
            [
                $secondWallet->getKey() => [
                    'meta' => '{"projection":true}',
                ],
            ],
        );
        $walletRepository->incrementBalances([
            $firstWallet->getKey() => '3',
            $secondWallet->getKey() => '20',
        ]);

        self::assertSame(10, $this->storedBalance($firstWallet));
        self::assertSame(115, $this->storedBalance($secondWallet));

        $meta = $secondWallet->fresh()?->getRawOriginal('meta');
        self::assertIsString($meta);
        self::assertJsonStringEqualsJsonString('{"projection":true}', $meta);
    }

    private function storedBalance(Wallet $wallet): int
    {
        $balance = $wallet->newQuery()
            ->whereKey($wallet->getKey())
            ->toBase()
            ->value('balance');
        self::assertIsNumeric($balance);

        return (int) $balance;
    }
}
