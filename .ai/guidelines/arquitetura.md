# Arquitetura da API

## Camadas

Controller -> FormRequest -> Service -> Resource. Não existe camada de Actions nem de Repository.

- **Controller**: um por escopo, com todos os métodos (`index`, `store`, `show`, `update`, `destroy`). Ex.: `EventController`, `CustomerController`, `OrganizerController`. Só autoriza, chama o service e monta a resposta.
- **FormRequest**: validação de entrada, um por operação (`IndexEventRequest`, `StoreEventRequest`, `UpdateEventRequest`).
- **Service**: responsabilidade única, **um por operação** em cada contexto: `IndexXService`, `StoreXService`, `UpdateXService`, `DestroyXService`. Cada um tem um único método público `execute()`. Recebe o array já validado (sem DTO), executa a regra de negócio e abre a própria transação quando grava. Não conhece `Request` nem `Response`.
- **Resource**: toda resposta passa por API Resource. Nunca devolva o model direto.
- O `show` não tem service: usa route model binding, autorização por Policy e Resource.

## Estrutura de pastas

```
app/Enums/                        enums (RoleName: admin, organizer, customer)
app/Http/Controllers/Api/V1/
app/Http/Requests/Api/V1/<Contexto>/
app/Http/Resources/Api/V1/
app/Services/<Contexto>/
app/Policies/
app/Concerns/                     traits compartilhadas
app/Exceptions/                   exceções de domínio
routes/api.php                    prefixo v1
tests/Feature/Api/V1/<Contexto>/  um arquivo por operação
```

## Autenticação e autorização

- Autenticação: Laravel Sanctum (token pessoal). Rotas protegidas usam `auth:sanctum`.
- Perfis e permissões: Spatie laravel-permission (roles e permissions associadas ao usuário). Roles: `admin`, `organizer`, `customer` (enum `App\Enums\RoleName`).
- `admin` é o perfil master, com todas as permissões do sistema. **Ele é identificado só pela role:** o `Gate::before` libera qualquer verificação e o admin **nunca recebe permissions** (nem direta, nem pela role). Por isso:
  - permission só existe quando uma role não-admin a possui (ex.: `events.view-any` do cliente, `events.manage-own` do organizador); o que é exclusivo do admin não ganha linha em `permissions`;
  - autorize **sempre pelo Gate** (`can()`, `Gate::allows/authorize` e o middleware `can:`). **Nunca** use `hasPermissionTo()` nem os middlewares `permission:` e `role_or_permission:` do Spatie: eles não passam pelo Gate e devolvem `false` para o admin.
- **Onde autorizar:** no `authorize()` do FormRequest quando a rota tem FormRequest (assim a autorização vem **antes** da validação: 403 antes de 422), e com `Gate::authorize(...)` no controller nas rotas sem FormRequest (ex.: `show`).
- **Policies por contexto, mesmo model:** organizadores e clientes são o mesmo model (`User`), então uma Policy por model não serve. Cada Policy (`OrganizerPolicy`, `CustomerPolicy`) é ligada a **Gates nomeados** `<contexto>.<ação>` (ex.: `organizers.view`), os mesmos nomes das permissions. Eles são registrados no `AppServiceProvider`. Use sempre `Gate::allows/authorize('organizers.update', $organizer)`.
- **Route binding por role:** `{organizer}` e `{customer}` só resolvem `User` com a role certa e não removido; qualquer outro id responde 404.
- **Atualização é PATCH** (parcial). Registre a rota `update` explicitamente com `Route::patch` e exclua `update` do `apiResource`, para não expor também o PUT.
- **Remoção de pessoa = anonimização + soft delete** (`AnonymizeUserService`). Nunca apague o registro de fato.
- Autorização por Policies (e Gates quando a regra não é de um model). As Policies consultam permissions/roles do Spatie e também a posse do recurso: organizador só acessa os próprios eventos, cliente só as próprias compras.
- Quem pode cadastrar o quê: **cliente se autocadastra (rota pública)**. **Organizador só é cadastrado por admin.**

## Convenções

- **Traits de FormRequest** (em `app/Concerns`): `NormalizesEmail` (e-mail em minúsculas), `RequiresAtLeastOneField` (PATCH exige ao menos um campo, usado dentro de `after()`) e `ActsOnOwnRecord` (`isOwnRecord('organizer')`, para exigir a senha atual só quando o usuário edita o próprio cadastro). Reaproveite-as. As **regras de validação ficam inline** em `rules()` de propósito: o Scramble lê o `rules()` literalmente para gerar a documentação.
- **Análise estática:** `make stan` (Larastan, nível 6) deve ficar limpo. Scopes de Eloquent recebem `@param Builder<Model> $query`, e atributos com cast de data são declarados em `@property` na classe do model.

- **Regra de negócio fica no service, não no banco.** Relações entre campos (ex.: a venda abre antes do início do evento) são validadas em um service (`ValidateEventDatesService`) e respondem 422. O banco garante só integridade estrutural: chaves estrangeiras, `unique` e `NOT NULL`. Não crie `CHECK` para regra de negócio.
- **Concorrência e locks (InnoDB, REPEATABLE READ):** trave linhas **pela chave primária**, sempre em **ordem crescente de id**. Para remover ou atualizar, ache os ids com uma leitura comum e apague/atualize **pela chave primária**: um `DELETE`/`UPDATE`/`SELECT ... FOR UPDATE` filtrando por coluna indexada (sobretudo por chave que pode não existir) trava intervalos (gap locks) e pode formar deadlock ou bloquear reservas novas. Quando a condição pode mudar entre a busca e a escrita, reavalie-a na própria escrita (`whereIn('reservation_id', subconsulta)`). Antes de "otimizar" uma dessas consultas, leia os comentários do `StoreReservationService`.
- **Esperas de lock curtas:** `DB_LOCK_WAIT_TIMEOUT` (padrão 1 s) é definida na conexão (`config/database.php`). Transações disputadas usam `DB::transaction($fn, attempts: 3)` e traduzem deadlock e espera esgotada em 409.
- **Exceções de resposta:** `BusinessRuleException` (422, `message`), `ConflictException` (409, `message`) e `SeatUnavailableException` (409, `message` e `seat_ids`).
- **Notificações:** o envio é job (`app/Jobs`), o estado do provedor é um circuit breaker no Redis e toda mudança passa por `app/Services/Notification`. Não chame o provedor dentro da transação da compra.
- **Rotinas agendadas** ficam em `app/Console/Commands` (finas) chamando um service; a agenda está em `routes/console.php`. Devem ser **idempotentes** e não podem ser parte da correção do que o cliente vê (a disponibilidade é decidida pela data).
- Models usam `$fillable`/atributos do Laravel e relacionamentos tipados. Evite lógica de negócio em models.
- Regras de domínio que falham lançam exceções em `app/Exceptions`, tratadas para resposta HTTP adequada.
- Código formatado com Pint (`make pint`).
