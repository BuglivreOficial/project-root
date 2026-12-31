# Prompt: rotas de catálogo da API de mangá

## Contexto
Você vai completar a API de mangá cujo código-fonte está neste projeto. Ela é usada por dois apps Android: **Bug Livre Oficial** (usuário) e **Bug Livre Admin**.

Antes de escrever código:
1. Leia o código e a documentação (`/docs`) e liste o que já existe.
2. Use a mesma linguagem, framework, banco, autenticação, prefixo de rotas e formato de resposta.
3. Não recrie nem quebre rotas e tabelas existentes. Se algo abaixo conflitar com o código, explique e proponha o ajuste.
4. Faça mudanças no banco por migrations, sem apagar dados.

## Permissões (adapte aos papéis existentes no código)
| Ação | Quem pode |
|---|---|
| Listar e ver detalhes | qualquer usuário (público, se a API já for assim) |
| Criar e atualizar | moderator, admin, superadmin |
| Soft delete, ver lixeira e restaurar | admin, superadmin |
| Hard delete | superadmin |

## Regras gerais
- **Soft delete:** preenche `deleted_at` e `purge_at` (padrão: 30 dias; aceitar outra data futura). Itens excluídos somem das rotas comuns.
- **Exclusão agendada:** uma tarefa diária (cron) apaga de vez os itens com `purge_at` vencido, respeitando as regras do hard delete.
- **Hard delete:** só de item que já está na lixeira e com `?confirm=true`.
- Autor, tipo ou categoria em uso por algum mangá (mesmo na lixeira) não pode ser apagado de vez: responder `409`.
- Listagens com `page`, `limit` (padrão 20, máximo 100), `search`, `sort` e `order` (só campos permitidos).
- Validar toda entrada e usar consultas parametrizadas.
- Erros: `400/422` validação, `401` sem login, `403` sem permissão, `404` não encontrado, `409` conflito.
- Nomes e números duplicados, inclusive com item na lixeira, respondem `409` indicando a restauração.

## Rotas

### Tipos (`types`), autores (`authors`) e categorias (`categories`)
As três têm o mesmo conjunto. Troque `{recurso}` por `types`, `authors` ou `categories`.

- [x] `GET /{recurso}`: listar
- [x] `GET /{recurso}/{id}`: detalhes
- [x] `POST /{recurso}`: criar (`name` obrigatório e único)
- [x] `PATCH /{recurso}/{id}`: atualizar
- [x] `DELETE /{recurso}/{id}`: soft delete / agendar exclusão
- [x] `GET /{recurso}/trash`: listar excluídos
- [x] `POST /{recurso}/{id}/restore`: restaurar
- [x] `DELETE /{recurso}/{id}/force`: hard delete

### Mangás (`mangas`)
- [x] `GET /mangas`: listar, com busca em todos os nomes e filtros `status`, `author_id`, `type_id`, `category_ids`
- [x] `GET /mangas/{id}`: detalhes com nomes, autor, tipo, categorias e total de capítulos
- [x] `POST /mangas`: criar
- [x] `PATCH /mangas/{id}`: atualizar (inclusive capa)
- [x] `DELETE /mangas/{id}`: soft delete / agendar exclusão
- [x] `GET /mangas/trash`: listar excluídos
- [x] `POST /mangas/{id}/restore`: restaurar
- [x] `DELETE /mangas/{id}/force`: hard delete (apaga nomes, vínculos, capítulos, páginas e arquivos enviados)

Campos de criação:

| Campo | Regra |
|---|---|
| `names[]` | pelo menos 1; o primeiro é o principal |
| `cover` ou `cover_url` | exatamente um. Upload (`multipart/form-data`) ou URL |
| `synopsis` | texto, até 5.000 caracteres |
| `status` | `em_andamento`, `completo`, `cancelado` ou `hiato` |
| `author_id` | deve existir em `authors` e estar ativo |
| `type_id` | deve existir em `types` e estar ativo |
| `category_ids[]` | pelo menos 1, sem repetição, todas ativas |

Capa enviada: apenas JPG, PNG ou WEBP, até 10 MB (ajustar o limite de upload do servidor para permitir); conferir o conteúdo real do arquivo, gerar o nome no servidor e impedir execução na pasta de uploads. Capa por URL: aceitar só `https` e guardar o link, sem o servidor baixar.

### Capítulos (`chapters`) e páginas (`pages`)
- [x] `GET /mangas/{id}/chapters`: listar por número
- [x] `GET /chapters/{id}`: detalhes com os links das imagens em ordem
- [x] `POST /mangas/{id}/chapters`: criar (`number` decimal, único por mangá; `title` opcional)
- [x] `PATCH /chapters/{id}`: atualizar
- [x] `DELETE /chapters/{id}`: soft delete / agendar exclusão
- [x] `GET /mangas/{id}/chapters/trash`: listar excluídos
- [x] `POST /chapters/{id}/restore`: restaurar
- [x] `DELETE /chapters/{id}/force`: hard delete (apaga páginas e arquivos)
- [x] `POST /chapters/{id}/pages`: adicionar páginas (upload múltiplo ou lista de URLs)
- [x] `POST /chapters/{id}/pages/cbz`: enviar um arquivo CBZ e extrair as páginas
- [x] `PUT /chapters/{id}/pages/order`: reordenar
- [x] `DELETE /pages/{id}`: remover página

#### Formas de enviar páginas
Usar uma por requisição:
1. **Imagens:** `multipart/form-data` com vários arquivos, na ordem enviada.
2. **Links:** lista de URLs `https`, guardadas sem o servidor baixar.
3. **CBZ:** um arquivo `.cbz` (ZIP), extraído no servidor.

#### Regras do CBZ
- Padrão: até 200 MB o arquivo, 500 páginas, 10 MB por imagem e 500 MB extraído (configuráveis).
- Conferir se é um ZIP válido; aceitar só JPG, PNG e WEBP, verificando o conteúdo real.
- Ignorar pastas de sistema (`__MACOSX`), arquivos ocultos e `ComicInfo.xml`; rejeitar os demais tipos.
- Nunca usar o nome ou caminho interno do ZIP para gravar (evita path traversal); gerar nomes no servidor.
- Ordenar em ordem natural (`2.jpg` antes de `10.jpg`).
- Se o capítulo já tiver páginas, responder `409`, salvo com `?replace=true`.
- Tudo ou nada: se algo falhar, não gravar páginas parciais, manter as antigas e apagar os temporários.
- Apagar o CBZ após a extração.
- Ajustar os limites de upload e o tempo máximo do servidor, e documentar.

O CBZ aqui é só para **envio** pelo admin. No download, o app baixa as imagens e monta o CBZ sozinho; a API não precisa gerar CBZ.

## Banco de dados
- `types`, `authors`, `categories`: `id`, `name` (único)
- `mangas`: `id`, `cover`, `synopsis`, `status`, `author_id`, `type_id`
- `manga_names`: `id`, `manga_id`, `name`, `is_primary`
- `manga_categories`: `manga_id`, `category_id` (chave composta)
- `chapters`: `id`, `manga_id`, `number`, `title`
- `pages`: `id`, `chapter_id`, `image`, `position`

Incluir `created_at` e `updated_at`; incluir `deleted_at` e `purge_at` em tudo que tem soft delete. Criar chaves estrangeiras e índices. Gravar mangá, nomes e categorias em uma transação.

## Entrega
1. Análise do que já existe e plano, antes do código.
2. Uma etapa por vez: tipos, autores, categorias, mangás, capítulos e páginas.
3. Em cada etapa: migrations, código, documentação em `/docs` e testes de sucesso, validação, permissão e exclusão.
4. Ao final, marcar o checklist e informar o que ficou pendente e como configurar o cron.