# Ambiente de homologação (Docker)

O GigTrack roda com **PHP + MySQL**. A homologação sobe três containers no seu
computador:

| Container | O que é | Endereço |
| --- | --- | --- |
| `app` | PHP 8.3 + Apache, lendo o mesmo `.htaccess` da Hostinger | http://localhost:8180 |
| `db` | MySQL 8.0 (dados num volume do Docker) | `localhost:3317` (só no seu computador) |
| `phpmyadmin` | phpMyAdmin para ver/editar o banco | http://localhost:8181 |
| `mailpit` | Caixa de e-mail de teste: todo e-mail que o site "envia" aparece aqui | http://localhost:8182 |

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

- abra **http://localhost:8180** e entre com `gigadmin` + a senha do `.env`;
- o container `app` aplica sozinho as migrações de `database/migrations/` a cada subida.

Para testar no celular na mesma rede Wi-Fi: `http://<IP do computador>:8180`
(o IP aparece em `ipconfig`). O `.htaccess` não força HTTPS para localhost e IPs da rede local.

## Git: teste na branch `homologacao`, publique pela `main`

A `main` publica direto na Hostinger (deploy automático). Faça as mudanças na `homologacao`, teste
aqui e só então junte na `main` (passo a passo em `docs/DEPLOY.md`).

## Copiar os dados da produção para a homologação

1. No hPanel → *Bancos de dados* → phpMyAdmin do `u677463664_gigtrack` → **Exportar** (formato SQL, rápido).
2. Abra http://localhost:8181 (phpMyAdmin da homologação), escolha o banco `gigtrack`, apague as
   tabelas (*Marcar todas → Eliminar*) e use **Importar** com o arquivo baixado.
3. Os logos e anexos ficam em `domains/gigtrack.com.br/gigtrack-arquivos` (Gerenciador de arquivos →
   compactar → baixar). Para copiar para o container:
   `docker compose cp gigtrack-arquivos/. app:/var/www/gigtrack-arquivos/`
4. Se não lembrar a senha de alguém na homologação:
   `docker compose exec app php bin/gigtrack.php senha gigadmin`

O export da produção tem os hashes das senhas: guarde fora do Git (a pasta `database/import/` já
está no `.gitignore`).

## E-mails na homologação

Nenhum e-mail sai para a internet: o site manda tudo para o **Mailpit**
(http://localhost:8182). Crie uma conta (chega o "Confirme o seu e-mail"), libere pela
Administração ou use "Esqueci minha senha" e veja a mensagem chegar ali — os links dos e-mails
apontam para http://localhost:8180.
Teste rápido: `docker compose exec app php bin/gigtrack.php testar-email voce@exemplo.com`.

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
# API de verdade (PHP + MySQL): 87 verificações de login, permissões, arquivos, admin
python tests/test-api.py http://localhost:8180 gigadmin "SENHA-ATUAL-DO-GIGADMIN"

# Telas (API simulada, não precisa do Docker)
python tests/run-tests.py
```

O `test-api.py` cria contas `teste-…@teste.local` e bandas de teste no banco da homologação. Para
começar do zero: `docker compose down -v` e `docker compose up -d`.

## Como a API funciona

| Parte | Arquivo |
| --- | --- |
| Regras de acesso (cada um só vê as próprias bandas) | `api/lib/tabelas.php` |
| Funções do app (`create_band`, `copy_song_to_band`, `admin_*`…) | `api/lib/rpc.php` |
| Login: senhas bcrypt, sessão em cookie HttpOnly, limite de tentativas | `api/lib/auth.php` |
| Logos e anexos fora da pasta pública, links assinados | `api/lib/arquivos.php` |
| Cliente usado pelo app | `assets/js/gigtrack-api.js` |

Endereço da API: `/api/index.php?r=<rota>`. Toda chamada que altera dados exige o cabeçalho
`X-GigTrack: 1` (proteção contra CSRF).

## Problemas comuns

| Sintoma | O que fazer |
| --- | --- |
| `defina DB_PASS no arquivo .env` | Faltou criar o `.env` (passo 2) |
| Porta 8180/8181/8182/3317 em uso | Mude `APP_PORT`, `PMA_PORT`, `MAIL_UI_PORT` ou `DB_PORT_HOST` no `.env` |
| "O banco de dados está indisponível" | `docker compose logs db`; espere o MySQL terminar de iniciar |
| Mudou a senha no `.env` e o MySQL não aceita | A senha só vale na criação do volume: `docker compose down -v` (apaga os dados) |
| gigadmin não existe | `GIGADMIN_PASSWORD` estava vazio: `docker compose exec app php bin/gigtrack.php criar-admin gigadmin` |
