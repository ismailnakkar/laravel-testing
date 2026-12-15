<?php

declare(strict_types=1);

namespace Testing;

use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/**
 * An SMTP server that greets, takes HELO, then answers each command with the next scripted reply and QUIT with a
 * goodbye: Symfony's SmtpTransport sends through it without a socket. (EsmtpTransport needs a SocketStream.)
 */
final class ScriptedSmtpStream extends AbstractStream
{
    /** What the server says before the script: its greeting, then its answer to HELO. */
    private const array OPENING = ['220 ready', '250 hello'];

    /** Its answer to the QUIT the transport sends last. */
    private const string CLOSING = '221 bye';

    private const string LINE_END = "\r\n";

    /** @param  list<string>  $replies  one reply line per command after HELO, in order */
    public function __construct(private readonly array $replies) {}

    public function initialize(): void
    {
        $this->in = $this->memory('w');
        $this->out = $this->memory('r+');
        fwrite($this->out, implode(self::LINE_END, [...self::OPENING, ...$this->replies, self::CLOSING]).self::LINE_END);
        rewind($this->out);
    }

    protected function getReadConnectionDescription(): string
    {
        return 'scripted';
    }

    /** @return resource */
    private function memory(string $mode)
    {
        return fopen('php://memory', $mode) ?: throw new RuntimeException('php://memory could not be opened.');
    }
}
