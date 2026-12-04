<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Finance\Services\VirtualAccountService;
use Illuminate\Console\Command;

class ExpireVirtualAccountsCommand extends Command
{
    protected $signature = 'finance:expire-virtual-accounts';

    protected $description = 'Tandai Virtual Account yang melewati masa berlaku sebagai kedaluwarsa';

    public function handle(VirtualAccountService $virtualAccounts): int
    {
        $count = $virtualAccounts->expireDue();
        $this->info("{$count} VA ditandai kedaluwarsa.");

        return self::SUCCESS;
    }
}
