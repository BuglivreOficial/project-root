# Acesso à rota `GET /api/profiler/me`

- **Método:** `GET`
- **Rota:** `/api/profiler/me`
- **Base URL:** `http://10.0.1.235:8080/`
- **Autenticação:** obrigatória — Header `Authorization: Bearer <token>`

## 1. Obter o token (login)

```bash
curl -X POST http://10.0.1.235:8080/api/login \
  -H "Content-Type: application/json" \
  -d '{"email":"joao@exemplo.com","password":"SenhaForte123!"}'
```

A resposta traz o token em `data.token`. Copie esse valor.

## 2. Acessar a rota

```bash
curl -X GET http://10.0.1.235:8080/api/profiler/me \
  -H "Authorization: Bearer <TOKEN>" \
  -H "Accept: application/json"
```

## Resposta

```json
{
  "status": 200,
  "message": "Usuário autenticado",
  "data": {
    "id": 1,
    "username": "joao",
    "rule": ["user"],
    "email": "joao@exemplo.com"
  }
}
```

## Erros

- `403` — sem o header `Authorization`.
- `401` — token inválido, expirado ou revogado.
