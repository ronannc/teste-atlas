<?php

namespace Tests\Feature;

use App\Mail\PurchaseCancelledMail;
use App\Mail\TicketIssuedMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SendNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function ticketPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'to' => 'ana@example.com',
            'type' => 'ticket_issued',
            'data' => [
                'event_name' => 'Show do Atlas',
                'venue' => 'Teatro Central',
                'starts_at' => '2027-01-10T20:00:00Z',
                'tickets' => [
                    ['code' => 'TCK-123', 'label' => 'A-1', 'sector_name' => 'Pista'],
                ],
            ],
        ], $overrides);
    }

    /**
     * Liga a instabilidade, mas com todas as taxas zeradas.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function enableChaos(array $overrides = []): void
    {
        config(array_merge([
            'chaos.enabled' => true,
            'chaos.failure_rate' => 0,
            'chaos.duplicate_rate' => 0,
            'chaos.slow_rate' => 0,
            'chaos.latency_ms' => ['min' => 0, 'max' => 0],
        ], $overrides));
    }

    public function test_envia_o_email_de_ingresso_emitido(): void
    {
        $this->postJson('/api/notifications', $this->ticketPayload())
            ->assertOk()
            ->assertJson(['copies' => 1]);

        Mail::assertSent(TicketIssuedMail::class, 1);
        Mail::assertSent(TicketIssuedMail::class, fn ($mail) => $mail->hasTo('ana@example.com')
            && $mail->data['tickets'][0]['code'] === 'TCK-123');
    }

    public function test_envia_um_unico_email_com_todos_os_ingressos_da_compra(): void
    {
        $payload = $this->ticketPayload();
        $payload['data']['tickets'] = [
            ['code' => 'TCK-1', 'label' => 'A-1', 'sector_name' => 'Pista'],
            ['code' => 'TCK-2', 'label' => 'A-2', 'sector_name' => 'Pista'],
            ['code' => 'TCK-3'],
        ];

        $this->postJson('/api/notifications', $payload)->assertOk()->assertJson(['copies' => 1]);

        Mail::assertSent(TicketIssuedMail::class, 1);
        Mail::assertSent(TicketIssuedMail::class, function ($mail) {
            $html = $mail->render();

            return count($mail->data['tickets']) === 3
                && str_contains($html, 'TCK-1') && str_contains($html, 'TCK-2') && str_contains($html, 'TCK-3');
        });
    }

    public function test_envia_o_email_de_compra_cancelada_sem_exigir_codigo_de_ingresso(): void
    {
        $payload = $this->ticketPayload(['type' => 'purchase_cancelled']);
        unset($payload['data']['tickets']);

        $this->postJson('/api/notifications', $payload)->assertOk();

        Mail::assertSent(PurchaseCancelledMail::class, 1);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'e-mail inválido' => [['to' => 'nao-e-email'], 'to'],
            'tipo desconhecido' => [['type' => 'promocao'], 'type'],
            'sem nome do evento' => [['data' => ['event_name' => '']], 'data.event_name'],
            'ingresso sem código' => [['data' => ['tickets' => [['code' => '']]]], 'data.tickets.0.code'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidPayloads')]
    public function test_rejeita_payload_invalido(array $overrides, string $field): void
    {
        $this->postJson('/api/notifications', $this->ticketPayload($overrides))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        Mail::assertNothingSent();
    }

    public function test_ingresso_emitido_exige_a_lista_de_ingressos(): void
    {
        $semLista = $this->ticketPayload();
        unset($semLista['data']['tickets']);
        $listaVazia = $this->ticketPayload();
        $listaVazia['data']['tickets'] = [];

        $this->postJson('/api/notifications', $semLista)->assertUnprocessable()->assertJsonValidationErrors('data.tickets');
        $this->postJson('/api/notifications', $listaVazia)->assertUnprocessable()->assertJsonValidationErrors('data.tickets');

        Mail::assertNothingSent();
    }

    public function test_ignora_dados_fora_do_contrato_como_o_cpf(): void
    {
        $this->postJson('/api/notifications', $this->ticketPayload(['data' => ['cpf' => '12345678909']]))
            ->assertOk();

        Mail::assertSent(TicketIssuedMail::class, fn ($mail) => ! array_key_exists('cpf', $mail->data));
    }

    public function test_mascara_o_email_e_registra_a_chave_de_idempotencia_no_log(): void
    {
        Log::spy();

        $this->postJson('/api/notifications', $this->ticketPayload(), ['Idempotency-Key' => 'purchase-9'])
            ->assertOk();

        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => $context['to'] === 'a***@example.com'
            && $context['idempotency_key'] === 'purchase-9');
    }

    public function test_falha_com_500_ou_503_sem_enviar_o_email(): void
    {
        $this->enableChaos(['chaos.failure_rate' => 1]);

        $response = $this->postJson('/api/notifications', $this->ticketPayload());

        $this->assertContains($response->status(), [500, 503]);
        Mail::assertNothingSent();
    }

    public function test_entrega_o_mesmo_email_duas_vezes(): void
    {
        $this->enableChaos(['chaos.duplicate_rate' => 1]);

        $this->postJson('/api/notifications', $this->ticketPayload())
            ->assertOk()
            ->assertJson(['copies' => 2]);

        Mail::assertSent(TicketIssuedMail::class, 2);
    }

    public function test_demora_para_responder(): void
    {
        $this->enableChaos(['chaos.slow_rate' => 1, 'chaos.slow_ms' => ['min' => 300, 'max' => 300]]);

        $start = hrtime(true);
        $this->postJson('/api/notifications', $this->ticketPayload())->assertOk();
        $elapsedMs = (hrtime(true) - $start) / 1_000_000;

        $this->assertGreaterThanOrEqual(300, $elapsedMs);
    }

    public function test_nao_interfere_quando_todas_as_taxas_sao_zero(): void
    {
        $this->enableChaos();

        $this->postJson('/api/notifications', $this->ticketPayload())
            ->assertOk()
            ->assertJson(['copies' => 1]);
    }
}
