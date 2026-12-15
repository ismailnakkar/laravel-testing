<?php

declare(strict_types=1);

namespace Testing\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\Email;
use Testing\ScriptedSmtpStream;

class ScriptedSmtpStreamTest extends TestCase
{
    private const string ACCEPTED_RCPT = '250 recipient ok';

    private const string REFUSAL = '550 Invalid recipient address.';

    public function test_a_transport_sends_through_the_scripted_replies(): void
    {
        $transport = new SmtpTransport(new ScriptedSmtpStream(['250 sender ok', self::ACCEPTED_RCPT, '354 go ahead', '250 queued']));

        $this->assertInstanceOf(SentMessage::class, $transport->send($this->email()));
    }

    public function test_a_scripted_refusal_reaches_the_sender_with_its_code_and_words(): void
    {
        $transport = new SmtpTransport(new ScriptedSmtpStream(['250 sender ok', self::REFUSAL, '250 reset']));

        try {
            $transport->send($this->email());
            $this->fail('The scripted 550 did not refuse the recipient.');
        } catch (TransportException $refused) {
            $this->assertSame(550, $refused->getCode());
            $this->assertStringContainsString(self::REFUSAL, $refused->getMessage());
        }
    }

    private function email(): Email
    {
        return (new Email)->from('sender@example.test')->to('legacy@nodot')->subject('Hello')->text('Hello.');
    }
}
