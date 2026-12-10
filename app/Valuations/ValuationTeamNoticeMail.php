<?php

declare(strict_types=1);

namespace App\Valuations;

use Illuminate\Mail\Mailable;

/** Internal e-mail to the person in charge of valuations (ValuationTeamNotice): plain text and PDF attachments. */
final class ValuationTeamNoticeMail extends Mailable
{
    /** @param array<string, string> $pdfs file name => bytes */
    public function __construct(public ValuationRequest $valuation, public string $title, public string $text, public array $pdfs)
    {
    }

    public function build(): self
    {
        $this->subject($this->title)
            ->html('<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;white-space:pre-line">'.e($this->text).'</div>');
        foreach ($this->pdfs as $name => $bytes) {
            $this->attachData($bytes, $name, ['mime' => 'application/pdf']);
        }

        return $this;
    }
}
