<?php

use App\Exceptions\SeatUnavailableException;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use App\Services\LoadTest\PrepareLoadTestService;
use App\Services\Reservation\StoreReservationService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

/**
 * Faz o papel da API: resolve o comprador pelo token e reserva de verdade com o service, devolvendo 201 ou 409.
 */
function fakeApiWithRealReservations(): void
{
    Http::fake(function (Request $request) {
        $token = PersonalAccessToken::findToken(substr($request->header('Authorization')[0], 7));
        preg_match('#/events/(\d+)/reservations$#', $request->url(), $match);

        try {
            $reservation = app(StoreReservationService::class)->execute(
                $token->tokenable, Event::findOrFail((int) $match[1]), $request->data()['seat_ids'],
            );

            return Http::response(['data' => ['id' => $reservation->id]], 201);
        } catch (SeatUnavailableException $e) {
            return Http::response(['message' => $e->getMessage()], 409);
        }
    });
}

it('reserva de verdade, confere o banco e apaga o que criou', function (int $perOrder) {
    fakeApiWithRealReservations();

    $this->artisan('load:reserve-seats', ['--buyers' => 12, '--seats' => 4, '--seats-per-order' => $perOrder])
        ->expectsOutputToContain('nenhum assento foi reservado para duas pessoas')
        ->assertSuccessful();

    expect(Reservation::count())->toBe(0)
        ->and(Event::count())->toBe(0)
        ->and(User::where('email', 'like', '%@'.PrepareLoadTestService::EMAIL_DOMAIN)->count())->toBe(0);
})->with([1, 2]);

it('mantém os dados com --keep', function () {
    fakeApiWithRealReservations();

    $this->artisan('load:reserve-seats', ['--buyers' => 6, '--seats' => 2, '--keep' => true])->assertSuccessful();

    expect(Event::count())->toBe(1)
        ->and(Reservation::count())->toBe(2)
        ->and(User::where('email', 'like', '%@'.PrepareLoadTestService::EMAIL_DOMAIN)->count())->toBe(7);
});

it('falha quando a API confirma o mesmo assento para dois compradores', function () {
    // Uma API quebrada que diz 201 para todo mundo sem gravar nada.
    Http::fake(['*' => Http::response(['data' => []], 201)]);

    $this->artisan('load:reserve-seats', ['--buyers' => 5, '--seats' => 1])
        ->expectsOutputToContain('confirmado como reservado para 5 compradores')
        ->assertFailed();

    expect(Event::count())->toBe(0);
});

it('falha quando a API responde algo além de 201 e 409', function () {
    Http::fake(['*' => Http::response(['message' => 'erro'], 500)]);

    $this->artisan('load:reserve-seats', ['--buyers' => 3, '--seats' => 3])
        ->expectsOutputToContain('só 201 e 409 são esperados')
        ->assertFailed();
});

it('recusa números inválidos sem criar nada', function (array $options) {
    $this->artisan('load:reserve-seats', $options)->assertExitCode(2);

    expect(Event::count())->toBe(0);
})->with([
    'sem compradores' => [['--buyers' => 0]],
    'assentos demais' => [['--seats' => 10001]],
    'mais assentos por pedido que assentos' => [['--seats' => 2, '--seats-per-order' => 3]],
]);
