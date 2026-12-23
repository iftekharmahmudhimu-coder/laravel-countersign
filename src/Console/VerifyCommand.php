<?php

declare(strict_types=1);

namespace Countersign\Console;

use Countersign\Countersign;
use Illuminate\Console\Command;

final class VerifyCommand extends Command
{
    protected $signature = 'countersign:verify {--anchor= : An anchor printed by an earlier run and stored outside this database}';

    protected $description = 'Check that the approval ledger has not been altered';

    public function handle(Countersign $countersign): int
    {
        $anchor = $this->option('anchor');

        $result = $countersign->verifyLedger(is_string($anchor) && $anchor !== '' ? $anchor : null);

        if (! $result->passed()) {
            $this->components->error('The ledger failed verification.');
            $this->components->bulletList($result->problems);

            return self::FAILURE;
        }

        $this->components->info("All {$result->entries} ledger entries are intact.");
        $this->components->twoColumnDetail('Anchor', $result->anchor);

        return self::SUCCESS;
    }
}
