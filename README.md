# GigTrack

**Repertório, setlists e cifras da banda — [gigtrack.com.br](https://gigtrack.com.br)**

O GigTrack organiza o que a banda toca: catálogo de músicas (tom, duração, links do YouTube,
Spotify e Cifra Club, arquivo de partitura), cifras com troca de tom, shows com setlist ordenado, tempo total de
show e PDF pronto para colar no palco, integrantes e instrumentos da banda e a escalação de cada show
(quem toca o quê). Cada integrante tem a própria conta; o dono da banda convida
os outros com um código.

Músicas podem ser **copiadas entre bandas** e marcadas como **públicas**, para outros usuários
copiarem pela biblioteca de músicas públicas. Administradores (grupo *admins*) têm uma **área
administrativa** para ver os usuários e redefinir senhas.

Funciona no celular, no tablet e no computador, e pode ser instalado na tela inicial como um app.

## Como é feito

| Parte | Tecnologia |
| --- | --- |
| Site | HTML, CSS e JavaScript puros — sem build |
| API, login e arquivos | PHP 8.1+ (`api/`), sessões em cookie HttpOnly, arquivos fora da pasta pública |
| E-mails | caixa naoresponda@gigtrack.com.br pelo SMTP da Hostinger (`api/lib/email.php`) |
| Banco | MySQL 8 / MariaDB (o da Hostinger) — esquema em `database/migrations/` |
| PDF do setlist | jsPDF 4.2.1 (hospedado em `assets/vendor/`) |
| Fontes | Big Shoulders Display, Work Sans e IBM Plex Mono (hospedadas em `assets/fonts/`, licença OFL) |
| Hospedagem | Hostinger, publicada a partir deste repositório (Git do hPanel) |
| Homologação | Docker: MySQL 8 + PHP/Apache + phpMyAdmin (`docker-compose.yml`) |

## Estrutura

```
gigtrack/
├── index.html               página do app
├── 404.html                 página de erro
├── manifest.webmanifest     instalar como app (Android, iPhone, tablets)
├── .htaccess                HTTPS, domínio sem www, segurança, cache e bloqueios
├── robots.txt · sitemap.xml
├── assets/
│   ├── css/styles.css       visual (claro/escuro automático, responsivo)
│   ├── js/config.js         endereço da API
│   ├── js/gigtrack-api.js   cliente da API (login, dados, arquivos)
│   ├── js/app.js            o app (telas, bandas, músicas, shows, PDF)
│   ├── js/cifra-core.js     transposição de acordes
│   ├── js/cifra-ui.js       tela de cifra
│   ├── img/                 ícones e imagem de compartilhamento
│   ├── fonts/               fontes (cópias locais)
│   └── vendor/              jsPDF (cópia local)
├── api/                     API em PHP (index.php + lib/ com regras de acesso)
├── bin/gigtrack.php         comandos: status, migrar, criar-admin
├── database/migrations/     esquema MySQL
├── docker/ · docker-compose.yml · .env.example   ambiente de homologação
├── tests/                   testes automáticos (não vão para o ar)
├── docs/HOMOLOGACAO.md      subir a homologação com Docker
├── docs/DEPLOY.md           passo a passo de publicação na Hostinger
└── .github/workflows/       roda os testes a cada envio ao GitHub
```

As pastas `api/lib/`, `bin/`, `database/`, `docker/`, `docs/` e `tests/` ficam no servidor (o Git da Hostinger copia o repositório
inteiro), mas o `.htaccess` bloqueia o acesso a elas pelo navegador.

## Publicar

Veja **[docs/DEPLOY.md](docs/DEPLOY.md)**. Em resumo: conectar este repositório no Git do hPanel
(pasta `public_html`), ligar o deploy automático, ativar o SSL, criar o banco MySQL e o
`gigtrack-config.php` fora da `public_html`.
Depois disso, cada `git push` na branch `main` atualiza o site.

## Rodar no computador (homologação)

```powershell
copy .env.example .env      # e troque as senhas
docker compose up -d --build
```

Abra http://localhost:8180 (phpMyAdmin em http://localhost:8181, e-mails de teste em http://localhost:8182). Passo a passo completo em
**[docs/HOMOLOGACAO.md](docs/HOMOLOGACAO.md)**.

## Testes

```bash
node tests/test-cifra-core.js                     # núcleo de cifras (tom e transposição)
python tests/test-api.py http://localhost:8180 gigadmin "SENHA"   # API PHP + MySQL de verdade
pip install playwright && playwright install chromium
python3 tests/run-tests.py                        # app completo em 5 tamanhos de tela
```

O `test-api.py` roda contra a homologação e confere login, regras de acesso entre bandas, contas
pendentes, administração, arquivos e links assinados. O teste do app usa uma API simulada
(`tests/mock-api.js`) e confere, em celular (360 e
390 px), tablet (768 e 1024 px) e desktop: o fluxo completo, ausência de rolagem lateral, botões com
tamanho de dedo, campos que não dão zoom no iPhone, link do Cifra Club, PDF, tela de cifra e o
Content-Security-Policy.
As capturas ficam em `tests/output/`.

## Atualizar arquivos CSS/JS

Os arquivos são referenciados com `?v=2.0.0` no `index.html` e ficam 30 dias em cache. Ao mudar
CSS ou JS, aumente esse número (ex.: `?v=2.0.1`) para os celulares baixarem a versão nova.

## Administração

- O usuário administrador padrão é **gigadmin** (no login, digite só `gigadmin`). A senha inicial foi
  passada à parte e precisa ser trocada no primeiro acesso.
- Contas novas ficam **aguardando liberação** até um admin clicar em **Liberar conta**.
- Quem está no grupo *admins* vê o ícone de escudo no topo (com o número de contas esperando) → lista
  de usuários, **Liberar conta**, **Bloquear**, **Redefinir senha** e **Tornar/Tirar admin**.
- As permissões ficam na API (`api/lib/rpc.php`, funções `admin_*` com verificação de `app_admins`);
  o app só mostra ou esconde os botões.
- Criar um admin pela linha de comando: `php bin/gigtrack.php criar-admin <login>`.
- Login por nome de usuário: um texto sem `@` vira `<usuário>@gigtrack.com.br`.

## Cifras e Cifra Club

O Cifra Club bloqueia acessos automáticos vindos de servidores (HTTP 403), por isso o GigTrack não
busca a cifra sozinho. Cada música guarda o **link do Cifra Club**, que aparece como atalho na lista,
no setlist e na tela de cifra. Para ter a cifra dentro do app (com troca de tom), abra o link, copie
a cifra e cole na aba *Editar*.

## Histórico

O GigTrack começou como **Backline** (protótipo dentro do Claude, depois site na Vercel). O nome
mudou em novembro de 2026, junto com a mudança para a Hostinger e o domínio gigtrack.com.br.
Desde a versão 2.0 (dez/2026) tudo roda na Hostinger — páginas, API, banco MySQL e arquivos —
sem depender de serviços externos.