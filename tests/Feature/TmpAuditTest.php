<?php

// TEMPORÁRIO: medição de auditoria. Será removido ao final.

use App\Models\Event;
use App\Models\Sector;
use App\Models\User;
use App\Services\Sector\GenerateSeatsService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

function auditLog(string $line): void
{
    file_put_contents(storage_path('audit.txt'), $line.PHP_EOL, FILE_APPEND);
}

function auditMeasure($test, string $label, User $user, string $url): void
{
    app('auth')->forgetGuards();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $start = microtime(true);
    $response = $test->withToken($user->createToken('a')->plainTextToken)->getJson($url);
    $ms = round((microtime(true) - $start) * 1000);
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    // Descontamos a criação do token (insert) da contagem.
    $queries = collect($log)->reject(fn ($q) => str_contains($q['query'], 'personal_access_tokens') && str_starts_with($q['query'], 'insert'));
    $dupes = $queries->groupBy(fn ($q) => preg_replace('/\d+/', '?', $q['query']))->map->count()->filter(fn ($c) => $c > 2)->sortDesc()->take(2);

    auditLog(sprintf('%-46s status=%d queries=%-3d %4dms %s', $label, $response->status(), $queries->count(), $ms,
        $dupes->isEmpty() ? '' : 'REPETIDAS: '.$dupes->map(fn ($c, $q) => "{$c}x ".substr($q, 0, 70))->implode(' | ')));
}

test('audit', function () {
    @unlink(storage_path('audit.txt'));
    $this->seed(RolePermissionSeeder::class);

    $admin = User::factory()->admin()->create();
    $customer = User::factory()->customer()->create();
    $organizers = User::factory()->organizer()->count(60)->create();
    User::factory()->customer()->withCpf('529.982.247-25')->count(1)->create();
    User::factory()->customer()->count(59)->create();
    $org = $organizers->first();

    foreach ($organizers as $o) {
        Event::factory()->ownedBy($o)->count(2)->create();
    }
    $own = Event::factory()->ownedBy($org)->count(30)->create();
    $event = $own->first();

    $t = microtime(true);
    $sector = Sector::factory()->for($event)->create(['name' => 'Grande', 'rows_count' => 100, 'seats_per_row' => 100]);
    app(GenerateSeatsService::class)->execute($sector);
    auditLog(sprintf('geração de 10.000 assentos: %dms, pico de memória %.1f MB', (microtime(true) - $t) * 1000, memory_get_peak_usage(true) / 1048576));
    foreach (range(1, 5) as $i) {
        Sector::factory()->for($event)->create(['name' => "Setor $i"]);
    }

    foreach ([15, 100] as $pp) {
        auditMeasure($this, "GET /events admin per_page=$pp", $admin, "/api/v1/events?per_page=$pp");
        auditMeasure($this, "GET /events organizer per_page=$pp", $org, "/api/v1/events?per_page=$pp");
        auditMeasure($this, "GET /events customer per_page=$pp", $customer, "/api/v1/events?per_page=$pp");
        auditMeasure($this, "GET /organizers admin per_page=$pp", $admin, "/api/v1/organizers?per_page=$pp");
        auditMeasure($this, "GET /customers admin per_page=$pp", $admin, "/api/v1/customers?per_page=$pp");
        auditMeasure($this, "GET /events/{id}/sectors per_page=$pp", $customer, "/api/v1/events/{$event->id}/sectors?per_page=$pp");
        auditMeasure($this, "GET /events/{id}/seats (10k) per_page=$pp", $customer, "/api/v1/events/{$event->id}/seats?per_page=$pp");
    }
    auditMeasure($this, 'GET /events/{id}/seats?page=100 (offset 1485)', $customer, "/api/v1/events/{$event->id}/seats?page=100");
    auditMeasure($this, 'GET /events?search=a', $customer, '/api/v1/events?search=a');
    auditMeasure($this, 'GET /me', $customer, '/api/v1/me');

    auditLog('--- EXPLAIN ---');
    $plans = [
        'seats listagem' => ['select * from seats where event_id = ? order by sector_id, CHAR_LENGTH(row_label), row_label, number limit 15', [$event->id]],
        'seats por setor+fileira' => ['select * from seats where event_id = ? and sector_id = ? and row_label = ? order by sector_id, CHAR_LENGTH(row_label), row_label, number limit 15', [$event->id, $sector->id, 'B']],
        'seats count' => ['select count(*) from seats where event_id = ?', [$event->id]],
        'events do organizador' => ['select * from events where organizer_id = ? order by starts_at asc, id asc limit 15', [$org->id]],
        'events catálogo' => ['select * from events order by starts_at asc, id asc limit 15', []],
        'events busca LIKE' => ['select * from events where (name like ? or venue like ?) order by starts_at asc limit 15', ['%a%', '%a%']],
        'users organizers' => ["select users.* from users inner join model_has_roles on users.id = model_has_roles.model_id where model_has_roles.role_id = (select id from roles where name='organizer') and model_has_roles.model_type = 'App\\\\Models\\\\User' and users.deleted_at is null order by created_at desc, id desc limit 15", []],
    ];
    foreach ($plans as $name => [$sql, $bindings]) {
        foreach (DB::select('EXPLAIN '.$sql, $bindings) as $row) {
            auditLog(sprintf('%-26s table=%-15s type=%-6s key=%-40s rows=%-6s %s', $name, $row->table ?? '-', $row->type ?? '-', $row->key ?? 'NULL', $row->rows ?? '-', $row->Extra ?? ''));
        }
    }
    expect(true)->toBeTrue();
});
