# Spec: Acesso e perfis

Status: **aprovada**

## 1. Objetivo

Definir como as pessoas entram no sistema (cadastro de cliente, login, logout, perfil próprio), quais perfis existem (roles), como as permissões são organizadas e como nasce o primeiro administrador.

Regras transversais (camadas, contrato da API, LGPD) estão em `.ai/guidelines/`. Esta spec só trata do que é específico de acesso e perfis.

## 2. Regras de negócio

1. Existem três roles: `admin`, `organizer` e `customer` (enum `App\Enums\RoleName`). Um usuário tem exatamente uma role neste escopo.
2. O **cliente se autocadastra** por rota pública. A role `customer` é atribuída pelo servidor. Qualquer campo `role` enviado pelo cliente é ignorado.
3. **Não existe cadastro público de organizador nem de admin.** Organizador é cadastrado por admin ou organizador (spec `organizadores`). O primeiro admin nasce por seeder ou comando (seção 6).
4. O CPF é **opcional** no autocadastro. Ele só é exigido na compra (spec `reserva-e-checkout`). As regras do CPF (validação, proteção, máscara) estão na spec `clientes`.
5. Autenticação por token pessoal do Sanctum (`Authorization: Bearer <token>`). Toda rota, exceto cadastro e login, exige `auth:sanctum`. Isso inclui a listagem de eventos e de assentos.
6. O `admin` é o perfil master: passa por qualquer verificação de permissão (`Gate::before`).
7. Os demais perfis só fazem o que suas **permissions** permitem, e as Policies também checam a **posse do recurso** (organizador só os próprios eventos, cliente só as próprias compras).
8. O login não revela se o e-mail existe: a mensagem de erro é a mesma para e-mail inexistente e senha errada.
9. Login e cadastro têm limite de tentativas (rate limit).
10. Logout revoga **apenas o token usado** na requisição.

## 3. Permissões

### Convenção

Nome da permission: `<recurso>.<ação>`, em kebab-case. Ações padrão: `view-any`, `view`, `create`, `update`, `delete`. Exemplo: `events.create`.

### Seeder

`RolePermissionSeeder` cria as roles e as permissions e as associa por `findOrCreate`, sendo **idempotente**. Cada spec de contexto acrescenta suas permissions ao seeder. Ao final ele limpa o cache de permissions do Spatie. O `admin` não recebe permissions individuais, porque passa pelo `Gate::before`.

### Matriz base (cresce a cada spec)

| Role | Permissions |
|---|---|
| `admin` | todas (via `Gate::before`) |
| `organizer` | definidas nas specs `organizadores`, `eventos`, `setores-e-assentos` |
| `customer` | definidas nas specs `clientes`, `eventos`, `setores-e-assentos`, `reserva-e-checkout` |

## 4. Endpoints

Prefixo `/api/v1`. Respostas de sucesso em API Resource (`data`). Erros no formato padrão do Laravel.

### `POST /auth/register` (público)

Cadastra um cliente.

| Campo | Regra |
|---|---|
| `name` | obrigatório, texto, máx. 255 |
| `email` | obrigatório, e-mail válido, único em `users`, guardado em minúsculas |
| `password` | obrigatório, mínimo 8 caracteres |
| `password_confirmation` | obrigatório, igual a `password` |
| `cpf` | opcional. Validação e proteção conforme spec `clientes` |

- **201**: usuário criado (ver `UserResource` na seção 5). **Não** devolve token: o cliente faz login em seguida.
- **422**: validação (e-mail duplicado, senha curta, CPF inválido ou já usado).
- **429**: limite de tentativas.

### `POST /auth/login` (público)

| Campo | Regra |
|---|---|
| `email` | obrigatório, e-mail |
| `password` | obrigatório |

- **200**: `{ "data": { "token": "...", "token_type": "Bearer", "user": UserResource } }`.
- **422**: credenciais inválidas (mensagem genérica em `errors.email`).
- **429**: limite de tentativas.

### `POST /auth/logout` (`auth:sanctum`)

- **204**: token atual revogado, e a partir daí ele devolve 401.
- **401**: sem token ou token inválido.

### `GET /me` (`auth:sanctum`)

- **200**: `UserResource` do usuário autenticado.
- **401**: sem token ou token inválido.

A atualização do próprio perfil (nome, senha, CPF) é tratada na spec `clientes`.

## 5. UserResource

| Campo | Observação |
|---|---|
| `id` | |
| `name` | |
| `email` | |
| `role` | nome da role (`admin`, `organizer` ou `customer`) |
| `cpf` | **mascarado** (ex.: `***.456.789-**`) ou `null`. Nunca o valor completo |
| `has_cpf` | booleano, útil para o cliente saber se pode comprar |
| `created_at` | |

Não expõe `password`, `remember_token`, `cpf_hash` nem o CPF completo.

## 6. Primeiro administrador

- **Service** `App\Services\User\CreateAdminService`, com `execute(string $name, string $email, string $password): User`.
  - Busca por e-mail e, se não existir, cria com a senha em hash. Se já existir, **não altera a senha** (idempotente).
  - Garante a role `admin`.
- **Seeder** `AdminUserSeeder` chama o service com `ADMIN_NAME`, `ADMIN_EMAIL` e `ADMIN_PASSWORD`, lidos via `config/admin.php` (nunca `env()` direto no código). Se o e-mail ou a senha estiverem vazios, o seeder **não cria nada** e avisa.
- **Comando** `php artisan app:create-admin` (opções `--name`, `--email`, `--password`; se faltarem, pergunta) chama o **mesmo service**.
- O `DatabaseSeeder` chama `RolePermissionSeeder` e depois `AdminUserSeeder`, e deixa de criar o "Test User" do esqueleto. O `init` do Docker roda os seeders, então a stack sobe já com o admin.
- `.env.example` traz valores de desenvolvimento para `ADMIN_*`, **que devem ser trocados em qualquer ambiente real**.

## 7. Modelo de dados

Já existem: `personal_access_tokens` (Sanctum) e as tabelas do Spatie (`roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions`).

Alteração em `users` (nova migration):

| Coluna | Tipo | Observação |
|---|---|---|
| `cpf` | `text`, nullable | criptografado (cast `encrypted`) |
| `cpf_hash` | `char(64)`, nullable, **único** | hash do CPF normalizado, para unicidade e busca sem expor o valor |

Detalhes do hash e da normalização na spec `clientes`.

## 8. Casos de teste esperados (Pest, MySQL)

**Cadastro**
- cria cliente, atribui `customer` e devolve 201 sem token e sem CPF completo;
- ignora `role` enviada no corpo (não vira admin nem organizador);
- 422 para e-mail duplicado, e-mail inválido, senha curta e confirmação diferente;
- aceita e ignora ausência de CPF; 429 após exceder o limite.

**Login e logout**
- login válido devolve token que acessa `/me`;
- e-mail inexistente e senha errada devolvem a **mesma** resposta 422;
- 429 após exceder o limite;
- logout devolve 204, e o mesmo token passa a receber 401, sem afetar outros tokens do usuário.

**Perfil**
- `/me` devolve role e CPF mascarado, e 401 sem token.

**Perfis e permissões**
- `hasRole` e `can` funcionam com usuário autenticado por token Sanctum (valida a combinação Sanctum + Spatie);
- `admin` passa por qualquer ability, inclusive sem permission atribuída;
- `organizer` e `customer` recebem 403 sem a permission correspondente;
- seeders de role e permission são idempotentes.

**Primeiro admin**
- service cria o admin com a role e **não** altera a senha se ele já existir;
- seeder sem `ADMIN_EMAIL` ou `ADMIN_PASSWORD` não cria nada;
- comando `app:create-admin` usa o mesmo service e é idempotente.

## 9. Decisões confirmadas

Todos os pontos abaixo foram aprovados **como sugeridos**:

1. **Expiração do token:** 24 horas (1440 minutos), com novo login depois.
2. **Rate limit:** login 5 por minuto por e-mail e IP; cadastro 10 por minuto por IP.
3. **Credencial inválida no login:** 422 (padrão do Laravel).
4. **Unicidade do CPF:** um CPF por conta (`cpf_hash` único). Detalhes na spec `clientes`.
5. **Valores de desenvolvimento do admin** no `.env.example`, para subir a stack sem passo manual.
