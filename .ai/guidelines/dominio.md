# Regras de domínio

## Atores

- **Admin**: master, todas as permissões. Cadastra organizadores e administra o sistema.
- **Organizador**: usuário do sistema sem dado próprio além do cadastro. Cadastra eventos e mapa de assentos (setor, fileira, número) e vê dados e relatórios só dos **próprios** eventos.
- **Cliente (comprador)**: se autocadastra (cadastro público). Lista assentos disponíveis, reserva um ou mais, confirma a compra, cancela e vê só as **próprias** compras.
- **Provedor de notificação**: segundo serviço, instável de propósito (lento, com erro e com entrega duplicada), em `provider/`.

## Regras de negócio

1. A reserva de assento é **temporária**. Se a compra não for confirmada no prazo definido (ex.: 10 min), o assento volta a ficar disponível.
2. Um assento **nunca** pode ser reservado ou vendido para duas pessoas ao mesmo tempo, nem com várias instâncias da aplicação. A garantia vale no banco, não só em memória.
3. Ao confirmar a compra (após o pagamento), gera-se o **ingresso** (código/QR) e notifica-se o comprador por **HTTP** no provedor. O envio é assíncrono (fila) e tolerante a falha.
4. O comprador **nunca** pode ficar com dois ingressos para a mesma compra, e **nunca** pode ficar sem notificação de forma silenciosa. Falhas precisam ficar visíveis (estado, log ou fila de falhas).
5. Se o provedor ficar fora do ar por muito tempo, novas compras **não travam** e a API não fica chamando o provedor indefinidamente.
6. Uma compra confirmada pode ser **cancelada**, liberando o assento para venda.
7. Organizador só vê dados e relatórios dos próprios eventos. Cliente só vê as próprias compras.

## CPF e LGPD

- O CPF fica em `users` (coluna própria), **opcional no cadastro** do cliente.
- A **compra exige CPF**: se o usuário não tem, a API devolve erro pedindo que ele atualize o cadastro. Ao emitir o ingresso, o CPF do usuário é **copiado** para o ingresso (conferência na entrada).
- Proteção: armazenar **criptografado** e manter um **hash** (para busca e unicidade sem expor o valor). Nunca devolver o CPF completo em respostas (use máscara), nunca registrá-lo em logs e nunca enviá-lo no payload ao provedor de notificação.
- Colete só o mínimo necessário (minimização) e preveja anonimização do CPF.

## Evento, setores e assentos

- Evento: nome, descrição, local, `starts_at` (início), e `sales_open_at` (abertura da venda). Datas em UTC. O **prazo da reserva é global**, não do evento: `config('reservations.ttl_minutes')`, via `RESERVATION_TTL_MINUTES` no `.env` (padrão 10 minutos). Pertence a um organizador.
- O catálogo é visível a todo cliente logado (todos os eventos, **sem filtro de data por padrão**; filtros de listagem são opcionais). O organizador só gerencia os próprios eventos.
- `sales_status`: `upcoming` (a venda ainda não abriu), `open` ou `closed` (o evento já começou). **Depois que a venda abre, o evento e o mapa travam**: só nome, descrição e local mudam, e o evento, os setores e os assentos não podem ser criados nem removidos (422).
- O mapa é gerado em lote por setor (fileiras A, B, ..., Z, AA..., assentos de 1 a N, até 100 x 100). O preço é **por setor**, em **centavos** (inteiro).
- A tabela `seats` ainda **não tem coluna de estado**: o mecanismo que impede reservar o mesmo assento duas vezes é decisão da spec `reserva-e-checkout`.
- Um organizador não pode ser removido enquanto tiver evento em aberto (`starts_at` no futuro).
- O ingresso e a cópia do CPF só são mantidos **até a data do evento**. A rota para "usar o ingresso" na entrada não é requisito e fica por último.
