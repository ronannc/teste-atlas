<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Uma execução da conciliação de reservas. A última concluída marca de onde a próxima parte.
 *
 * @property int $id
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 */
class StatsReconciliation extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
