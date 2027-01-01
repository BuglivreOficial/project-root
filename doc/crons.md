# Tarefas agendadas (Cron)

## `catalog:purge`

Exclui **definitivamente** os itens do catálogo de mangás cujo soft delete
venceu (`purge_at <= agora`): mangás, capítulos, páginas e taxonomias
(tipos, autores e categorias), apagando também os arquivos enviados.
Deve rodar **uma vez por dia**.

### Agendamento

```cron
30 3 * * * cd /caminho/do/projeto && php spark catalog:purge >> writable/logs/catalog-purge.log 2>&1
```

### Observações

- Exclui, nesta ordem: mangás (com nomes, vínculos de categoria, capítulos e
  páginas), depois capítulos avulsos e por último tipos/autores/categorias e coleções.
- Taxonomias ainda referenciadas por algum mangá são preservadas; elas só são
  removidas quando o mangá que as usa também é excluído.
- O prazo padrão é de 30 dias após o soft delete (configurável em
  `app/Config/Catalog.php`, `$purgeDays`); o `DELETE` pode informar `purge_at`
  para antecipar ou adiar a exclusão.

---

## `accounts:purge`

Exclui contas cujo prazo de exclusão foi vencido. Deve rodar **uma vez por dia**.

### Agendamento

```cron
0 3 * * * cd /caminho/do/projeto && php spark accounts:purge
```

- `0 3 * * *`: todos os dias às 03:00.
- Substitua `/caminho/do/projeto` pelo caminho absoluto do projeto.

### Observações

- O horário deve considerar o fuso horário configurado no servidor.
- Recomenda-se redirecionar a saída para um log para acompanhamento:

```cron
0 3 * * * cd /caminho/do/projeto && php spark accounts:purge >> writable/logs/purge.log 2>&1
```
