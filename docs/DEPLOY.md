# Publicar o GigTrack na Hostinger

O GigTrack é um site **PHP + MySQL** que roda inteiro na Hostinger: páginas, API, banco de dados e
arquivos (logos e anexos). Não depende de nenhum serviço externo.

| O quê | Onde fica na Hostinger |
| --- | --- |
| Código do site (este repositório) | `domains/gigtrack.com.br/public_html` — publicado pelo Git |
| Configuração com senhas | `domains/gigtrack.com.br/gigtrack-config.php` — **fora** da `public_html` e do Git |
| Senha do e-mail do site | `domains/gigtrack.com.br/gigtrack-email.php` — fora da `public_html` e do Git |
| Logos e anexos das bandas | `domains/gigtrack.com.br/gigtrack-arquivos/` — fora da `public_html` |
| Banco de dados | MySQL `u677463664_gigtrack`, usuário `u677463664_gtdbadmin` |
| E-mails do site | caixa `naoresponda@gigtrack.com.br` (e-mail da Hostinger), SMTP `smtp.hostinger.com:465` |

Repositório: https://github.com/mrpaladini/gigtrack · Domínio: **gigtrack.com.br** · PHP 8.1 ou mais novo
(hoje 8.3, com `pdo_mysql`).

---

## Dia a dia: publicar uma mudança

1. Faça e teste a mudança na homologação (`docs/HOMOLOGACAO.md`), na branch `homologacao`.
2. Se mudou CSS ou JS, aumente o `?v=` dos arquivos no `index.html` e no `404.html`
   (ex.: `?v=2.0.1` → `?v=2.0.2`), para os celulares não usarem a versão em cache.
3. Se a mudança precisa de alteração no banco, crie um arquivo novo em `database/migrations/`
   (ex.: `002_nova_coluna.sql`) — veja "Mudanças no banco" abaixo.
4. Publique:

```powershell
cd C:\Dev\gigtrack
git checkout homologacao
git add -A
git commit -m "GigTrack 2.0.2 - descrição da mudança"
git checkout main
git merge homologacao
git push origin main homologacao
git checkout homologacao
```

O deploy automático da Hostinger publica a `main` em poucos segundos.

5. Confira: https://gigtrack.com.br/api/index.php?r=health deve mostrar `"ok":true` e a versão.

## Mudanças no banco

O banco de produção não muda sozinho com o `git push`. Para cada arquivo novo em
`database/migrations/`:

1. hPanel → *Websites → gigtrack.com.br → Bancos de dados → Gerenciar* → **phpMyAdmin** do
   `u677463664_gigtrack`.
2. **Antes de tudo, faça uma cópia:** aba *Exportar* → *Executar* (guarda um `.sql` no seu computador).
3. Aba *SQL* → cole o conteúdo do arquivo da migração → *Executar*.
4. Registre que ela foi aplicada (troque pelo nome do arquivo, sem `.sql`):
   ```sql
   INSERT INTO schema_migrations (version) VALUES ('002_nova_coluna');
   ```

Escreva as migrações de forma que possam rodar com o site no ar (adicionar coluna com valor
padrão, criar tabela). Na homologação o container aplica as migrações sozinho a cada subida.

## E-mails do site

O site envia e-mails pela caixa **naoresponda@gigtrack.com.br**, pelo servidor de e-mail da própria
Hostinger (nada de serviço externo):

| Quando | Para quem |
| --- | --- |
| Alguém cria uma conta | a pessoa: link **Confirmar meu e-mail** (vale 48 h) — confirmou, a conta é liberada na hora |
| Alguém cria uma conta | `ADMIN_NOTIFY_EMAIL` (hoje `contato@gigtrack.com.br`) e admins com e-mail de verdade, só como aviso |
| Um admin libera a conta | a pessoa |
| "Esqueci minha senha" na tela de login | a pessoa (link vale 1 hora, uso único) |

- **Liberação de contas:** quem confirma o e-mail é liberado automaticamente. Quem não confirma
  continua "aguardando liberação" e um admin pode liberar pela Administração, como antes. Na lista
  de usuários aparecem os selos "E-mail não confirmado" e "Liberada pelo e-mail".
- Conta **bloqueada** por um admin não consegue se liberar de novo confirmando o e-mail.
- Não é possível criar conta com e-mail `@gigtrack.com.br` (reservado para logins por nome de usuário).
- Contas que entram só com nome de usuário (`gigadmin`, `arthur`…) não têm caixa de e-mail: não
  recebem nada, e quem esquece a senha pede a um admin.
- **Testar:** Administração (escudo) → **Testar e-mail** — manda um e-mail para `ADMIN_NOTIFY_EMAIL`.
- **Algo não chegou?** phpMyAdmin → tabela `email_log` (cada envio, com o erro se houver).
- **Trocou a senha da caixa** no hPanel (*E-mails → naoresponda → Alterar senha*)? Atualize
  `MAIL_PASS` em `domains/gigtrack.com.br/gigtrack-email.php` (Gerenciador de arquivos), senão os
  envios param.
- A caixa `naoresponda` não precisa ser lida; respostas vão para `contato@` (cabeçalho *Reply-To*).
- O plano de e-mail do gigtrack.com.br vence em **29/11/2027** — renove junto com a hospedagem.

## Cópia de segurança

- **Banco:** a Hostinger faz backups automáticos (hPanel → *Arquivos → Backups*). Antes de qualquer
  mudança grande, exporte também pelo phpMyAdmin.
- **Logos e anexos:** ficam em `gigtrack-arquivos/`, incluída no backup de arquivos da Hostinger.
  Para guardar uma cópia sua: Gerenciador de arquivos → selecione a pasta → *Compactar* → baixe o `.zip`.

## Administração

- Administrador padrão: **gigadmin** (no login, digite só `gigadmin`).
- Contas novas ficam **aguardando liberação** até um admin clicar em **Liberar conta** (escudo no topo).
- Esqueceu a senha? Outro admin redefine pela área administrativa. Se nenhum admin consegue entrar:
  phpMyAdmin → aba *SQL*, com um hash gerado pelo comando abaixo na homologação:
  ```powershell
  docker compose exec app php -r "echo password_hash('SENHA-TEMPORARIA', PASSWORD_DEFAULT), PHP_EOL;"
  ```
  ```sql
  UPDATE users SET password_hash = 'COLE-O-HASH' WHERE email = 'gigadmin@gigtrack.com.br';
  UPDATE profiles p JOIN users u ON u.id = p.id SET p.must_change_password = 1
   WHERE u.email = 'gigadmin@gigtrack.com.br';
  ```
  Tenha sempre **dois administradores** para não depender disso.

---

## Instalação do zero (servidor novo)

Só é preciso se o site for montado de novo em outra conta ou outro domínio.

1. **Site e domínio:** hPanel → *Websites → Adicionar site* com o domínio. Se o domínio estiver no
   Registro.br, aponte os nameservers que a Hostinger indicar. *Segurança → SSL*: instale o
   certificado gratuito (o `.htaccess` já força HTTPS e tira o `www`).
2. **Banco:** *Bancos de dados → MySQL* → crie o banco e o usuário (guarde a senha).
3. **Configuração:** copie `docs/gigtrack-config.exemplo.php` para `domains/<domínio>/gigtrack-config.php`
   (um nível acima da `public_html`) e preencha banco, usuário, senha, uma `APP_SECRET` aleatória de
   48 caracteres e o caminho da pasta de arquivos. Não mude a `APP_SECRET` depois (os links dos
   anexos dependem dela).
4. **Pasta de arquivos:** crie `domains/<domínio>/gigtrack-arquivos` (fora da `public_html`).
   **E-mail:** crie a caixa `naoresponda@<domínio>` no hPanel e o arquivo
   `domains/<domínio>/gigtrack-email.php` com
   `<?php return ['MAIL_USER' => 'naoresponda@<domínio>', 'MAIL_PASS' => '<senha da caixa>'];`
5. **Esquema do banco:** phpMyAdmin → *SQL* → cole `database/migrations/001_esquema_inicial.sql` →
   *Executar*; depois:
   ```sql
   CREATE TABLE schema_migrations (version VARCHAR(150) NOT NULL PRIMARY KEY,
     applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
   INSERT INTO schema_migrations (version) VALUES ('001_esquema_inicial');
   ```
   Repita com cada arquivo seguinte de `database/migrations/` (`002_…`, `003_…`), em ordem.
   (Para trazer dados de outro servidor, importe o `.sql` exportado do phpMyAdmin antigo no lugar
   deste passo, e copie a pasta `gigtrack-arquivos`.)
6. **Código pelo Git:** *Websites → <domínio> → Avançado → GIT*.
   - Repositório privado: copie a chave SSH mostrada ali e cadastre no GitHub em
     *Settings → Deploy keys* (só leitura).
   - A `public_html` precisa estar vazia (apague o `default.php` de boas-vindas).
   - Repositório `git@github.com:mrpaladini/gigtrack.git`, branch `main`, diretório em branco →
     *Criar* → *Deploy*.
   - *Auto Deployment* → copie a URL do webhook → GitHub *Settings → Webhooks → Add webhook*
     (Content type `application/json`, só o evento *push*).
7. **Primeiro administrador** (banco vazio): crie pelo cadastro do site e libere pelo phpMyAdmin:
   ```sql
   UPDATE profiles SET approved = 1 WHERE id = (SELECT id FROM users WHERE email = 'seu@email.com');
   INSERT INTO app_admins (user_id) SELECT id FROM users WHERE email = 'seu@email.com';
   ```
8. Confira com a lista abaixo.

## Conferir depois de publicar

1. https://gigtrack.com.br abre a tela de login com cadeado; `http://` e `www.` redirecionam.
2. https://gigtrack.com.br/api/index.php?r=health → `"ok":true`, versão e `"env":"producao"`.
3. Devem dar **403 Forbidden**: `/api/lib/base.php`, `/bin/gigtrack.php`, `/database/`,
   `/docker-compose.yml`, `/README.md`, `/.env.example`.
4. Entre, abra uma banda, uma música com cifra, um show; gere o PDF; envie e abra um anexo.
5. No celular: Chrome (Android) → menu → *Instalar app*; iPhone → Safari → *Compartilhar →
   Adicionar à Tela de Início*.

## Problemas comuns

| Sintoma | Causa provável |
| --- | --- |
| "O banco de dados está indisponível" | `gigtrack-config.php` ausente, fora do lugar ou com senha errada (se trocou a senha do banco no hPanel, atualize o arquivo) |
| Não abre anexos/logos ("APP_SECRET não configurado") | `APP_SECRET` vazia ou com menos de 32 caracteres no `gigtrack-config.php` |
| Erro ao enviar arquivo | Pasta `gigtrack-arquivos` inexistente ou caminho errado em `STORAGE_DIR` |
| Página em branco, erro de CSP no console | Algum script/fonte de outro domínio: o site só carrega arquivos dele mesmo |
| Mudança no CSS/JS não aparece no celular | Aumente o `?v=` no `index.html` |
| Deploy do Git falha na primeira vez | `public_html` não estava vazia |
| "Muitas tentativas de login" | Proteção contra força bruta: espere 15 minutos |
| E-mails não chegam | Administração → *Testar e-mail*; veja o erro na tabela `email_log`. Senha da caixa errada em `gigtrack-email.php` é o mais comum. Confira também o spam |
