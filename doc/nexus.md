# Consulta ao nexustoons

Repassa dados da [Catálogo API](https://nexustoons.com/dev/docs/catalogo) ao app
admin. Não grava nada no banco e não traz páginas de capítulos.

A chave fica só no `.env` da API (crie em https://nexustoons.com/dev/apps):

```
NEXUS_CLIENT_ID=...
NEXUS_CLIENT_SECRET=...
```

| Método | Rota | Grupos | Descrição |
| --- | --- | --- | --- |
| GET | `/api/admin/nexus/mangas?search=nome` | admin, superadmin | Até 20 obras, pelo título ou títulos alternativos |
| GET | `/api/admin/nexus/mangas/{id}` | admin, superadmin | Ficha da obra, pelo id da Nexus |

As duas rotas aceitam `adult=1`, que inclui as obras 18+ junto com as livres. Sem
ele (ou com `adult=0`), elas ficam de fora; outro valor responde `422`.

- Cada obra da busca traz `id`, `name`, `type`, `status` (`ongoing`,
  `completed`, `hiatus`...), `adult`, `cover_url`, `author`, `year`, `chapters_count`,
  `last_chapter_at` e `url`.
- A ficha traz também `synopsis`, `names`, `genres`, `external_ids` (`anilist`,
  `mangadex`, `mangaupdates`, `myanimelist`) e `last_chapter` (`number`, em
  texto, e `published_at`), que é `null` quando não há capítulo.
- `chapters_count` é a quantidade de capítulos, não o número do último.
- A Nexus exige mostrar o link `url` em cada obra.

## Erros

| Status | Quando |
| --- | --- |
| 403 | A obra é 18+ e faltou `adult=1` |
| 404 | A obra não existe na Nexus |
| 422 | Busca vazia ou `adult` inválido |
| 429 | Limite da Nexus (300 por minuto); espere `Retry-After` segundos |
| 502 | A Nexus não respondeu ou recusou a chave |
| 503 | Falta a chave no `.env` |
