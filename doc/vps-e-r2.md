# API na VPS e imagens no Cloudflare R2

A API e o banco ficam na VPS (Ubuntu 24.04). As capas e páginas ficam no R2 e os
apps as baixam direto de lá. O banco guarda só o caminho relativo
(`mangas/...`), então trocar o domínio das imagens não exige mudar o banco.

Nenhuma chave vai para o Git: todas ficam no `.env`.

## 1. R2

1. Crie o bucket no painel da Cloudflare, em R2.
2. Em **Settings > Custom Domains** do bucket, conecte um endereço como
   `img.seudominio.com`. O domínio precisa estar na mesma conta da Cloudflare. O
   endereço `r2.dev` tem limite de acessos e serve só para teste.
3. Em **Manage API Tokens**, crie uma chave **Object Read & Write** só para esse bucket.

```
MEDIA_DRIVER = r2
R2_ENDPOINT = https://<id da conta>.r2.cloudflarestorage.com
R2_BUCKET = buglivreoficial
R2_ACCESS_KEY_ID = ...
R2_SECRET_ACCESS_KEY = ...
R2_PUBLIC_URL = https://img.seudominio.com
```

Se o bucket foi criado na jurisdição da União Europeia, o endereço é
`https://<id da conta>.eu.r2.cloudflarestorage.com`. Sem o `.eu`, o R2 responde
`403 AccessDenied`.

Com `MEDIA_DRIVER = local` (padrão), tudo continua em `public/uploads`.

## 2. VPS

Aponte `api.seudominio.com` para o IP da VPS. Na Cloudflare, deixe esse registro
como **DNS only** (nuvem cinza): com o proxy ligado, o plano gratuito recusa
envios acima de 100 MB, e um CBZ pode ter 200 MB.

```bash
sudo DOMAIN=api.seudominio.com EMAIL=voce@exemplo.com bash deploy/instalar-vps.sh
```

O script instala Nginx, PHP 8.3, banco, HTTPS, tarefas diárias e backup do banco
(14 dias, em `/var/backups/bug-livre`). Use `DB_SERVER=mariadb` se o banco antigo
for MariaDB. Depois, preencha `/var/www/bug-livre/.env` com as chaves do nexustoons e do R2.

## 3. Mudança

1. No servidor antigo, com as chaves `R2_*` no `.env` e `MEDIA_DRIVER` ainda em
   `local`, copie as imagens (pode levar tempo; a API continua no ar):
   `php spark media:sync`
2. Pare a API antiga, para nada novo ser gravado nela.
3. Repita `php spark media:sync`. Ele envia só o que falta e termina com
   "Todas as imagens citadas no banco estão no R2".
4. Exporte o banco: `mysqldump --single-transaction --no-tablespaces ci4 | gzip > banco.sql.gz`
5. Leve o arquivo para a VPS e importe: `gunzip -c banco.sql.gz | sudo mysql buglivre`
6. Na VPS: `MEDIA_DRIVER = r2` no `.env` e `sudo -u www-data php spark migrate --all`.
7. Teste, e só então publique os apps com o endereço novo.

O `media:sync` não apaga nada. Guarde `public/uploads` e o banco antigo até
confirmar que está tudo certo; para voltar atrás, basta ligar a API antiga.

## Atualizar a API na VPS

```bash
cd /var/www/bug-livre && sudo git pull --ff-only && sudo composer install --no-dev -o \
  && sudo -u www-data php spark migrate --all && sudo systemctl reload php8.3-fpm
```

## Páginas em AVIF

O Android só abre AVIF a partir do 12, então a API converte AVIF em WEBP ao receber capas,
páginas e CBZ. Precisa do pacote `libavif-bin` (o GD do Ubuntu não lê AVIF):

```bash
sudo apt-get install -y libavif-bin
```

Um capítulo de 14 MB leva cerca de 30 segundos para converter e ocupa um processo do PHP nesse
tempo. Por isso a instalação sobe `pm.max_children` para 12.

## Testes

`MediaTest` usa um servidor compatível com S3 quando existem `R2_TEST_ENDPOINT`,
`R2_TEST_BUCKET`, `R2_TEST_ACCESS_KEY_ID` e `R2_TEST_SECRET_ACCESS_KEY`. Sem eles,
os testes do R2 são pulados. Nunca use o bucket real.
