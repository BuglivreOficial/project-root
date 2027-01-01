# Coleções

Uma coleção liga mangás cadastrados separadamente em uma ordem de leitura
(parte 1, 2, 3...). Um mangá pode estar em mais de uma coleção.

As rotas `/api/collections` seguem o contrato de
[categorias](catalogo-taxonomias.md): mesmos campos (`name`, `description`),
filtros, permissões e lixeira. As diferenças:

| Método | Rota | Grupos | Descrição |
| --- | --- | --- | --- |
| POST | `/api/collections/{id}/mangas` | admin, superadmin | `{"manga_id": 7}`: entra como última parte (201); se já estiver, 200 sem mudar nada |
| DELETE | `/api/collections/{id}/mangas/{mangaId}` | admin, superadmin | Tira o mangá da coleção (200 mesmo se não estiver) |
| PUT | `/api/collections/{id}/mangas` | admin, superadmin | `{"manga_ids": [7, 3]}`: troca a lista inteira, na ordem enviada (até 200) |

- A listagem traz `mangas_count`, `cover` e `cover_url`. A capa é a da primeira
  parte que a pessoa pode ver.
- O detalhe traz também `mangas`, em ordem: `id`, `primary_name`, `cover`,
  `cover_url`, `adult`, `position` (a partir de 1) e `first_chapter_id`.
- `GET /api/mangas/{id}` traz `collections` (`id`, `name`, `mangas`).
- `GET /api/chapters/{id}` traz `next_part` (`manga_id`, `primary_name`,
  `chapter_id`) quando não há próximo capítulo e a parte seguinte tem um.
- `GET /api/mangas?search=` também encontra pelo nome da coleção.

## Regras

- Quem não pode ver 18+ não recebe essas partes, e as posições são contadas só
  entre as visíveis. Nome e descrição de uma coleção mista aparecem para todos.
- Leitores não recebem coleções sem nenhum mangá visível; administradores, sim.
- Excluir a coleção não exclui os mangás. Um mangá restaurado da lixeira volta
  ao lugar dele, mesmo que a ordem tenha sido regravada enquanto isso.
