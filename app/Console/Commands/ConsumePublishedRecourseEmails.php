<?php

namespace App\Console\Commands;

use App\Events\EmailSentEvent;
use App\Mail\PublishedRecourse;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

class ConsumePublishedRecourseEmails extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'rabbitmq:consume-published-recourse-emails';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Consome os e-mails de recursos publicados da fila do RabbitMQ e os envia';

    /**
     * Execute the console command.
     *
     * @throws Exception
     */
    public function handle(): void
    {
        $queue = config('rabbitmq.queues.queue_published_recourses');
        $connection = new AMQPStreamConnection(
            config('rabbitmq.host'),
            config('rabbitmq.port'),
            config('rabbitmq.user'),
            config('rabbitmq.pass'),
            '/',
        );
        $channel = $connection->channel();

        $channel->exchange_declare(
            config('rabbitmq.exchange_default'),
            'direct',
            false,
            true,
            false
        );

        $channel->queue_declare(
            $queue,
            false,   // passive: false (cria se não existir)
            true,    // durable: true (igual à fila existente)
            false,   // exclusive: false (não deve ser exclusiva)
            false,   // auto_delete: false (não deletar automaticamente)
            false,   // nowait: false (espera confirmação)
            null,    // arguments: null (igual aos argumentos existentes)
            null     // ticket: null
        );
        // Vinculando
        $channel->queue_bind(
            $queue,
            config('rabbitmq.exchange_default'),
            config('rabbitmq.routing.plugin_published_recourses')
        );


        $this->info('🔄 Consumer iniciado. Aguardando mensagens...');
        Log::info('🔄 Consumer iniciado. Aguardando mensagens...');

        $channel->basic_consume(queue: $queue, callback: $this->processMessage(...));

        while ($channel->is_consuming()) {
            $channel->wait();
        }

        $channel->close();
        $connection->close();
    }

    private function sendEmail(array $data, PublishedRecourse $mailable): bool
    {
        try {
            Mail::to($data['email'])->send($mailable);
            return true;
        } catch (Exception $e) {
            \Sentry\captureMessage($e, \Sentry\Severity::info());
            Log::error('Erro ao processar a mensagem');
            return false;
        }
    }

    protected function processMessage(AMQPMessage $msg): void
    {
        $data = json_decode($msg->getBody(), true);
        $mailable = new PublishedRecourse($data);

        if ($this->sendEmail($data, $mailable)) {
            $msg->ack(); // Confirma o processamento
            $this->info("📧 E-mail enviado para: {$data['email']}");
            Log::info("📧 E-mail enviado para: {$data['email']}");
            $this->recordDispatch($data, $mailable);
            return;
        }

        $this->error("❌ Falha ao enviar e-mail para: {$data['email']}");
        Log::error("❌ Falha ao enviar e-mail para: {$data['email']}");
    }

    /**
     * Dispara o evento de auditoria do envio.
     *
     * Chamado após o ack: uma falha aqui não pode devolver a mensagem
     * à fila, senão o proponente receberia o e-mail de novo.
     */
    private function recordDispatch(array $data, PublishedRecourse $mailable): void
    {
        try {
            EmailSentEvent::dispatch(
                $data['email'],
                $mailable->envelope()->subject,
                PublishedRecourse::class,
                now(),
                [
                    'type' => 'published_recourse',
                    // Ausente em mensagens publicadas antes de o plugin Recourse enviar o campo
                    'recourse_id' => $data['recourseId'] ?? null,
                    'agent_id' => $data['agentId'] ?? null,
                    'opportunity_name' => $data['opportunityName'] ?? null,
                ],
                $mailable->render(),
            );
        } catch (Throwable $e) {
            \Sentry\captureException($e);
            Log::error('Falha ao registrar a auditoria do e-mail de recurso publicado', [
                'email' => $data['email'],
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
