<?php

namespace App\Paperclip;

/** Safe failure of a Paperclip call: the message never contains the credential or the response body. */
final class PaperclipException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
