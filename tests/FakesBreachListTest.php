<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Testing\FakesBreachList;

class FakesBreachListTest extends TestCase
{
    use FakesBreachList;

    public function test_a_leaked_password_is_refused_without_a_call_to_set_it_up(): void
    {
        $this->leakPassword('correct horse battery staple');

        $this->assertTrue($this->refuses('correct horse battery staple'));
        $this->assertFalse($this->refuses('a password nobody leaked'));
    }

    public function test_a_leaked_password_is_refused_above_a_threshold(): void
    {
        $this->leakPassword('correct horse battery staple');

        $this->assertTrue($this->refuses('correct horse battery staple', threshold: 3));
    }

    public function test_the_list_answers_only_the_leaked_hashes_under_the_asked_prefix(): void
    {
        $this->leakPassword('password');

        // SHA-1 of "password" is 5BAA61E4C9B93F3F0682250B6CF8331B7EE68FD8.
        $this->assertSame('1E4C9B93F3F0682250B6CF8331B7EE68FD8:9223372036854775807', Http::get('https://api.pwnedpasswords.com/range/5BAA6')->body());
        $this->assertSame('', Http::get('https://api.pwnedpasswords.com/range/00000')->body());
    }

    public function test_a_list_taken_down_fails_to_connect(): void
    {
        $this->takeBreachListDown();

        $this->assertThrows(fn () => Http::get('https://api.pwnedpasswords.com/range/5BAA6'), ConnectionException::class);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.pwnedpasswords.com/range/5BAA6');
    }

    private function refuses(string $password, int $threshold = 0): bool
    {
        return Validator::make(['password' => $password], ['password' => Password::min(8)->uncompromised($threshold)])->fails();
    }
}
