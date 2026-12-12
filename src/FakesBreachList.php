<?php

declare(strict_types=1);

namespace Testing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The breach list Password::uncompromised() checks every new password against (Have I Been Pwned's range API): in a
 * test it holds only what leakPassword() put there, and no request leaves the suite. Laravel calls
 * setUpFakesBreachList() before each test of a class using this.
 */
trait FakesBreachList
{
    /** The range API takes the first five characters of a password's SHA-1 and answers the rest of each match. */
    private const int HASH_PREFIX_LENGTH = 5;

    /** @var list<string> SHA-1 hashes, uppercase as the list answers them. */
    private array $leakedHashes = [];

    private bool $breachListDown = false;

    protected function setUpFakesBreachList(): void
    {
        Http::fake(['api.pwnedpasswords.com/range/*' => function (Request $request) {
            if ($this->breachListDown) {
                throw new ConnectionException('The breach list is down.');
            }

            return Http::response(collect($this->leakedHashes)
                ->filter(fn (string $hash): bool => str_starts_with($hash, Str::afterLast($request->url(), '/')))
                ->map(fn (string $hash): string => substr($hash, self::HASH_PREFIX_LENGTH).':1')
                ->implode("\n"));
        }]);
    }

    protected function leakPassword(string $password): void
    {
        $this->leakedHashes[] = strtoupper(sha1($password));
    }

    protected function takeBreachListDown(): void
    {
        $this->breachListDown = true;
    }
}
