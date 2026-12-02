<?php

namespace App\Http\Requests\Api\V1\Event;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class SalesReportEventRequest extends FormRequest
{
    /** Maior intervalo aceito, para a série por dia não crescer sem limite. */
    public const MAX_RANGE_DAYS = 366;

    public function authorize(): bool
    {
        return Gate::allows('viewSalesReport', $this->route('event'));
    }

    /**
     * Os dois filtros são opcionais: sem eles, o relatório cobre toda a vida do evento.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /**
             * Vendas confirmadas a partir deste dia (início do dia, UTC). Formato `AAAA-MM-DD`.
             *
             * @example 2026-12-01
             */
            'from' => ['nullable', 'date_format:Y-m-d'],
            /**
             * Vendas confirmadas até este dia, inclusive (fim do dia, UTC). Formato `AAAA-MM-DD`. O intervalo
             * entre `from` e `to` vai até 366 dias.
             *
             * @example 2026-12-31
             */
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->filled(['from', 'to'])) {
                return;
            }

            if (Carbon::parse($this->input('from'))->diffInDays(Carbon::parse($this->input('to'))) > self::MAX_RANGE_DAYS) {
                $validator->errors()->add('to', 'O intervalo do relatório pode ter no máximo '.self::MAX_RANGE_DAYS.' dias.');
            }
        }];
    }
}
