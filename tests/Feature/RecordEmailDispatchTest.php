<?php

namespace Tests\Feature;

use App\Events\EmailSentEvent;
use App\Mail\PublishedRecourse;
use App\Models\EmailDispatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RecordEmailDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_evento_de_envio_registra_auditoria_no_banco(): void
    {
        config(['audit.enabled' => true, 'audit.console' => true]);

        $sentAt = Carbon::parse('2026-12-02 10:30:00');

        EmailSentEvent::dispatch(
            'agente@example.com',
            'Resposta do recurso publicada',
            PublishedRecourse::class,
            $sentAt,
            ['type' => 'published_recourse', 'recourse_id' => 789, 'agent_id' => 123456, 'opportunity_name' => 'Edital Teste'],
            '<p>conteúdo</p>',
        );

        $dispatch = EmailDispatch::query()->sole();

        $this->assertSame('agente@example.com', $dispatch->to);
        $this->assertSame('Resposta do recurso publicada', $dispatch->subject);
        $this->assertSame('<p>conteúdo</p>', $dispatch->content);
        $this->assertSame(PublishedRecourse::class, $dispatch->mailable_type);
        $this->assertSame('sent', $dispatch->status);
        $this->assertSame(
            ['type' => 'published_recourse', 'recourse_id' => 789, 'agent_id' => 123456, 'opportunity_name' => 'Edital Teste'],
            $dispatch->meta,
        );
        $this->assertTrue($dispatch->dispatched_at->equalTo($sentAt));
        $this->assertTrue($dispatch->attempted_at->equalTo($sentAt));

        $this->assertDatabaseHas('audits', [
            'auditable_type' => EmailDispatch::class,
            'auditable_id' => $dispatch->id,
            'event' => 'created',
        ]);
    }
}
