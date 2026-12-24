# Rotas de usuários (`/api/users`)

- **Base URL:** `http://10.0.1.235:8080/`
- **Autenticação:** obrigatória em todas — Header `Authorization: Bearer <token>`
- **Autorização:** somente usuários dos grupos `superadmin`, `admin` ou `developer`
- **Observação:** todas as rotas usam o método `POST`

## 1. Obter o token (login)

```bash
curl -X POST http://10.0.1.235:8080/api/login \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@exemplo.com","password":"SenhaForte123!"}'
```

A resposta traz o token em `data.token`. Copie esse valor.

---

## 2. `POST /api/users/list` — listar usuários

Exige grupo `admin` ou superior.

### Parâmetros opcionais (query string)

| Parâmetro | Descrição | Exemplo |
| --- | --- | --- |
| `limit` | Itens por página (1 a 100, padrão 15) | `?limit=20` |
| `banned` | Filtra por banidos (`true`) ou não banidos (`false`) | `?banned=false` |
| `groups` | Um ou mais grupos separados por vírgula | `?groups=admin,user` |
| `search` | Busca por ID exato ou e-mail (parcial) | `?search=joao` |

```bash
curl -X POST "http://10.0.1.235:8080/api/users/list?limit=20&banned=false&groups=admin&search=joao" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Accept: application/json"
```

### Resposta

```json
{
  "status": 200,
  "data": [
    {
      "id": 1,
      "username": "joao",
      "email": "joao@exemplo.com",
      "groups": ["user"],
      "active": true,
      "banned": false,
      "banned_reason": null,
      "created_at": "2026-12-24 10:00:00"
    }
  ],
  "pager": {
    "currentPage": 1,
    "perPage": 20,
    "totalPages": 1,
    "totalItems": 1
  }
}
```

---

## 3. `POST /api/users/{id}/ban` — banir usuário

Não é possível banir a própria conta nem um usuário com cargo igual ou superior ao seu.

### Body (opcional)

| Campo | Descrição |
| --- | --- |
| `reason` | Motivo do banimento (até 255 caracteres). Padrão: `Banido pelo administrador.` |

```bash
curl -X POST "http://10.0.1.235:8080/api/users/1/ban" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"reason":"Violação dos termos de uso"}'
```

### Resposta

```json
{
  "status": true,
  "message": "Usuário banido com sucesso.",
  "data": {
    "id": 1,
    "banned": true,
    "banned_reason": "Violação dos termos de uso"
  }
}
```

---

## 4. `POST /api/users/{id}/unban` — remover banimento

Não é possível desbanir um usuário com cargo igual ou superior ao seu.

```bash
curl -X POST "http://10.0.1.235:8080/api/users/1/unban" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Accept: application/json"
```

### Resposta

```json
{
  "status": true,
  "message": "Banimento removido com sucesso.",
  "data": { "id": 1, "banned": false }
}
```

---

## 5. `POST /api/users/{id}/change-group` — definir grupos do usuário

Substitui os grupos atuais pelos informados. Não é possível alterar os próprios grupos nem de um usuário com cargo igual ou superior ao seu.

### Body

| Campo | Descrição |
| --- | --- |
| `groups` | Lista de grupos (array ou string separada por vírgula) |

```bash
curl -X POST "http://10.0.1.235:8080/api/users/1/change-group" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"groups":["admin","user"]}'
```

### Resposta

```json
{
  "status": true,
  "message": "Grupo(s) atualizado(s) com sucesso.",
  "data": { "id": 1, "groups": ["admin", "user"] }
}
```

---

## 6. `POST /api/users/{id}/remove-group` — remover grupos do usuário

Não é possível remover os próprios grupos nem de um usuário com cargo igual ou superior ao seu. O usuário precisa permanecer em pelo menos um grupo.

### Body

| Campo | Descrição |
| --- | --- |
| `groups` | Lista de grupos a remover (array ou string separada por vírgula) |

```bash
curl -X POST "http://10.0.1.235:8080/api/users/1/remove-group" \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"groups":["beta"]}'
```

### Resposta

```json
{
  "status": true,
  "message": "Grupo(s) removido(s) com sucesso.",
  "data": { "id": 1, "groups": ["user"] }
}
```

---

## Erros comuns

- `401` — token inválido, expirado ou revogado.
- `403` — sem o header `Authorization`, fora dos grupos permitidos, ou tentativa de gerenciar usuário de cargo igual/superior.
- `404` — usuário alvo não encontrado (`{id}` inexistente ou inválido).
- `400` — validação: banir a própria conta, grupos inválidos, remover todos os grupos, etc.
