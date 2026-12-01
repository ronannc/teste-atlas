# Spec: Organizadores

Status: **aprovada**

## 1. Objetivo

Permitir que o **admin** cadastre e gerencie organizadores, usuários que cadastram eventos e mapas de assentos. O organizador não tem dado próprio além do cadastro de usuário (nome, e-mail e senha).

Acesso, login e roles estão em `acesso-e-perfis`. As regras transversais estão em `.ai/guidelines/`.

## 2. Regras de negócio

1. **Só o admin cadastra organizadores.** Não há cadastro público de organizador, e organizador não cadastra outro organizador.
2. Todo organizador é um `User` com a role `organizer`. A role é definida pelo servidor, nunca vem da requisição.
3. Só o admin lista e remove organizadores. O organizador pode **ver e editar o próprio cadastro** (nome, e-mail e senha), e nunca o de outro.
4. Sempre que uma senha é definida ou trocada (cadastro pelo admin e `PATCH`), ela exige `password_confirmation` igual, como no autocadastro de cliente. Para trocar a **própria senha**, o organizador informa também a senha atual (`current_password`). O admin, ao editar um organizador, não precisa dela.
5. O e-mail é único em `users`, guardado em minúsculas.
6. As rotas `{organizer}` só resolvem usuários com a role `organizer`. Um id de admin ou de cliente devolve **404**, como se não existisse.
7. **Remoção** = anonimização + soft delete (ver seção 6). Os eventos do organizador continuam existindo, e a remoção é **bloqueada** enquanto ele tiver evento **em aberto** (`starts_at` no futuro); eventos que já aconteceram não bloqueiam. Essa checagem passa a valer quando a spec `eventos` for implementada.
8. A listagem é paginada (15 por padrão, `per_page` até 100).

## 3. Permissões

| Ação | Admin | Organizador | Cliente |
|---|---|---|---|
| Listar organizadores | sim | não | não |
| Cadastrar | sim | não | não |
| Ver um organizador | sim | só o próprio | não |
| Editar | sim | só o próprio | não |
| Remover | sim | não | não |

- As habilidades são os Gates nomeados `organizers.view-any`, `organizers.view`, `organizers.create`, `organizers.update` e `organizers.delete`. O admin passa **só pela role** (`Gate::before`), sem permissions, então **não há linhas em `permissions`** para este contexto.
- O acesso "só o próprio" vem da `OrganizerPolicy`: `view` e `update` liberam quando o usuário autenticado é o próprio organizador.

## 4. Endpoints

Prefixo `/api/v1`, todos com `auth:sanctum`. Controller: `OrganizerController` (`index`, `store`, `show`, `update`, `destroy`).

### `GET /organizers` (admin)

Query: `search` (parte do nome ou do e-mail), `sort` (`name`, `email` ou `created_at`; padrão `created_at`), `direction` (`asc` ou `desc`; padrão `desc`), `page` e `per_page` (1 a 100; padrão 15).

- **200**: lista paginada de `UserResource` (com `links` e `meta` padrão do Laravel).
- **403**: não é admin. **422**: parâmetro inválido.

### `POST /organizers` (admin)

| Campo | Regra |
|---|---|
| `name` | obrigatório, texto, máx. 255 |
| `email` | obrigatório, e-mail válido, único, máx. 255 |
| `password` | obrigatório, mínimo 8 caracteres |
| `password_confirmation` | obrigatório, igual a `password` |

- **201**: `UserResource` com `role: "organizer"`.
- **403** / **422**.

### `GET /organizers/{organizer}` (admin ou o próprio)

- **200**: `UserResource`. **403**: outro organizador, ou cliente. **404**: id inexistente ou que não é organizador.

### `PATCH /organizers/{organizer}` (admin ou o próprio)

Todos os campos são opcionais, mas ao menos um deve vir.

| Campo | Regra |
|---|---|
| `name` | texto, máx. 255 |
| `email` | e-mail válido, único (ignora o próprio), máx. 255 |
| `password` | mínimo 8 caracteres |
| `password_confirmation` | obrigatório quando `password` vem, igual a ela |
| `current_password` | **obrigatório quando o próprio organizador envia `password`**, e deve conferir com a senha atual |

- **200**: `UserResource` atualizado. Trocar a senha **revoga os outros tokens** do usuário.
- **403** / **404** / **422**.

### `DELETE /organizers/{organizer}` (admin)

- **204**: organizador anonimizado e removido. **403**: não é admin. **404**.
- **422**: bloqueado por evento em aberto (`starts_at` no futuro). Regra ativada com a spec `eventos`.

## 5. UserResource

Reaproveita o `UserResource` de `acesso-e-perfis`. Para organizador, `cpf` é sempre `null` e `has_cpf` é `false`.

## 6. Remoção e anonimização (LGPD)

Um único service, `AnonymizeUserService`, é chamado pelas remoções de organizador e de cliente:

- `name` vira "Usuário removido";
- `email` vira `anonimizado-{id}@anonimizado.invalid` (libera o e-mail original para um novo cadastro);
- `password` vira um hash aleatório; `cpf`, `cpf_hash` e `remember_token` viram `null`;
- todos os tokens do usuário são revogados;
- o registro recebe `deleted_at` (soft delete), preservando as chaves estrangeiras de eventos e do histórico.

Um usuário removido não consegue mais autenticar e não aparece nas listagens.

## 7. Modelo de dados

Sem tabela nova. Alteração em `users`: coluna `deleted_at` (soft deletes), com o model `User` usando `SoftDeletes`.

## 8. Casos de teste esperados (Pest, MySQL)

- admin cadastra organizador (201, role `organizer`, senha em hash, e-mail em minúsculas);
- organizador, cliente e visitante não cadastram (403 e 401);
- `role` enviada no corpo é ignorada;
- 422 para e-mail duplicado, senha curta, campos ausentes;
- listagem: só admin acessa, paginação (15 e `per_page`), teto de 100, `search`, `sort` e `direction`, e não lista admins nem clientes;
- `show`: admin vê qualquer um, organizador vê só o próprio (403 no de outro), id de cliente ou de admin dá 404;
- `update`: admin edita qualquer um sem `current_password`; organizador edita o próprio, exige `current_password` para trocar a senha e recebe 422 se errada; e-mail único ignora o próprio; trocar a senha revoga os outros tokens;
- `destroy`: só admin, 204, dados anonimizados e tokens revogados, usuário removido não autentica e some das listagens, e o e-mail original pode ser reutilizado;
- organizador removido continua referenciável por eventos (verificado na spec `eventos`).

## 9. Decisões confirmadas

Todos os pontos abaixo foram aprovados **como sugeridos**:

1. **Organizador edita o próprio cadastro** (nome, e-mail, senha) e vê o próprio registro. Sugestão: sim, sem poder se remover.
2. **Remoção como anonimização + soft delete**, bloqueada só quando há evento em aberto; eventos que já aconteceram não bloqueiam.
3. **Senha atual obrigatória** na troca da própria senha, e revogação dos outros tokens depois da troca.
4. **Filtros da listagem:** `search`, `sort` (`name`, `email`, `created_at`) e `direction`.
