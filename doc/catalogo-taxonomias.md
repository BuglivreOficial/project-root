# Catálogo — Tipos, Autores e Categorias

Recursos simples do catálogo. Os três compartilham o mesmo contrato (mudam
apenas o caminho da rota e, em `categories`, o campo opcional `description`).

- **Base URL:** `http://<host>:8080/`
- **Prefixo:** `/api`
- **Autenticação:** obrigatória — header `Authorization: Bearer <token>`
- **Formato:** JSON (`Content-Type: application/json`)

## Permissões

| Operação | Grupos permitidos |
| --- | --- |
| Listar / ver detalhes | qualquer usuário autenticado |
| Criar / atualizar / `DELETE` (soft delete) / listar lixeira / restaurar | `admin`, `superadmin` |
| Exclusão definitiva (`/force`) | `superadmin` |

## Rotas

Substitua `{recurso}` por `types`, `authors` ou `categories`.

| Método | Rota | Descrição |
| --- | --- | --- |
| GET | `/api/{recurso}` | Lista (paginada) |
| GET | `/api/{recurso}/{id}` | Detalhe |
| POST | `/api/{recurso}` | Cria |
| PATCH | `/api/{recurso}/{id}` | Atualiza |
| DELETE | `/api/{recurso}/{id}` | Soft delete (envia para a lixeira) |
| GET | `/api/{recurso}/trash` | Lista itens na lixeira |
| POST | `/api/{recurso}/{id}/restore` | Restaura da lixeira |
| DELETE | `/api/{recurso}/{id}/force` | Exclusão definitiva (só da lixeira) |

## Corpo

### Criação (`POST`)

| Campo | Obrigatório | Regras |
| --- | --- | --- |
| `name` | sim | texto, 2 a 100 caracteres, único (inclusive na lixeira) |
| `description` | não | **apenas em `categories`** — texto até 255 caracteres |

### Atualização (`PATCH`)

Aceita `name` e/ou `description`. Precisa de ao menos um campo.

## Listagem — query string

| Parâmetro | Descrição |
| --- | --- |
| `page` | Página (padrão 1) |
| `limit` | Itens por página (padrão 20, máximo 100) |
| `search` | Busca por `name` (parcial); se numérico, também casa o `id` |
| `sort` | `id`, `name`, `created_at`, `updated_at` (padrão `name`) |
| `order` | `asc` ou `desc` (padrão `asc`) |

### Exemplo

```bash
curl "http://<host>:8080/api/types?search=shonen&limit=20" \
  -H "Authorization: Bearer <TOKEN>"
```

### Resposta

```json
{
  "data": [
    {
      "id": 1,
      "name": "Shonen",
      "created_at": "2026-12-31 10:00:00",
      "updated_at": "2026-12-31 10:00:00",
      "deleted_at": null,
      "purge_at": null
    }
  ],
  "pager": { "currentPage": 1, "perPage": 20, "total": 1, "pageCount": 1 }
}
```

## Soft delete e lixeira

- `DELETE /api/{recurso}/{id}` preenche `deleted_at` e `purge_at`
  (padrão: hoje + 30 dias). Aceita `purge_at` no corpo/query (data futura
  em `Y-m-d` ou `Y-m-d H:i:s`) para antecipar ou adiar.
- O item some das listagens normais e vai para `GET /api/{recurso}/trash`.
- `POST /api/{recurso}/{id}/restore` limpa `deleted_at`/`purge_at`.
- `DELETE /api/{recurso}/{id}/force` só funciona a partir da lixeira e falha
  com `409` se o registro estiver em uso por algum mangá.
- Itens com `purge_at` vencido são apagados automaticamente pelo cron
  `catalog:purge` (ver `doc/crons.md`).

## Erros

| Código | Quando |
| --- | --- |
| `401` | token ausente, inválido ou expirado |
| `403` | grupo sem permissão para a operação |
| `404` | registro (ou item da lixeira) não encontrado |
| `409` | nome duplicado — se o duplicado estiver na lixeira, a mensagem indica a restauração |
| `422` | validação (nome curto/longo, ausente, etc.) |
