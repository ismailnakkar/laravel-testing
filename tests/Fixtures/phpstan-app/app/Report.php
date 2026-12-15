<?php

namespace App;

use App\Models\Account;
use Illuminate\Support\Facades\Log;

class Report
{
    /** Read from casts(): a bool, which a string return refuses. */
    public function verified(Account $account): string
    {
        return $account->verified;
    }

    /** Level 5 checks argument types. */
    public function padded(): string
    {
        return str_repeat('-', [3]);
    }

    /** Level 6 asks for the array's value type: not at level 5. */
    public function first(array $lines): mixed
    {
        return $lines[0] ?? null;
    }

    /** The Mockery ignore is the tests' alone. */
    public function spied(): void
    {
        Log::shouldHaveReceived('info');
    }
}
