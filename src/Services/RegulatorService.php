<?php

declare(strict_types=1);

namespace Bavix\Wallet\Services;

use Bavix\Wallet\Internal\Assembler\BalanceUpdatedEventAssemblerInterface;
use Bavix\Wallet\Internal\Exceptions\RecordNotFoundException;
use Bavix\Wallet\Internal\Projector\WalletBatchProjectorInterface;
use Bavix\Wallet\Internal\Repository\WalletRepositoryInterface;
use Bavix\Wallet\Internal\Service\DispatcherServiceInterface;
use Bavix\Wallet\Internal\Service\LockServiceInterface;
use Bavix\Wallet\Internal\Service\MathServiceInterface;
use Bavix\Wallet\Internal\Service\StorageServiceInterface;
use Bavix\Wallet\Models\Wallet;

/**
 * @internal
 */
final class RegulatorService implements RegulatorServiceInterface
{
    /**
     * @var array<string, Wallet>
     */
    private array $wallets = [];

    /**
     * @var array<string, string>
     */
    private array $multiIncrease = [];

    /**
     * Wallets whose balance was set with sync(), as refreshBalance() does.
     *
     * @var array<string, true>
     */
    private array $synced = [];

    public function __construct(
        private readonly BalanceUpdatedEventAssemblerInterface $balanceUpdatedEventAssembler,
        private readonly WalletBatchProjectorInterface $walletBatchProjector,
        private readonly BookkeeperServiceInterface $bookkeeperService,
        private readonly DispatcherServiceInterface $dispatcherService,
        private readonly StorageServiceInterface $storageService,
        private readonly MathServiceInterface $mathService,
        private readonly LockServiceInterface $lockService,
        private readonly WalletRepositoryInterface $walletRepository
    ) {}

    public function forget(Wallet $wallet): bool
    {
        unset($this->wallets[$wallet->uuid], $this->synced[$wallet->uuid]);

        return $this->storageService->forget($wallet->uuid);
    }

    public function diff(Wallet $wallet): string
    {
        try {
            return $this->mathService->round($this->storageService->get($wallet->uuid));
        } catch (RecordNotFoundException) {
            return '0';
        }
    }

    public function amount(Wallet $wallet): string
    {
        return $this->mathService->round(
            $this->mathService->add($this->bookkeeperService->amount($wallet), $this->diff($wallet))
        );
    }

    public function sync(Wallet $wallet, float|int|string $value): bool
    {
        $this->persist($wallet);
        $this->synced[$wallet->uuid] = true;

        return $this->storageService->sync(
            $wallet->uuid,
            $this->mathService->round(
                $this->mathService->negative($this->mathService->sub($this->amount($wallet), $value))
            )
        );
    }

    public function increase(Wallet $wallet, float|int|string $value): string
    {
        $this->persist($wallet);

        try {
            $this->storageService->increase($wallet->uuid, $value);
        } catch (RecordNotFoundException) {
            $value = $this->mathService->round($value);
            $this->storageService->sync($wallet->uuid, $value);
        }

        return $this->amount($wallet);
    }

    public function decrease(Wallet $wallet, float|int|string $value): string
    {
        return $this->increase($wallet, $this->mathService->negative($value));
    }

    public function committing(): void
    {
        $balances = [];
        $changes = [];
        $incrementValues = [];
        foreach ($this->wallets as $wallet) {
            $diffValue = $this->diff($wallet);
            if ($this->mathService->compare($diffValue, 0) === 0) {
                continue;
            }

            $balances[$wallet->getKey()] = $this->amount($wallet);
            $incrementValues[$wallet->uuid] = $this->diff($wallet);
            if (
                ! array_key_exists($wallet->uuid, $this->synced)
                && $wallet->getConnection()->getDriverName() !== 'sqlite'
            ) {
                $changes[$wallet->getKey()] = $diffValue;
            }
        }

        if ($balances === [] || $incrementValues === [] || $this->wallets === []) {
            return;
        }

        /** @var array<int, Wallet> $walletsById */
        $walletsById = [];
        foreach ($this->wallets as $wallet) {
            $walletsById[$wallet->getKey()] = $wallet;
        }

        $columnsByWalletId = $this->walletBatchProjector->project($balances, $walletsById);

        // Add the change instead of writing the balance read from the cache: a wallet that only receives money is
        // not locked yet, so another process may have paid into it since. Balances set with sync() are written as is,
        // and so is every balance on SQLite, which adds numbers beyond 64-bit integers as floats and has one writer.
        $exactBalances = array_diff_key($balances, $changes);
        if ($exactBalances !== []) {
            $this->walletRepository->updateBalances($exactBalances, $columnsByWalletId);
        }

        if ($changes !== []) {
            $this->walletRepository->incrementBalances($changes, $columnsByWalletId);
        }
        $this->multiIncrease = $this->bookkeeperService->multiIncrease($this->wallets, $incrementValues);
    }

    public function committed(): void
    {
        try {
            foreach ($this->multiIncrease as $uuid => $balance) {
                $wallet = $this->wallets[$uuid];

                $wallet->fill([
                    'balance' => $balance,
                ])->syncOriginalAttribute('balance');

                $event = $this->balanceUpdatedEventAssembler->create($wallet);
                $this->dispatcherService->dispatch($event);
            }
        } finally {
            $this->dispatcherService->flush();
            $this->purge();
        }
    }

    public function purge(): void
    {
        try {
            $this->lockService->releases(array_keys($this->wallets));
            $this->multiIncrease = [];
            foreach ($this->wallets as $wallet) {
                $this->forget($wallet);
            }
        } finally {
            $this->dispatcherService->forgot();
        }
    }

    private function persist(Wallet $wallet): void
    {
        $this->wallets[$wallet->uuid] = $wallet;
    }
}
