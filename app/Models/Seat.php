<?php

namespace App\Models;

use Database\Factories\SeatFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Seat extends Model
{
    /** @use HasFactory<SeatFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * Rótulo da fileira estilo planilha: 1 => A, 26 => Z, 27 => AA, 28 => AB...
     */
    public static function rowLabel(int $position): string
    {
        $label = '';

        for ($n = $position; $n > 0; $n = intdiv($n - 1, 26)) {
            $label = chr(65 + ($n - 1) % 26).$label;
        }

        return $label;
    }

    /** Ex.: `A-12`. */
    public function label(): string
    {
        return "{$this->row_label}-{$this->number}";
    }

    /** @return BelongsTo<Sector, $this> */
    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
