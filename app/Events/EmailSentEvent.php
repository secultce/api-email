<?php

namespace App\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Disparado após um e-mail ser aceito pelo servidor de envio,
 * para que o envio fique registrado em email_dispatches.
 */
class EmailSentEvent
{
    use Dispatchable;

    public function __construct(
        public readonly string $to,
        public readonly string $subject,
        public readonly string $mailableType,
        public readonly CarbonInterface $sentAt,
        public readonly array $meta = [],
        public readonly ?string $content = null,
    ) {}
}
