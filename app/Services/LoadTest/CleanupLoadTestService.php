<?php

namespace App\Services\LoadTest;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class CleanupLoadTestService
{
    /**
     * Apaga tudo que o teste de carga criou: reservas, assentos, setor, evento, indicadores, tokens e usuários.
     *
     * @param  list<int>  $userIds  organizador e compradores
     */
    public function execute(int $eventId, array $userIds): void
    {
        DB::transaction(function () use ($eventId, $userIds) {
            // Os itens saem em cascata com a reserva.
            DB::table('reservations')->where('event_id', $eventId)->delete();
            DB::table('event_stats')->where('event_id', $eventId)->delete();
            DB::table('seats')->where('event_id', $eventId)->delete();
            DB::table('sectors')->where('event_id', $eventId)->delete();
            DB::table('events')->where('id', $eventId)->delete();

            foreach (array_chunk($userIds, 500) as $chunk) {
                DB::table('customer_stats')->whereIn('user_id', $chunk)->delete();
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $chunk)->delete();
                DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $chunk)->delete();
                DB::table('users')->whereIn('id', $chunk)->delete();
            }
        });
    }
}
