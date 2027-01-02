# Catálogo — Mangás

- **Base URL:** `http://<host>:8080/`
- **Prefixo:** `/api`
- **Autenticação:** obrigatória — header `Authorization: Bearer <token>`

## Permissões

| Operação | Grupos permitidos |
| --- | --- |
| Listar / ver detalhes | qualquer usuário autenticado |
| Criar / atualizar / `DELETE` (soft delete) / listar lixeira / restaurar | `admin`, `superadmin` |
| Exclusão definitiva (`/force`) | `superadmin` |

## Rotas

| Método | Rota | Descrição |
| --- | --- | --- |
| GET | `/api/mangas` | Lista (paginada, com busca e filtros) |
| GET | `/api/mangas/{id}` | Detalhe completo |
| POST | `/api/mangas` | Cria |
| PATCH | `/api/mangas/{id}` | Atualiza (inclusive capa) |
| DELETE | `/api/mangas/{id}` | Soft delete |
| GET | `/api/mangas/trash` | Lixeira |
| POST | `/api/mangas/{id}/restore` | Restaura |
| DELETE | `/api/mangas/{id}/force` | Exclusão definitiva (só da lixeira) |

## Criação (`POST /api/mangas`)

Aceita `application/json` ou `multipart/form-data` (necessário para enviar a
capa como arquivo).

| Campo | Obrigatório | Regras |
| --- | --- | --- |
| `names` | sim | lista com ≥ 1 nome; o primeiro é o principal; sem repetições; cada nome até 200 caracteres; único no catálogo (inclusive na lixeira) |
| `cover` **ou** `cover_url` | sim | exatamente um dos dois |
| `cover` | — | arquivo JPG/PNG/WEBP/AVIF até 10 MB (multipart). O tipo é conferido pelo conteúdo real |
| `cover_url` | — | URL `https://` (até 500 caracteres). Não é baixada, apenas guardada |
| `synopsis` | não | texto até 5.000 caracteres |
| `status` | não | `em_andamento` (padrão), `completo`, `cancelado`, `hiato` |
| `adult` | não | `true` (18+, padrão) ou `false` (livre). Veja [conteudo-adulto.md](conteudo-adulto.md) |
| `is_oneshot` | não | `true` (mangá de capítulo único) ou `false` (padrão). É só uma marcação: não impede cadastrar outros capítulos |
| `author_id` | sim | id de um autor existente |
| `type_id` | sim | id de um tipo existente |
| `category_ids` | sim | lista com ≥ 1 id de categoria existente, sem repetição |

> "Existente" considera apenas registros ativos (não removidos).

### Exemplo (capa por URL)

```bash
curl -X POST "http://<host>:8080/api/mangas" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{
    "names": ["One Punch Man", "OPM"],
    "cover_url": "https://cdn.exemplo.com/opm.jpg",
    "synopsis": "Saitama é um herói por hobby.",
    "status": "em_andamento",
    "author_id": 1,
    "type_id": 1,
    "category_ids": [1, 2]
  }'
```

### Exemplo (capa por arquivo)

```bash
curl -X POST "http://<host>:8080/api/mangas" \
  -H "Authorization: Bearer <TOKEN>" \
  -F "names[]=One Punch Man" \
  -F "cover=@/caminho/capa.jpg" \
  -F "status=em_andamento" \
  -F "author_id=1" \
  -F "type_id=1" \
  -F "category_ids[]=1" \
  -F "category_ids[]=2"
```

## Detalhe (`GET /api/mangas/{id}`)

```json
{
  "data": {
    "id": 1,
    "primary_name": "One Punch Man",
    "names": [
      { "id": 1, "name": "One Punch Man", "is_primary": true },
      { "id": 2, "name": "OPM", "is_primary": false }
    ],
    "cover": "http://<host>:8080/uploads/mangas/ab12....jpg",
    "cover_url": null,
    "synopsis": "Saitama é um herói por hobby.",
    "status": "em_andamento",
    "adult": false,
    "is_oneshot": false,
    "author_id": 1,
    "author": "ONE",
    "type_id": 1,
    "type": "Seinen",
    "categories": [ { "id": 1, "name": "Ação" } ],
    "chapters_count": 3,
    "created_at": "2026-12-31 10:00:00",
    "updated_at": "2026-12-31 10:00:00",
    "deleted_at": null,
    "purge_at": null
  }
}
```

- `cover`: URL de exibição (para arquivo local, é a URL em `/uploads/...`;
  para `cover_url`, repete a URL externa).
- `cover_url`: preenchido apenas quando a capa foi informada por URL.

A lista e o detalhe também trazem `views` e `latest_chapters` (os dois capítulos
de maior número). O detalhe traz ainda `comments_count`, `first_chapter_id` e
`last_read` (onde o usuário parou, ou `null`).

## Listagem — query string

| Parâmetro | Descrição |
| --- | --- |
| `page` | Página (padrão 1) |
| `limit` | Itens por página (padrão 20, máximo 100) |
| `search` | Busca em **todos** os nomes do mangá |
| `status` | `em_andamento`, `completo`, `cancelado` ou `hiato` (valor inválido → `422`) |
| `adult` | `1` (só 18+) ou `0` (só livres). Quem não pode ver 18+ nunca os recebe |
| `is_oneshot` | `1` (só capítulo único) ou `0` (só os demais); outro valor → `422` |
| `author_id` | Filtra por autor |
| `type_id` | Filtra por tipo |
| `category_ids` | Um id (`5`) ou vários separados por vírgula (`1,2`) |
| `category_match` | `any` (padrão: tem pelo menos uma das categorias) ou `all` (tem todas) |
| `sort` | `id`, `status`, `created_at`, `updated_at`, `views` ou `last_chapter` (capítulo mais novo primeiro) (padrão `id`) |
| `period` | Só com `sort=views`: `day`, `week` ou `month`. Traz só mangás lidos no período e o total em `period_views` |
| `order` | `asc` ou `desc` (padrão `asc`) |

## Atualização (`PATCH /api/mangas/{id}`)

Aceita qualquer subconjunto dos campos de criação — **exceto**:
`names` (substitui todos os nomes quando enviado), `cover`/`cover_url`
(substitui a capa quando enviado). É preciso enviar ao menos um campo.

## Exclusão

- `DELETE /api/mangas/{id}` → soft delete (`deleted_at` + `purge_at`).
- `DELETE /api/mangas/{id}/force` → só a partir da lixeira; apaga nomes,
  vínculos de categoria, capítulos, páginas e os arquivos enviados.
- Um nome de mangá na lixeira continua bloqueando a criação de outro mangá
  com o mesmo nome (`409`, indicando a restauração).
- Itens com `purge_at` vencido são apagados pelo cron `catalog:purge`
  (ver `doc/crons.md`).

## Erros

| Código | Quando |
| --- | --- |
| `401` | token ausente, inválido ou expirado |
| `403` | grupo sem permissão |
| `404` | mangá (ou item da lixeira) não encontrado |
| `409` | nome já existente (ou na lixeira) |
| `422` | validação: sem `names`, sem capa, capa http (não https), status inválido, `author_id`/`type_id` inexistente, `category_ids` vazio/inválido, nomes repetidos, etc. |
