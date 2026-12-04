<?php

namespace Tests\Unit\Console\Commands;

use App\Console\Commands\ConsumePublishedRecourseEmails;
use App\Events\EmailSentEvent;
use App\Mail\PublishedRecourse;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Mockery\MockInterface;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConsumePublishedRecourseEmailsTest extends TestCase
{
    public function test_command_starts_and_runs_correctly(): void
    {
        $process = new Process(['php', 'artisan', 'rabbitmq:consume-published-recourse-emails']);
        $process->start();

        sleep(1);
        $this->assertTrue($process->isRunning());

        $process->signal(SIGINT);

        // Give it a moment to process the signal
        sleep(1);

        $this->assertFalse($process->isRunning());
        $this->assertEquals(130, $process->getExitCode());
    }

    public function test_send_email_true(): void
    {
        Mail::fake();

        // Create a mock AMQPMessage for prop route
        $msgMock = $this->createMockAMQPMessage(
            json_encode([
                'email' => 'test@email.test',
                'agentId' => 123456,
                'opportunityName' => 'Test Opportunity',
            ]),
        );

        $command = new ConsumePublishedRecourseEmails;

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('sendEmail');
        $method->setAccessible(true);
        $data = json_decode($msgMock->getBody(), true);
        $mailable = new PublishedRecourse($data);
        $send = $method->invoke($command, $data, $mailable);

        $this->assertTrue($send);
        Mail::assertSent(PublishedRecourse::class, fn ($mail) => $mail === $mailable);
    }

    public function test_send_email_false(): void
    {
        Mail::fake();

        // Create a mock AMQPMessage for prop route
        $msgMock = $this->createMockAMQPMessage(
            json_encode([
                'emal' => 'test@email.fail',
                'agent' => 123456,
            ]),
        );

        $command = new ConsumePublishedRecourseEmails;

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('sendEmail');
        $method->setAccessible(true);
        $data = json_decode($msgMock->getBody(), true);
        $send = $method->invoke($command, $data, new PublishedRecourse($data));

        // Asserts that the email was not sent
        $this->assertFalse($send);
        Mail::assertNotSent(PublishedRecourse::class);
    }

    public function test_process_message_with_success(): void
    {
        Mail::fake();
        Event::fake([EmailSentEvent::class]);

        $msgMock = $this->createMockAMQPMessage(
            json_encode([
                'email' => 'test@example.com',
                'agentId' => 123456,
                'opportunityName' => 'Test Opportunity',
            ])
        );
        $msgMock->shouldReceive('ack')
            ->once()
            ->andReturnNull();

        $output = $this->createMock(OutputStyle::class);
        $command = new ConsumePublishedRecourseEmails;
        $command->setOutput($output);

        $reflection = new \ReflectionClass($command);
        $method = $reflection->getMethod('processMessage');
        $method->setAccessible(true);
        $method->invoke($command, $msgMock);

        Mail::assertSent(PublishedRecourse::class);
    }

    public function test_process_message_dispara_evento_de_auditoria_apos_envio(): void
    {
        Mail::fake();
        Event::fake([EmailSentEvent::class]);
        $this->freezeTime();

        $msgMock = $this->createMockAMQPMessage(json_encode([
            'email' => 'test@example.com',
            'recourseId' => 789,
            'agentId' => 123456,
            'opportunityName' => 'Test Opportunity',
        ]));
        $msgMock->shouldReceive('ack')->once()->andReturnNull();

        $this->invokeProcessMessage($msgMock);

        Event::assertDispatchedTimes(EmailSentEvent::class, 1);
        Event::assertDispatched(EmailSentEvent::class, function (EmailSentEvent $event) {
            return $event->to === 'test@example.com'
                && $event->subject === 'Resposta do recurso publicada'
                && $event->mailableType === PublishedRecourse::class
                && $event->sentAt->equalTo(now())
                && $event->meta === [
                    'type' => 'published_recourse',
                    'recourse_id' => 789,
                    'agent_id' => 123456,
                    'opportunity_name' => 'Test Opportunity',
                ]
                && str_contains((string) $event->content, 'Test Opportunity');
        });
    }

    public function test_process_message_sem_envio_nao_dispara_evento_nem_ack(): void
    {
        Mail::fake();
        Event::fake([EmailSentEvent::class]);
        SentrySdk::setCurrentHub(new Hub());

        // Sem a chave email o envio falha
        $msgMock = $this->createMockAMQPMessage(json_encode(['agentId' => 123456]));
        $msgMock->shouldNotReceive('ack');

        // A mensagem de erro do command também acessa $data['email']
        try {
            $this->invokeProcessMessage($msgMock);
        } catch (\ErrorException) {
        }

        Mail::assertNotSent(PublishedRecourse::class);
        Event::assertNotDispatched(EmailSentEvent::class);
    }

    public function test_falha_na_auditoria_nao_interrompe_o_consumer(): void
    {
        Mail::fake();
        SentrySdk::setCurrentHub(new Hub());
        Event::forget(EmailSentEvent::class);
        Event::listen(EmailSentEvent::class, fn () => throw new RuntimeException('banco indisponível'));

        $msgMock = $this->createMockAMQPMessage(json_encode([
            'email' => 'test@example.com',
            'agentId' => 123456,
            'opportunityName' => 'Test Opportunity',
        ]));
        $msgMock->shouldReceive('ack')->once()->andReturnNull();

        $this->invokeProcessMessage($msgMock);

        Mail::assertSent(PublishedRecourse::class);
    }

    private function invokeProcessMessage(MockInterface $msgMock): void
    {
        $command = new ConsumePublishedRecourseEmails;
        $command->setOutput($this->createMock(OutputStyle::class));

        $method = (new \ReflectionClass($command))->getMethod('processMessage');
        $method->invoke($command, $msgMock);
    }

    private function createMockAMQPMessage(string $body): MockInterface
    {
        $channelMock = Mockery::mock(AMQPChannel::class);

        $msgMock = Mockery::mock(AMQPMessage::class);
        $msgMock->shouldReceive('getBody')->andReturn($body);
        $msgMock->delivery_info = [
            'channel' => $channelMock,
            'delivery_tag' => 1,
        ];

        return $msgMock;
    }
}
