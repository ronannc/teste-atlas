<?php

namespace App\Services\Customer;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

class IndexCustomerService
{
    /**
     * @param  array{search?: string|null, has_cpf?: bool|string|int|null, sort?: string|null, direction?: string|null}  $filters
     * @return LengthAwarePaginator<int, User>
     */
    public function execute(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return User::query()
            ->role(RoleName::Customer->value)
            ->with('roles')
            ->search($filters['search'] ?? null)
            ->when(
                isset($filters['has_cpf']),
                fn ($query) => $query->hasCpfFilter(filter_var($filters['has_cpf'], FILTER_VALIDATE_BOOLEAN)),
            )
            ->listingOrder($filters['sort'] ?? null, $filters['direction'] ?? null)
            ->paginate($perPage);
    }
}
