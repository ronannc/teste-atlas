<?php

namespace Database\Seeders;

use App\Enums\RoleName;
use App\Models\Event;
use App\Models\Sector;
use App\Models\User;
use App\Services\Event\RebuildEventSalesService;
use App\Services\Sector\GenerateSeatsService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Volume para o relatório de vendas: um evento com ~200 mil ingressos vendidos (`SALES_SEED_TICKETS` muda o número),
 * espalhados em 30 dias com o pico na abertura da venda, mais algumas compras canceladas e reservas vencidas.
 *
 * Não faz parte do DatabaseSeeder (é pesado): rode `make seed-sales`. Roda uma vez; para refazer, apague o evento
 * "Relatório de vendas (seed)". Os dados são repetíveis (semente fixa do gerador aleatório).
 */
class SalesReportSeeder extends Seeder
{
    public const EVENT_NAME = 'Relatório de vendas (seed)';

    private const CUSTOMERS = 2000;

    private const BATCH = 1000;

    /** Setores de até 100 x 100 assentos, com cinco faixas de preço (em centavos). */
    private const PRICES = [30000, 22000, 15000, 9000, 5000];

    public function run(GenerateSeatsService $generateSeats): void
    {
        if (Event::query()->where('name', self::EVENT_NAME)->exists()) {
            $this->command?->warn('O evento do seed de vendas já existe: nada a fazer.');

            return;
        }

        DB::disableQueryLog();
        mt_srand(20261202);

        $target = max(1, (int) (getenv('SALES_SEED_TICKETS') ?: 200000));
        $now = now()->startOfSecond();
        $opensAt = $now->copy()->subDays(30);

        $this->command?->info("Gerando {$target} ingressos...");

        $organizerId = $this->organizer();
        $customerIds = $this->customers();
        $eventId = $this->event($organizerId, $opensAt, $now);
        $seats = $this->sectorsAndSeats($eventId, (int) ceil($target / 0.9), $generateSeats);

        $this->sales($eventId, $customerIds, $seats, $target, $opensAt);

        // As linhas do seed têm datas antigas e a conciliação só olha o que mudou: constrói o resumo de uma vez.
        $this->command?->info('Construindo o resumo de vendas...');
        app(RebuildEventSalesService::class)->execute($eventId);

        $this->command?->info('Pronto: evento "'.self::EVENT_NAME."\" (id {$eventId}).");
    }

    private function organizer(): int
    {
        $user = new User(['name' => 'Organizador do seed', 'email' => 'sales-seed-organizer@seed.test', 'password' => Hash::make(Str::random(32))]);
        $user->save();
        $user->assignRole(RoleName::Organizer);

        return $user->getKey();
    }

    /**
     * @return list<int>
     */
    private function customers(): array
    {
        $password = Hash::make(Str::random(32));
        $now = now();
        $rows = [];

        for ($i = 1; $i <= self::CUSTOMERS; $i++) {
            $rows[] = ['name' => "Cliente do seed {$i}", 'email' => "sales-seed-customer-{$i}@seed.test", 'password' => $password, 'created_at' => $now, 'updated_at' => $now];
        }

        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            DB::table('users')->insert($chunk);
        }

        /** @var list<int> $ids */
        $ids = DB::table('users')->where('email', 'like', 'sales-seed-customer-%@seed.test')->orderBy('id')->pluck('id')->all();
        $roleId = Role::findByName(RoleName::Customer->value)->getKey();

        foreach (array_chunk($ids, self::BATCH) as $chunk) {
            DB::table('model_has_roles')->insert(array_map(fn (int $id) => ['role_id' => $roleId, 'model_type' => User::class, 'model_id' => $id], $chunk));
        }

        return $ids;
    }

    private function event(int $organizerId, Carbon $opensAt, Carbon $now): int
    {
        $event = new Event(['name' => self::EVENT_NAME, 'description' => 'Volume para medir o relatório de vendas.', 'venue' => 'Estádio do seed', 'starts_at' => $now->copy()->addDays(10), 'sales_open_at' => $opensAt]);
        $event->forceFill(['organizer_id' => $organizerId])->save();

        return $event->getKey();
    }

    /**
     * Cria setores de até 100 x 100 assentos até somar a capacidade pedida, e devolve os assentos com o preço.
     *
     * @return list<array{id: int, price: int}>
     */
    private function sectorsAndSeats(int $eventId, int $capacity, GenerateSeatsService $generateSeats): array
    {
        $created = 0;
        $index = 0;

        while ($created < $capacity) {
            $remaining = $capacity - $created;
            $rows = min(100, (int) ceil($remaining / 100));
            $perRow = min(100, $remaining);

            $sector = new Sector;
            $sector->forceFill([
                'event_id' => $eventId,
                'name' => 'Setor '.++$index,
                'price_cents' => self::PRICES[($index - 1) % count(self::PRICES)],
                'rows_count' => $rows,
                'seats_per_row' => $perRow,
            ])->save();

            $created += $generateSeats->execute($sector);
        }

        $seats = [];

        foreach (DB::table('seats')->join('sectors', 'sectors.id', '=', 'seats.sector_id')->where('seats.event_id', $eventId)
            ->orderBy('seats.id')->select('seats.id', 'sectors.price_cents')->cursor() as $row) {
            $seats[] = ['id' => $row->id, 'price' => $row->price_cents];
        }

        return $seats;
    }

    /**
     * Vende `$target` assentos em reservas de 1 a 4, e acrescenta cancelamentos e reservas vencidas (só cabeçalho).
     *
     * @param  list<int>  $customerIds
     * @param  list<array{id: int, price: int}>  $seats
     */
    private function sales(int $eventId, array $customerIds, array $seats, int $target, Carbon $opensAt): void
    {
        shuffle($seats);

        $cpf = '52998224725';
        $encryptedCpf = Crypt::encryptString($cpf);
        $cpfHash = User::hashCpf($cpf);
        $nextReservationId = (int) DB::table('reservations')->max('id') + 1;
        $cursor = 0;
        $sold = 0;
        $reservations = $items = $tickets = [];

        while ($sold < $target) {
            $size = min($this->reservationSize(), $target - $sold);
            $userId = $customerIds[mt_rand(0, count($customerIds) - 1)];
            $confirmedAt = $this->salesMoment($opensAt);
            $reservationId = $nextReservationId++;
            $total = 0;

            for ($i = 0; $i < $size; $i++) {
                $seat = $seats[$cursor++];
                $total += $seat['price'];
                $items[] = ['reservation_id' => $reservationId, 'seat_id' => $seat['id'], 'price_cents' => $seat['price']];
                $tickets[] = [
                    'reservation_id' => $reservationId, 'event_id' => $eventId, 'seat_id' => $seat['id'], 'user_id' => $userId,
                    'price_cents' => $seat['price'], 'code' => bin2hex(random_bytes(16)), 'cpf' => $encryptedCpf, 'cpf_hash' => $cpfHash,
                    'created_at' => $confirmedAt,
                ];
            }

            $sold += $size;
            $reservations[] = $this->reservationRow($reservationId, $userId, $eventId, $size, $total, $confirmedAt);

            // De cada ~33 compras uma foi cancelada depois e outra reserva venceu: só o cabeçalho sobra.
            if (mt_rand(1, 33) === 1) {
                $reservations[] = $this->reservationRow($nextReservationId++, $userId, $eventId, $size, $total, $confirmedAt, cancelledAt: $this->salesMoment($opensAt));
                $reservations[] = $this->reservationRow($nextReservationId++, $userId, $eventId, 1, $seats[0]['price'], null);
            }

            if (count($reservations) >= self::BATCH) {
                $this->flush($reservations, $items, $tickets);
            }
        }

        $this->flush($reservations, $items, $tickets);
    }

    /**
     * @param  array<int, array<string, mixed>>  $reservations
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array<string, mixed>>  $tickets
     */
    private function flush(array &$reservations, array &$items, array &$tickets): void
    {
        DB::transaction(function () use (&$reservations, &$items, &$tickets) {
            DB::table('reservations')->insert($reservations);

            foreach (array_chunk($items, 2000) as $chunk) {
                DB::table('reservation_items')->insert($chunk);
            }

            foreach (array_chunk($tickets, 1000) as $chunk) {
                DB::table('tickets')->insert($chunk);
            }
        });

        $reservations = $items = $tickets = [];
    }

    /**
     * @return array<string, mixed>
     */
    private function reservationRow(int $id, int $userId, int $eventId, int $seatCount, int $total, ?Carbon $confirmedAt, ?Carbon $cancelledAt = null): array
    {
        $createdAt = ($confirmedAt ?? $this->salesMoment(now()->subDays(30)))->copy()->subMinutes(2);

        return [
            'id' => $id, 'user_id' => $userId, 'event_id' => $eventId, 'seat_count' => $seatCount, 'total_cents' => $total,
            'expires_at' => $createdAt->copy()->addMinutes(10), 'confirmed_at' => $confirmedAt, 'cancelled_at' => $cancelledAt,
            'created_at' => $createdAt, 'updated_at' => $cancelledAt ?? $confirmedAt ?? $createdAt,
        ];
    }

    /** Pesos: 40% de 1 assento, 30% de 2, 20% de 3 e 10% de 4. */
    private function reservationSize(): int
    {
        $roll = mt_rand(1, 100);

        return $roll <= 40 ? 1 : ($roll <= 70 ? 2 : ($roll <= 90 ? 3 : 4));
    }

    /** Momento da venda: decai exponencialmente a partir da abertura (a maioria vende nos primeiros dias). */
    private function salesMoment(Carbon $opensAt): Carbon
    {
        $days = min(29.9, -log(1 - mt_rand(0, 999999) / 1000000) * 4);

        return $opensAt->copy()->addSeconds((int) ($days * 86400));
    }
}
