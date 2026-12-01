# Spec: Clientes

Status: **aprovada**

## 1. Objetivo

Definir a gestão dos clientes (compradores) depois do **autocadastro**, que já existe em `acesso-e-perfis` (`POST /auth/register`). Esta spec cobre ver, editar e remover clientes, e formaliza o tratamento do **CPF**, o único dado pessoal extra do comprador.

As regras transversais estão em `.ai/guidelines/`.

## 2. Regras de negócio

1. **O cliente se autocadastra.** Não existe cadastro de cliente pelo admin nem por organizador, então o `CustomerController` não tem `store`.
2. O admin lista, vê, edita e remove qualquer cliente. O **cliente vê, edita e remove só o próprio cadastro**. Organizador não acessa clientes.
3. Todo cliente é um `User` com a role `customer`. As rotas `{customer}` só resolvem usuários com essa role. Outro id devolve **404**.
4. E-mail único e em minúsculas, como no cadastro.
5. Trocar a senha exige `password_confirmation` igual, como no autocadastro. Trocar a **própria senha** exige também `current_password`. O admin, ao editar, não precisa dela. Trocar a senha revoga os outros tokens do usuário.
6. O **CPF é opcional** no cadastro e no perfil. A **compra o exige** (spec `reserva-e-checkout`): sem CPF, a API recusa a compra com erro pedindo que o cliente atualize o cadastro. Ao emitir o ingresso, o CPF do cadastro é copiado para ele.
7. **Remoção** = anonimização + soft delete (`AnonymizeUserService`, ver `organizadores`, seção 6), **sem trava por compras**. A conta deixa de existir, mas **os ingressos já emitidos e não usados continuam válidos**: cada ingresso guarda o próprio código e a própria cópia do CPF, e a validação na entrada (spec `reserva-e-checkout`) não depende do cadastro. As **reservas temporárias em andamento** do cliente são canceladas e os assentos voltam à venda. O cliente que se remove informa a própria senha (`password`) para confirmar.
8. A listagem é paginada (15 por padrão, `per_page` até 100).

## 3. CPF e LGPD

| Aspecto | Regra |
|---|---|
| Entrada | Aceita com ou sem pontuação. É normalizado para 11 dígitos |
| Validação | 11 dígitos, não pode ser sequência repetida e os dois dígitos verificadores devem conferir (`ValidCpf`) |
| Unicidade | Um CPF por conta, pelo `cpf_hash` (`UniqueCpf`), ignorando o próprio usuário na edição |
| Armazenamento | `cpf` criptografado (cast `encrypted`) e `cpf_hash` = HMAC-SHA256 do CPF normalizado com a `APP_KEY` |
| Respostas | Sempre **mascarado** (`***.982.247-**`) e o `has_cpf`. O valor completo e o hash nunca saem pela API |
| Logs | O CPF nunca é registrado. `cpf`, `cpf_hash`, `password` e `current_password` entram na lista `dontFlash` das exceções |
| Provedor de notificação | O CPF **nunca** vai no payload enviado ao provedor |
| Remoção do CPF | `cpf: null` no `PATCH` remove CPF e hash do cadastro. Ingressos já emitidos mantêm a própria cópia |
| Anonimização | A remoção do cliente zera `cpf` e `cpf_hash` **do cadastro**. O CPF copiado em ingressos já emitidos permanece, para a conferência na entrada |
| CPF no ingresso | Cópia criptografada feita na emissão. O ingresso, e com ele a cópia do CPF, só é mantido **até a data do evento**; depois disso não faz sentido guardá-lo e ele é apagado (rotina agendada, definida na spec `reserva-e-checkout`) |
| Rotação da `APP_KEY` | Invalida o hash e a criptografia. Exige um comando de re-criptografia, **fora do escopo** deste teste e registrado como limitação |

## 4. Permissões

| Ação | Admin | Organizador | Cliente |
|---|---|---|---|
| Listar clientes | sim | não | não |
| Ver um cliente | sim | não | só o próprio |
| Editar | sim | não | só o próprio |
| Remover | sim | não | só o próprio |

As habilidades são os Gates nomeados `customers.view-any`, `customers.view`, `customers.update` e `customers.delete`. O admin passa **só pela role** (`Gate::before`), sem permissions, e o acesso "só o próprio" vem da `CustomerPolicy`. Não há linhas em `permissions` para este contexto.

## 5. Endpoints

Prefixo `/api/v1`, todos com `auth:sanctum`. Controller: `CustomerController` (`index`, `show`, `update`, `destroy`).

### `GET /customers` (admin)

Query: `search` (parte do nome ou do e-mail), `has_cpf` (booleano), `sort` (`name`, `email` ou `created_at`; padrão `created_at`), `direction` (padrão `desc`), `page` e `per_page` (1 a 100; padrão 15).

- **200**: lista paginada de `UserResource`. **403** / **422**.

### `GET /customers/{customer}` (admin ou o próprio)

- **200**: `UserResource` (CPF mascarado). **403**: outro cliente. **404**.

### `PATCH /customers/{customer}` (admin ou o próprio)

Todos os campos são opcionais, mas ao menos um deve vir.

| Campo | Regra |
|---|---|
| `name` | texto, máx. 255 |
| `email` | e-mail válido, único (ignora o próprio), máx. 255 |
| `password` | mínimo 8 caracteres |
| `password_confirmation` | obrigatório quando `password` vem, igual a ela |
| `current_password` | obrigatório quando o próprio cliente envia `password` |
| `cpf` | CPF válido e único, ou `null` para remover |

- **200**: `UserResource` atualizado. **403** / **404** / **422**.

### `DELETE /customers/{customer}` (admin ou o próprio)

- Quando é o próprio cliente, exige `password` no corpo.
- **204**: cliente anonimizado e removido. **403** / **404**.
- **422**: senha errada (quando o próprio cliente se remove).

## 6. UserResource

Reaproveita o de `acesso-e-perfis`. O `cpf` é sempre mascarado, e `has_cpf` indica se o cliente já pode comprar.

## 7. Modelo de dados

Sem tabela nova. Usa `cpf`, `cpf_hash` (já criados) e o soft delete de `users` (criado na spec `organizadores`).

## 8. Casos de teste esperados (Pest, MySQL)

- cliente vê e edita só o próprio cadastro; 403 no de outro; organizador recebe 403; id de organizador ou admin dá 404;
- admin lista, vê, edita e remove qualquer cliente; listagem paginada, com `search`, `has_cpf`, `sort` e teto de `per_page`;
- 422 para e-mail duplicado (ignorando o próprio), senha curta, CPF inválido e CPF de outra conta;
- trocar a senha exige `current_password`, devolve 422 se errada e revoga os outros tokens;
- CPF informado em qualquer formato fica criptografado, com hash, mascarado na resposta e sem `cpf_hash` na API;
- `cpf: null` remove CPF e hash;
- remoção: cliente exige a própria senha, admin não; dados anonimizados (nome, e-mail, CPF, hash), tokens revogados, não autentica mais, some das listagens e o e-mail original pode ser reutilizado;
- `cpf`, `password` e `current_password` não aparecem em logs nem em respostas de erro;
- remoção **sem trava por compras**: com ingresso não usado, o cliente é anonimizado e o ingresso continua válido com a própria cópia do CPF; reservas temporárias em andamento são canceladas (testado com a spec `reserva-e-checkout`).

## 9. Decisões confirmadas

Todos os pontos abaixo foram aprovados **como sugeridos**:

1. **Sem `POST /customers`:** o cadastro é só o autocadastro (`/auth/register`). Concorda?
2. **Cliente edita e remove o próprio cadastro**, com senha atual para trocar a senha e para se remover.
3. **Remoção do CPF** permitida (`cpf: null`); ingressos já emitidos mantêm a própria cópia.
4. **Rotação da `APP_KEY`** como limitação conhecida, sem comando de re-criptografia.
5. **Filtro `has_cpf`** na listagem do admin.
6. **Remoção do cliente sem trava por compras** (revisão de 01/12/2026): o ingresso emitido continua válido com a própria cópia do CPF, e esse CPF só é retido **até a data do evento** (depois o ingresso é apagado, por rotina agendada na spec `reserva-e-checkout`). A rota para usar o ingresso na entrada não é requisito e fica para o final.
