# Tarefas agendadas (Cron)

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
