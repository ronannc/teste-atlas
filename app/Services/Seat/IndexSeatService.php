<?php

namespace App\Services\Seat;

use App\Models\Event;
use App\Models\Seat;
use Illuminate\Pagination\LengthAwarePaginator;

class IndexSeatService
{
    /**
     * Assentos do evento ordenados por setor, fileira e número. A fileira ordena por tamanho e depois
     * por texto, para `Z` vir antes de `AA`.
     *
     * @param  array{sector_id?: int|string|null, row?: string|null, status?: string|null}  $filters
     * @return LengthAwarePaginator<int, Seat>
     */
    public function execute(Event $event, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return Seat::query()
            ->withStatus()
            ->where('seats.event_id', $event->getKey())
            ->with('sector')
            ->when($filters['sector_id'] ?? null, fn ($query, $sectorId) => $query->where('seats.sector_id', $sectorId))
            ->when($filters['row'] ?? null, fn ($query, $row) => $query->where('seats.row_label', strtoupper($row)))
            ->whereStatus($filters['status'] ?? null)
            ->orderBy('seats.sector_id')
            ->orderByRaw('CHAR_LENGTH(seats.row_label)')
            ->orderBy('seats.row_label')
            ->orderBy('seats.number')
            ->paginate($perPage);
    }
}
