<?php

namespace App\Services\LoadTest;

use App\Enums\RoleName;
use App\Models\Event;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\User;
use App\Services\Sector\GenerateSeatsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PrepareLoadTestService
{
    /** Domínio dos e-mails criados: é por ele que a limpeza sabe o que é do teste de carga. */
    public const EMAIL_DOMAIN = 'load.test';

    public function __construct(private readonly GenerateSeatsService $generateSeats) {}

    /**
     * Monta o cenário do teste de carga: um organizador, um evento com a venda já aberta, um setor com os
     * assentos pedidos e os compradores, cada um com CPF válido e token próprio.
     *
     * @return array{event_id: int, organizer_id: int, seat_ids: list<int>, buyers: list<array{id: int, token: string}>}
     */
    public function execute(int $buyers, int $seats): array
    {
        return DB::transaction(function () use ($buyers, $seats) {
            // Um hash só para todos: o login nunca é usado, e o bcrypt de cada comprador atrasaria a preparação.
            $password = Hash::make(Str::random(32));
            $run = Str::lower(Str::random(8));

            $organizer = $this->makeUser("load-{$run}-organizer", $password, RoleName::Organizer);

            $event = new Event([
                'name' => "Teste de carga {$run}",
                'description' => 'Evento criado pelo comando load:reserve-seats.',
                'venue' => 'Teste de carga',
                'starts_at' => now()->addDay(),
                'sales_open_at' => now()->subMinute(),
            ]);
            $event->forceFill(['organizer_id' => $organizer->getKey()])->save();

            $seatsPerRow = min($seats, 100);
            $sector = new Sector;
            $sector->forceFill([
                'event_id' => $event->getKey(),
                'name' => 'Carga',
                'price_cents' => 10000,
                'rows_count' => (int) ceil($seats / $seatsPerRow),
                'seats_per_row' => $seatsPerRow,
            ])->save();
            $this->generateSeats->execute($sector);

            /** @var list<int> $seatIds */
            $seatIds = Seat::query()->where('sector_id', $sector->getKey())->orderBy('id')->limit($seats)->pluck('id')->all();

            $cpfs = $this->distinctCpfs($buyers);
            $buyerList = [];

            for ($i = 1; $i <= $buyers; $i++) {
                $user = $this->makeUser("load-{$run}-{$i}", $password, RoleName::Customer, $cpfs[$i - 1]);
                $buyerList[] = ['id' => $user->getKey(), 'token' => $user->createToken('load-test')->plainTextToken];
            }

            return [
                'event_id' => $event->getKey(),
                'organizer_id' => $organizer->getKey(),
                'seat_ids' => $seatIds,
                'buyers' => $buyerList,
            ];
        });
    }

    private function makeUser(string $localPart, string $password, RoleName $role, ?string $cpf = null): User
    {
        $user = new User(['name' => $localPart, 'email' => $localPart.'@'.self::EMAIL_DOMAIN, 'password' => $password]);

        if ($cpf !== null) {
            $user->setCpf($cpf);
        }

        $user->save();
        $user->assignRole($role);

        return $user;
    }

    /**
     * CPFs válidos e distintos (o `cpf_hash` é único).
     *
     * @return list<string>
     */
    private function distinctCpfs(int $count): array
    {
        $cpfs = [];

        while (count($cpfs) < $count) {
            $base = (string) random_int(100000000, 999999999);

            // CPF com todos os dígitos iguais é inválido.
            if (count(array_unique(str_split($base))) === 1) {
                continue;
            }

            $cpfs[$base] = $base.$this->checkDigit($base).$this->checkDigit($base.$this->checkDigit($base));
        }

        return array_values($cpfs);
    }

    private function checkDigit(string $digits): int
    {
        $sum = 0;
        $weight = strlen($digits) + 1;

        foreach (str_split($digits) as $digit) {
            $sum += (int) $digit * $weight--;
        }

        $rest = ($sum * 10) % 11;

        return $rest === 10 ? 0 : $rest;
    }
}
