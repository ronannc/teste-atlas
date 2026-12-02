<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Indicadores de reservas do evento. Só a rotina de conciliação escreve aqui.
 *
 * @property int $event_id
 * @property int $reservations_count
 * @property int $confirmed_count
 * @property int $cancelled_count
 * @property int $expired_count
 * @property Carbon|null $updated_at
 */
class EventStats extends Model
{
    protected $table = 'event_stats';

    protected $primaryKey = 'event_id';

    public $incrementing = false;

    public const CREATED_AT = null;

    /** @var list<string> */
    protected $guarded = [];

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
