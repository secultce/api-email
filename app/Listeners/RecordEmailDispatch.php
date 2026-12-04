<?php

namespace App\Listeners;

use App\Events\EmailSentEvent;
use App\Models\EmailDispatch;

/**
 * Registra o envio em email_dispatches; o Auditable do model gera a entrada em audits.
 *
 * Roda de forma síncrona: não há worker de queue:work no supervisord,
 * então um listener enfileirado nunca seria executado.
 */
class RecordEmailDispatch
{
    public function handle(EmailSentEvent $event): void
    {
        EmailDispatch::create([
            'to' => $event->to,
            'subject' => $event->subject,
            'content' => $event->content,
            'mailable_type' => $event->mailableType,
            'meta' => $event->meta,
            'status' => 'sent',
            'attempted_at' => $event->sentAt,
            'dispatched_at' => $event->sentAt,
        ]);
    }
}
