<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Concerns\HasProtectedCpf;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

// `cpf` e `cpf_hash` ficam fora do $fillable de propósito: só mudam por setCpf().
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'cpf', 'cpf_hash'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasProtectedCpf, HasRoles, Notifiable, SoftDeletes;

    /** Colunas aceitas para ordenar as listagens de usuários. */
    public const SORTABLE = ['name', 'email', 'created_at'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'cpf' => 'encrypted',
        ];
    }

    /**
     * Busca por parte do nome ou do e-mail. Os curingas do LIKE digitados pelo usuário são escapados.
     *
     * @param  Builder<User>  $query
     */
    #[Scope]
    protected function search(Builder $query, ?string $term): void
    {
        if (blank($term)) {
            return;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        $query->where(fn (Builder $query) => $query
            ->where('name', 'like', $like)
            ->orWhere('email', 'like', $like));
    }

    /**
     * Ordenação segura: só colunas da lista SORTABLE, com o id como desempate estável.
     *
     * @param  Builder<User>  $query
     */
    #[Scope]
    protected function listingOrder(Builder $query, ?string $sort, ?string $direction): void
    {
        $column = in_array($sort, self::SORTABLE, true) ? $sort : 'created_at';
        $direction = $direction === 'asc' ? 'asc' : 'desc';

        $query->orderBy($column, $direction)->orderBy('id', $direction);
    }

    /**
     * Filtra por quem tem (true) ou não tem (false) CPF cadastrado.
     *
     * @param  Builder<User>  $query
     */
    #[Scope]
    protected function hasCpfFilter(Builder $query, bool $hasCpf): void
    {
        $hasCpf ? $query->whereNotNull('cpf_hash') : $query->whereNull('cpf_hash');
    }
}
