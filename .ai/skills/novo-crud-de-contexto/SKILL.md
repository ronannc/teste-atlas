---
name: novo-crud-de-contexto
description: "Cria o CRUD de um novo contexto da API (ex.: eventos, clientes, organizadores) seguindo o padrão do projeto: controller por escopo, FormRequests, quatro services com execute(), Resource, Policy e testes Pest. Use ao criar qualquer recurso novo em /api/v1."
---

# Novo CRUD de contexto

Siga a ordem abaixo. Antes de começar, **confirme com o usuário** os campos, as permissões e as regras do contexto, e ative a skill `laravel-best-practices`. Rode tudo pelos containers (`make artisan c="..."`).

1. **Model, migration e factory**: `make artisan c="make:model Nome -mf"`. Tipos corretos, chaves estrangeiras, índices para filtros comuns.
2. **Policy**: `app/Policies/NomePolicy.php`, com as habilidades `viewAny`, `view`, `create`, `update` e `delete`. Consulta roles/permissions do Spatie e a posse do recurso (organizador só o que é dele). Se o contexto compartilha o model com outro (como `User`), ligue a Policy a Gates nomeados `<contexto>.<ação>` no `AppServiceProvider` e acrescente as permissions ao `RolePermissionSeeder`.
3. **FormRequests** em `app/Http/Requests/Api/V1/Nome/`: `IndexNomeRequest` (filtros, busca e `per_page` inteiro entre 1 e 100), `StoreNomeRequest` e `UpdateNomeRequest`. Reaproveite as traits de `app/Concerns` (`NormalizesEmail`, `RequiresAtLeastOneField`, `ActsOnOwnRecord`) e acrescente o nome amigável dos campos novos em `lang/pt_BR/validation.php` (`attributes`).
4. **Services** em `app/Services/Nome/`, um por operação, cada um com um único método `execute()` que recebe o array validado:
   - `IndexNomeService::execute(array $filters, int $perPage)` devolve um paginador (15 por padrão).
   - `StoreNomeService::execute(array $data, User $actor)`, `UpdateNomeService::execute(Nome $nome, array $data)` e `DestroyNomeService::execute(Nome $nome)`. Quem grava abre `DB::transaction`.
5. **Resource**: `app/Http/Resources/Api/V1/NomeResource.php`. Nunca devolva o model direto.
6. **Controller** `app/Http/Controllers/Api/V1/NomeController.php` com `index`, `store`, `show`, `update` e `destroy`. A autorização fica no `authorize()` do FormRequest (403 antes de 422); nas rotas sem FormRequest (como `show`), use `Gate::authorize(...)` no controller. Cada método chama o service e devolve o Resource:

```php
public function store(StoreNomeRequest $request, StoreNomeService $service): JsonResponse
{
    Gate::authorize('create', Nome::class);

    $nome = $service->execute($request->validated(), $request->user());

    return NomeResource::make($nome)->response()->setStatusCode(201);
}
```

7. **Rotas** em `routes/api.php`, dentro do grupo `v1`, com `auth:sanctum` (exceto rotas públicas, como o cadastro de cliente). Use `apiResource(...)->except('update')` mais `Route::patch(...)`, porque a atualização é só PATCH.
8. **Testes Pest** em `tests/Feature/Api/V1/Nome/`, um arquivo por operação, cobrindo sucesso, 401, 403, 422 e acesso ao recurso de outro dono. Autentique com o helper `actingWithToken($user)` (token real e guard limpo). Rode `make test`, `make pint` e `make stan`. Confirme que os testes protegem de verdade: quebre de propósito a Policy ou o binding (edite o arquivo, não use `sed`) e veja a suíte falhar antes de restaurar.
9. **Documentação (Scramble)**: ela é gerada do código, então documente enquanto escreve: docblock em português nos métodos do controller (resumo na primeira linha, depois as regras de permissão e bloqueios), comentário `/** */` com `@example` nas regras dos FormRequests e tipos claros no Resource. Abra `http://localhost:8000/docs/api` e confira as rotas novas, inclusive o cadeado (Bearer) nas protegidas.
