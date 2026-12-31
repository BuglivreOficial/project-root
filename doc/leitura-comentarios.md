# Views, histórico e comentários

- **Base URL:** `http://<host>:8080/`
- **Prefixo:** `/api`
- **Autenticação:** obrigatória em todas as rotas — header `Authorization: Bearer <token>`

Antes do primeiro uso, rode as migrations: `php spark migrate --all`.

## Views e progresso

| Método | Rota | Descrição |
| --- | --- | --- |
| POST | `/api/chapters/{id}/view` | Conta uma view do capítulo e do mangá |
| PUT | `/api/chapters/{id}/progress` | Salva a página em que o usuário parou: `{"page": 7}` |

Cada usuário conta no máximo **uma view por capítulo por dia**. Repetir a
chamada não dá erro, só não soma.

## Histórico

| Método | Rota | Descrição |
| --- | --- | --- |
| GET | `/api/history` | Um item por mangá, com o último capítulo lido (paginada) |
| DELETE | `/api/history/{manga_id}` | Tira um mangá do histórico |
| DELETE | `/api/history` | Limpa o histórico do usuário |

Campos do item: `manga_id`, `manga_name`, `cover`, `chapter_id`,
`chapter_number`, `chapter_title`, `page`, `pages_count` e `read_at`.

## Comentários

| Método | Rota | Descrição |
| --- | --- | --- |
| GET | `/api/mangas/{id}/comments` | Comentários do mangá (paginada) |
| POST | `/api/mangas/{id}/comments` | Comenta no mangá |
| GET | `/api/chapters/{id}/comments` | Comentários do capítulo (paginada) |
| POST | `/api/chapters/{id}/comments` | Comenta no capítulo |
| GET | `/api/comments/{id}/replies` | Respostas, da mais antiga para a mais nova (paginada) |
| POST | `/api/comments/{id}/replies` | Responde a um comentário ou a outra resposta |
| PUT / DELETE | `/api/comments/{id}/like` | Curte / descurte |
| POST | `/api/comments/{id}/report` | Denuncia (uma vez por usuário) |
| DELETE | `/api/comments/{id}` | Apaga; só quem escreveu, `admin` ou `superadmin` |
| GET | `/api/comments/reported` | Denunciados, dos mais denunciados para os menos (`admin`, `superadmin`) |
| DELETE | `/api/comments/{id}/reports` | Descarta as denúncias (`admin`, `superadmin`) |

- As listas do mangá e do capítulo aceitam `?sort=popular` (padrão) ou
  `?sort=recent` e trazem `comments_count`, o total com as respostas.
- O corpo é `{"body": "texto"}`, de 1 a 1000 caracteres.
- As respostas têm um só nível. Responder a uma resposta cria outra no mesmo
  nível, com o nome da pessoa em `reply_to`.
- Apagar um comentário apaga também as respostas dele.

```json
{
  "data": {
    "id": 9, "manga_id": 1, "chapter_id": null, "parent_id": null,
    "user_id": 4, "username": "ana", "reply_to": null, "body": "Muito bom!",
    "likes_count": 2, "replies_count": 1, "liked": true, "mine": false,
    "can_delete": false, "created_at": "2026-12-31T10:00:00+00:00"
  }
}
```

## Erros

| Código | Quando |
| --- | --- |
| `401` | token ausente, inválido ou de conta suspensa |
| `403` | apagar comentário de outra pessoa, ou rota de admin sem permissão |
| `404` | mangá, capítulo ou comentário não encontrado |
| `422` | página inválida, comentário vazio ou longo demais |
| `429` | mais de 10 comentários em um minuto |
