# Conteúdo adulto (18+)

- **Prefixo:** `/api`
- **Autenticação:** obrigatória, header `Authorization: Bearer <token>` (menos no cadastro)

Antes do primeiro uso, rode as migrations: `php spark migrate --all`.

## Regra

Cada mangá tem o campo `adult`. Só vê um mangá 18+ quem:

- informou a data de nascimento e já fez 18 anos; ou
- é `admin` ou `superadmin`.

Para os outros, o mangá 18+ não existe: some das listas, da busca e do
histórico, e responde `404` no detalhe, nos capítulos, nas páginas, nos
comentários, nas views e no progresso. A idade é conferida a cada chamada, então
o conteúdo aparece sozinho no dia do aniversário.

As listas e os detalhes de categorias, tipos e autores seguem a mesma regra: quem
não pode ver 18+ só recebe os nomes usados em algum mangá livre. Uma categoria
adulta posta por engano em um mangá livre aparece para todos.

Os arquivos de imagem são públicos, com nomes aleatórios. A API só entrega o
endereço deles a quem pode ver o mangá.

## Marcar os mangás (`admin`, `superadmin`)

| Rota | Uso |
| --- | --- |
| `POST /api/mangas` | `adult` opcional. Sem ele, o mangá é criado como 18+ |
| `PATCH /api/mangas/{id}` | `{"adult": false}` libera para todos |
| `GET /api/mangas?adult=1` | Só os 18+ (`0`: só os livres) |

`adult` aceita `true`/`false` ou `1`/`0`. Os mangás cadastrados antes desta
regra ficam como 18+ até alguém liberar.

## Data de nascimento

| Método | Rota | Descrição |
| --- | --- | --- |
| POST | `/api/auth/register` | Aceita `birth_date` (opcional) |
| PUT | `/api/profile/birth-date` | Informa a data: `{"birth_date": "2000-04-25"}` |
| GET | `/api/profile` | Traz `birth_date` e `can_view_adult` |
| DELETE | `/api/admin/users/{id}/birth-date` | Apaga a data informada errada (`admin`, `superadmin`; só de cargos abaixo do seu) |

O usuário informa a data **uma vez**. Tentar trocar responde `409`. Data
inexistente, futura ou de mais de 120 anos atrás responde `422` (no cadastro,
`400`).
