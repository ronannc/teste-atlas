<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Indicadores de reservas do cliente. Só a rotina de conciliação escreve aqui.
 *
 * @property int $user_id
 * @property int $reservations_count
 * @property int $confirmed_count
 * @property int $cancelled_count
 * @property int $expired_count
 * @property Carbon|null $updated_at
 */
class CustomerStats extends Model
{
    protected $table = 'customer_stats';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    public const CREATED_AT = null;

    /** @var list<string> */
    protected $guarded = [];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
