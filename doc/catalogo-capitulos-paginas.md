# Catálogo — Capítulos e Páginas

- **Base URL:** `http://<host>:8080/`
- **Prefixo:** `/api`
- **Autenticação:** obrigatória — header `Authorization: Bearer <token>`

## Permissões

| Operação | Grupos permitidos |
| --- | --- |
| Listar capítulos / ver capítulo | qualquer usuário autenticado |
| Criar / atualizar / excluir capítulo / páginas / reordenar | `admin`, `superadmin` |
| Ver lixeira de capítulos / restaurar | `admin`, `superadmin` |
| Exclusão definitiva do capítulo | `superadmin` |

## Capítulos — rotas

| Método | Rota | Descrição |
| --- | --- | --- |
| GET | `/api/mangas/{manga_id}/chapters` | Lista capítulos do mangá (paginada) |
| GET | `/api/chapters/{id}` | Detalhe (com as páginas) |
| POST | `/api/mangas/{manga_id}/chapters` | Cria capítulo |
| PATCH | `/api/chapters/{id}` | Atualiza |
| DELETE | `/api/chapters/{id}` | Soft delete |
| GET | `/api/mangas/{manga_id}/chapters/trash` | Lixeira do mangá |
| POST | `/api/chapters/{id}/restore` | Restaura |
| DELETE | `/api/chapters/{id}/force` | Exclusão definitiva (só da lixeira) |

### Corpo do capítulo

| Campo | Obrigatório | Regras |
| --- | --- | --- |
| `number` | sim (na criação) | decimal a partir de 0 (o capítulo 0 é aceito), único **dentro do mangá** (inclusive na lixeira); até 8 dígitos inteiros e 2 decimais; normalizado para 2 casas (`1.5` → `1.50`) |
| `title` | não | texto até 255 caracteres |

### Listagem — query string

`page`, `limit` (padrão 20, máx 100), `sort` (`id`, `number`, `created_at`,
`updated_at`; padrão `number`), `order` (`asc`/`desc`).

### Detalhe

```json
{
  "data": {
    "id": 5,
    "manga_id": 1,
    "number": "1.00",
    "title": "O começo",
    "created_at": "2026-12-31 10:00:00",
    "updated_at": "2026-12-31 10:00:00",
    "deleted_at": null,
    "purge_at": null,
    "pages": [
      { "id": 10, "position": 1, "image": "https://.../1.jpg", "image_url": "https://.../1.jpg", "created_at": "...", "updated_at": "..." }
    ]
  }
}
```

A lista e o detalhe também trazem `views`. A lista traz `read` (se o usuário já
abriu o capítulo). O detalhe traz `previous_id`, `next_id`, `comments_count` e
`page` (onde o usuário parou). Veja [leitura-comentarios.md](leitura-comentarios.md).

## Páginas — rotas

| Método | Rota | Descrição |
| --- | --- | --- |
| POST | `/api/chapters/{id}/pages` | Envia páginas (arquivos e/ou URLs) |
| POST | `/api/chapters/{id}/pages/cbz` | Importa páginas de um arquivo CBZ |
| PUT | `/api/chapters/{id}/pages/order` | Define a ordem de leitura |
| DELETE | `/api/pages/{id}` | Remove uma página |

### Envio por arquivos e/ou URLs (`POST /api/chapters/{id}/pages`)

Aceita `multipart/form-data` (arquivos) e/ou JSON (`urls`).

| Campo | Descrição |
| --- | --- |
| `pages[]` / `images[]` / `image[]` | Um ou mais arquivos JPG/PNG/WEBP/AVIF (até 10 MB cada; tipo conferido pelo conteúdo real) |
| `urls[]` | Um ou mais links `https://` (até 500 caracteres cada) |

- É preciso enviar ao menos uma página (arquivo ou URL), senão `422`.
- As páginas entram **depois** das já existentes, respeitando a ordem enviada.
- O nome do arquivo é gerado no servidor; o nome original é ignorado.

```bash
curl -X POST "http://<host>:8080/api/chapters/5/pages" \
  -H "Authorization: Bearer <TOKEN>" \
  -F "pages[]=@pagina-01.jpg" \
  -F "pages[]=@pagina-02.png"
```

### Importar CBZ (`POST /api/chapters/{id}/pages/cbz`)

Envia um único arquivo (campo `file` ou `cbz`). A importação é **tudo-ou-nada**.

- Limites (configuráveis em `app/Config/Catalog.php`):
  - arquivo CBZ: até **200 MB**;
  - páginas: até **500**;
  - cada imagem: até **10 MB**;
  - total extraído: até **500 MB**.
- Validações:
  - precisa ser um ZIP válido;
  - apenas JPG/PNG/WEBP/AVIF, conferidos pelo conteúdo real (qualquer outro tipo → `422`);
  - são **ignorados** `__MACOSX`, arquivos ocultos (`._`), pastas e `ComicInfo.xml`;
  - **nunca** usa nome/caminho interno do ZIP (proteção contra path traversal);
  - ordem natural: `2.jpg` vem antes de `10.jpg`.
- Se o capítulo já possui páginas → `409`; use `?replace=true` para substituí-las.
- O arquivo CBZ é apagado após a extração.

```bash
curl -X POST "http://<host>:8080/api/chapters/5/pages/cbz?replace=true" \
  -H "Authorization: Bearer <TOKEN>" \
  -F "file=@capitulo-05.cbz"
```

> O envio de CBZ é apenas de **entrada**: a API não gera CBZ para download.

### Reordenar (`PUT /api/chapters/{id}/pages/order`)

Envia a lista completa de ids, na ordem desejada. A lista precisa conter
**exatamente** todas as páginas do capítulo.

```bash
curl -X PUT "http://<host>:8080/api/chapters/5/pages/order" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"order": [12, 10, 11]}'
```

### Excluir página (`DELETE /api/pages/{id}`)

Remove a página e o arquivo correspondente (URLs não têm arquivo local).

## Erros

| Código | Quando |
| --- | --- |
| `401` | token ausente, inválido ou expirado |
| `403` | grupo sem permissão |
| `404` | mangá, capítulo ou página não encontrado |
| `409` | número de capítulo duplicado (mensagem distingue se está na lixeira); CBZ em capítulo que já tem páginas |
| `422` | validação: `number` ausente/inválido, arquivo/imagem inválido, URL não https, `order` incompleta, CBZ inválido/sem imagens, etc. |

## Observação sobre testes automatizados

O envio de **arquivos binários** (capa, páginas por upload e CBZ) não é
testável no PHPUnit em CLI: o framework valida uploads com
`is_uploaded_file()`, que sempre retorna `false` fora de uma requisição HTTP
real. Por isso os testes cobrem os caminhos por URL https e todas as
validações comuns, e o upload real deve ser conferido manualmente (ou via
`curl` contra um servidor em execução).
