<?php

namespace App\Services\Sector;

use App\Models\Seat;
use App\Models\Sector;

class GenerateSeatsService
{
    private const BATCH_SIZE = 1000;

    /**
     * Gera os assentos do setor: fileiras A, B, ..., Z, AA, AB... e números de 1 a `seats_per_row`.
     * Insere em lotes. Chame dentro de uma transação, para o setor nunca nascer pela metade.
     *
     * @return int quantidade de assentos gerados
     */
    public function execute(Sector $sector): int
    {
        $batch = [];
        $total = 0;

        for ($row = 1; $row <= $sector->rows_count; $row++) {
            $label = Seat::rowLabel($row);

            for ($number = 1; $number <= $sector->seats_per_row; $number++) {
                $batch[] = [
                    'event_id' => $sector->event_id,
                    'sector_id' => $sector->getKey(),
                    'row_label' => $label,
                    'number' => $number,
                ];

                if (count($batch) === self::BATCH_SIZE) {
                    Seat::insert($batch);
                    $total += count($batch);
                    $batch = [];
                }
            }
        }

        if ($batch !== []) {
            Seat::insert($batch);
            $total += count($batch);
        }

        return $total;
    }
}
