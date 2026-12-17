# Ambiente de homologação (Docker)

O GigTrack 2.0 roda com **PHP + MySQL** (sem Supabase). A homologação sobe três containers no seu
computador:

| Container | O que é | Endereço |
| --- | --- | --- |
| `app` | PHP 8.3 + Apache, lendo o mesmo `.htaccess` da Hostinger | http://localhost:8080 |
| `db` | MySQL 8.0 (dados num volume do Docker) | `localhost:3307` (só no seu computador) |
| `phpmyadmin` | phpMyAdmin para ver/editar o banco | http://localhost:8081 |

O código do site **não é copiado** para dentro do container: a pasta `C:\Dev\gigtrack` é montada
direto. Editou um arquivo, é só recarregar o navegador.

## 1. Instalar o Docker (uma vez)

1. Instale o **Docker Desktop** para Windows: https://www.docker.com/products/docker-desktop/
   (ele pede para ativar o WSL 2; aceite e reinicie se pedir).
2. Abra o Docker Desktop e espere aparecer "Engine running".

## 2. Configurar (uma vez)

No terminal (PowerShell), na pasta do projeto:

```powershell
cd C:\Dev\gigtrack
copy .env.example .env
notepad .env
```

No `.env`, troque:

- `DB_PASS` e `DB_ROOT_PASS` — senhas do MySQL da homologação;
- `APP_SECRET` — chave aleatória com 32+ caracteres (assina os links dos arquivos). Para gerar uma:
  ```powershell
  -join ((48..57)+(65..90)+(97..122) | Get-Random -Count 48 | % {[char]$_})
  ```
- `GIGADMIN_PASSWORD` — senha inicial do **gigadmin**, criado na primeira subida
  (o sistema obriga a trocar no primeiro login).

O `.env` não vai para o GitHub (está no `.gitignore`).

## 3. Subir

```powershell
docker compose up -d --build
```

Na primeira vez demora alguns minutos (baixa as imagens). Depois:

- abra **http://localhost:8080** e entre com `gigadmin` + a senha do `.env`;
- o container `app` aplica sozinho as migrações de `database/migrations/` a cada subida.

Para testar no celular na mesma rede Wi-Fi: `http://<IP do computador>:8080`
(o IP aparece em `ipconfig`). O `.htaccess` não força HTTPS para localhost e IPs da rede local.

## Git: trabalhe na branch `homologacao`

A `main` publica direto na Hostinger (deploy automático). Enquanto o banco de produção não estiver
pronto, guarde a 2.0 numa branch separada:

```powershell
git checkout -b homologacao
git add -A
git commit -m "GigTrack 2.0.0 - MySQL + API PHP + homologação em Docker"
git push -u origin homologacao
```

## Trazer os dados da produção (Supabase)

O export fica em `database/import/supabase-dump.json` (fora do Git: tem os hashes das senhas).
Para carregar na homologação, **substituindo** o que houver nela:

```powershell
docker compose exec app php bin/gigtrack.php importar-supabase database/import/supabase-dump.json --substituir
```

Os usuários entram com as **mesmas senhas da produção** (inclusive o gigadmin). Se não lembrar a
senha de alguém:

```powershell
docker compose exec app php bin/gigtrack.php senha gigadmin
```

## Comandos do dia a dia

```powershell
docker compose ps                                   # o que está rodando
docker compose logs -f app                          # erros do PHP/Apache
docker compose exec app php bin/gigtrack.php status # conexão, migrações, contagens
docker compose exec app php bin/gigtrack.php migrar # aplicar migrações novas
docker compose exec app php bin/gigtrack.php criar-admin fulano   # novo admin (pede a senha)
docker compose stop                                 # parar (mantém os dados)
docker compose up -d                                # subir de novo
docker compose down                                 # remover containers (mantém os dados)
docker compose down -v                              # APAGA banco e arquivos da homologação
```

## Testes

```powershell
# API de verdade (PHP + MySQL): 77 verificações de login, permissões, arquivos, admin
python tests/test-api.py http://localhost:8080 gigadmin "SENHA-ATUAL-DO-GIGADMIN"

# Telas (API simulada, não precisa do Docker)
python tests/run-tests.py
```

O `test-api.py` cria contas `teste-…@teste.local` e bandas de teste no banco da homologação. Para
começar do zero: `docker compose down -v` e `docker compose up -d`.

## Como a API substitui o Supabase

| Antes (Supabase) | Agora |
| --- | --- |
| Postgres + RLS | MySQL; as mesmas regras de acesso ficam em `api/lib/tabelas.php` |
| Funções SQL (`rpc`) | `api/lib/rpc.php` (mesmos nomes e mensagens) |
| Supabase Auth | `api/lib/auth.php`: senhas bcrypt, sessão em cookie HttpOnly, limite de tentativas |
| Storage `band-files` | `api/lib/arquivos.php`: arquivos fora da pasta pública, links assinados |
| `supabase-js` | `assets/js/gigtrack-api.js` (mesma interface; o app quase não mudou) |
| Keepalive (projeto pausava) | não é mais necessário — o MySQL não pausa |

Endereço da API: `/api/index.php?r=<rota>`. Toda chamada que altera dados exige o cabeçalho
`X-GigTrack: 1` (proteção contra CSRF). As senhas antigas do Supabase (bcrypt) continuam válidas se
os usuários forem importados.

## Problemas comuns

| Sintoma | O que fazer |
| --- | --- |
| `defina DB_PASS no arquivo .env` | Faltou criar o `.env` (passo 2) |
| Porta 8080/8081/3307 em uso | Mude `APP_PORT`, `PMA_PORT` ou `DB_PORT_HOST` no `.env` |
| "O banco de dados está indisponível" | `docker compose logs db`; espere o MySQL terminar de iniciar |
| Mudou a senha no `.env` e o MySQL não aceita | A senha só vale na criação do volume: `docker compose down -v` (apaga os dados) |
| gigadmin não existe | `GIGADMIN_PASSWORD` estava vazio: `docker compose exec app php bin/gigtrack.php criar-admin gigadmin` |
