# Mudanças

## 2.4.0 — 18/12/2026 · Integrantes, instrumentos e escalação do show

**Correção — o cadastro de música "fechava sozinho"** e perdia o que tinha sido digitado. Eram três causas:
- Tocar ou soltar o dedo fora da janela fechava o formulário. No celular isso acontece sem querer
  (o teclado some e a tela muda de tamanho; ou selecionar texto e soltar fora). Agora os formulários
  só fecham pelo **X** ou **Cancelar**.
- O **Enter/"Ir"** do teclado do celular salvava e fechava a música no meio do preenchimento (bastava
  o nome). Agora ele passa para o próximo campo; salvar é só pelo botão **Salvar**.
- Ao trocar de app (copiar o link do Cifra Club, escolher um arquivo) o celular pode recarregar a
  página. O que está sendo digitado fica guardado como **rascunho** e o cadastro reabre preenchido
  (música, show e integrante). O rascunho some ao salvar ou cancelar. O arquivo anexo precisa ser
  escolhido de novo.
- O foco não pula mais para o primeiro campo a cada "Salvando…", e no celular o teclado não abre
  sozinho ao abrir um formulário.

**Novo — aba Banda:**
- **Integrantes**: nome e o que cada um toca (pode ser mais de um instrumento). Não precisam ter conta
  no GigTrack.
- **Instrumentos** da banda (ou funções: Voz, Guitarra base, Guitarra solo…). Botão "Adicionar os mais
  comuns", renomear tocando no nome, excluir. Não deixa nome repetido. Dá para criar um instrumento
  novo direto no cadastro do integrante.
- A lista "Integrantes com acesso" virou **Contas com acesso ao GigTrack** (quem pode editar).

**Novo — escalação do show** (quem faz o quê, ex.: Marcio → guitarra base, Bruno → guitarra solo):
- No show, a caixa **Escalação do show**: uma linha por função, com o instrumento e o integrante.
  Na lista de integrantes, quem tem aquele instrumento no cadastro aparece primeiro ("Tocam
  Guitarra solo"); dá para escolher outro só naquele show (aparece um aviso) ou deixar "a definir".
- Show novo já nasce com a **formação da banda** (cada integrante no instrumento dele). Botão
  "Usar a formação da banda" quando a escalação está vazia.
- A escalação sai no **PDF do setlist**, logo abaixo da data.
- Excluir um integrante deixa a função dele "a definir" nos shows; excluir um instrumento tira as
  linhas dele da escalação.

- Carregar a banda ficou mais rápido (setlists dos shows carregados em paralelo).
- Banco: `database/migrations/005_integrantes_instrumentos.sql` (`instruments`, `musicians`,
  `musician_instruments`, `show_lineup`). Funções novas: `save_musician`, `add_default_instruments`.
- Testes: 27 casos novos na API (acesso entre bandas, nomes repetidos, escalação) e o fluxo
  completo de integrantes/escalação/rascunho nos 5 tamanhos de tela.

## 2.3.0 — 18/12/2026 · Comentário por música no setlist

- No show, cada música do setlist ganha o campo **Comentário para o vocalista** (ex.: "Neste momento
  cumprimentar o público", "Troca de guitarrista"). Salva ao sair do campo ou ao apertar Enter.
- No **PDF do setlist** o comentário sai logo abaixo da música, em **negrito, vermelho e em
  maiúsculas**, para ler de longe no palco. Comentários longos quebram em mais de uma linha.
- O comentário é do show (a mesma música pode ter outro comentário em outro show) e acompanha a
  música ao reordenar. Máximo de 300 caracteres.
- PDF com um pouco mais de espaço entre as músicas.
- Banco: `database/migrations/004_comentario_setlist.sql` (coluna `show_songs.note`).

## 2.2.0 — 17/12/2026 · Confirmação de e-mail libera a conta sozinha

- Ao criar a conta, a pessoa recebe **"Confirme o seu e-mail"**. Clicou no link (vale 48 horas), a
  conta é liberada na hora, sem esperar um administrador. Quem não confirma continua aguardando e
  o admin pode liberar como antes.
- Tela de espera mostra para qual e-mail foi o link, com **Reenviar e-mail de confirmação**
  (até 3 por hora) e **Já confirmei — entrar**.
- O link funciona em qualquer aparelho (não precisa estar logado); quem está logado entra direto.
- Conta bloqueada por um admin não se libera de novo pela confirmação.
- Não dá mais para criar conta com e-mail `@gigtrack.com.br` (reservado para logins por usuário).
- Administração: selos "E-mail não confirmado" e "Liberada pelo e-mail". O aviso aos admins passa a
  ser só informativo ("Nova conta no GigTrack").
- Banco: `database/migrations/003_confirmar_email.sql` (`email_verifications`).

## 2.1.0 — 17/12/2026 · E-mails do site e "esqueci minha senha"

- O site envia e-mails pela caixa **naoresponda@gigtrack.com.br**, direto pelo servidor de e-mail da
  Hostinger (SMTP próprio em `api/lib/email.php`, sem bibliotecas nem serviços externos):
  - aviso aos administradores quando alguém cria uma conta;
  - aviso à pessoa quando a conta é liberada;
  - **"Esqueci minha senha"** na tela de login: link por e-mail, vale 1 hora, uso único, limite de
    pedidos; trocar a senha encerra as sessões abertas.
- Administração: botão **Testar e-mail**. Cada envio fica registrado na tabela `email_log`.
- Senha da caixa num arquivo separado no servidor (`gigtrack-email.php`, fora da `public_html`).
- Banco: `database/migrations/002_emails_e_senhas.sql` (`password_resets`, `email_log`).
- Homologação: Mailpit (http://localhost:8182) recebe os e-mails sem mandar nada para fora.
- `bin/gigtrack.php testar-email <destino>`.

## 2.0.1 — 17/12/2026 · Site 100% independente

- **No ar em produção** com o MySQL da Hostinger (dados e logos trazidos da versão anterior).
- **Fontes hospedadas no próprio site** (`assets/fonts/`): o site não carrega mais nada de outro
  domínio (saem os links do Google Fonts; o CSP só permite o próprio site).
- Saem os restos da versão anterior: pasta `supabase/`, comando de importação e referências no código.
- `docs/DEPLOY.md` reescrito para a produção com MySQL (publicar, migrações, backup, recuperação do
  admin, instalação do zero).
- `bin/gigtrack.php senha <login>` redefine a senha de alguém pela linha de comando.
- Homologação nas portas 8180 (app), 8181 (phpMyAdmin) e 3317 (MySQL).

## 2.0.0 — 17/12/2026 · Sai o Supabase, entra MySQL

- **Banco MySQL** (`database/migrations/001_esquema_inicial.sql`), compatível com o MySQL/MariaDB da
  Hostinger. Mesmas tabelas e colunas de antes.
- **API própria em PHP** (`api/`): login com sessão em cookie HttpOnly e limite de tentativas,
  as mesmas regras de acesso do RLS (cada um só vê e altera as próprias bandas), as mesmas funções
  (`create_band`, `copy_song_to_band`, `admin_*`…) e os arquivos (logos/anexos) numa pasta fora do
  site, abertos por links assinados que expiram.
- **App quase sem mudança**: `assets/js/gigtrack-api.js` tem a mesma interface do supabase-js.
  Sai `assets/vendor/supabase-*.js`; o CSP do `.htaccess` não libera mais `*.supabase.co`.
- **Homologação em containers**: `docker-compose.yml` com MySQL 8, PHP 8.3/Apache (lendo o mesmo
  `.htaccess`) e phpMyAdmin; migrações e criação do gigadmin automáticas. Ver `docs/HOMOLOGACAO.md`.
- `bin/gigtrack.php` (status, migrar, criar-admin).
- Sai o acesso automático (`cron/keepalive.php`) e o monitor na Administração: o MySQL não pausa.
- Testes: `tests/test-api.py` (77 verificações contra a API de verdade); o teste das telas usa
  `tests/mock-api.js` no lugar do `mock-supabase.js`.
- Pendente para produção: criar o banco na Hostinger, importar os dados e arquivos do Supabase,
  `gigtrack-config.php` fora da `public_html`.

## 1.4.0 — 26/11/2026 · Troca de tom, novos usuários e acesso automático

- **Troca de tom corrigida.** A tela de cifra usava o tom cadastrado da música (tom da banda) como se
  fosse o tom do texto colado; agora o tom vem da própria cifra (linha "Tom:" do Cifra Club ou análise
  dos acordes, não só do primeiro). Novo botão **Tom da banda**; seletor só com tons do mesmo modo;
  C# ↔ Db troca a grafia; linhas com N.C. e rótulos ("Intro G D") também mudam de tom; na aba Editar
  dá para dizer em que tom a cifra está escrita; salvar não troca mais o tom da banda sem querer.
- **Novo usuário pela área administrativa** (e-mail ou nome de usuário, senha temporária, opção de
  admin). A conta nasce liberada e pede senha nova no primeiro acesso.
- **Acesso automático** pelo agendador da Hostinger (`cron/keepalive.php`) para o Supabase não pausar
  o projeto; monitor na área administrativa.
- Formulários não perdem mais o que foi digitado quando aparece um erro ou o "Salvando…".
- Banco: migrations `20261126010000_admin_criar_usuario.sql` e `20261126020000_keepalive.sql`.
- Testes: `tests/test-cifra-core.js` e `tests/test-keepalive.sh`.

## 1.3.1 — 06/11/2026 · Correção

- Ao abrir o site, a tela "Configuração pendente" aparecia por um instante antes do app carregar:
  o primeiro desenho acontecia antes de ler a configuração. Corrigido, com teste automático.

## 1.3.0 — 06/11/2026 · Liberação de contas pelo admin

- Contas novas ficam **aguardando liberação**: a pessoa vê uma tela de espera e não consegue criar
  banda, entrar com convite nem ver músicas públicas até um admin liberar (regra garantida no banco).
- Na área administrativa: selo "Aguardando liberação", botão **Liberar conta** (também confirma o
  e-mail, então funciona com ou sem o "Confirm email" do Supabase) e **Bloquear** para contas liberadas.
- O ícone de escudo mostra quantas contas estão esperando.
- Ninguém altera o próprio status de aprovação pela API (permissões por coluna em `profiles`).
- Contas que já existiam e estavam confirmadas ficaram liberadas automaticamente.
- Banco: migration `20261106220000_aprovacao_contas.sql`.

## 1.2.0 — 06/11/2026 · Administração, músicas públicas e cópias

- **Área administrativa** (menu com escudo no topo, só para o grupo *admins*): lista de usuários com
  data de criação, último acesso e número de bandas; **redefinir senha** (gera uma senha temporária
  para copiar e enviar; a pessoa é obrigada a criar uma nova no próximo login e as sessões abertas
  dela são encerradas); **tornar/tirar administrador** (ninguém tira a si mesmo).
- Usuário administrador padrão **gigadmin** (entra só com o nome de usuário, sem e-mail), com troca
  de senha obrigatória no primeiro acesso.
- Login aceita **e-mail ou usuário**.
- **Minha conta** (ícone de chave): trocar a própria senha.
- **Músicas públicas**: opção no formulário da música; biblioteca "Músicas públicas" para buscar e
  copiar músicas de outros usuários (sem comentário e sem anexo).
- **Copiar música para outra banda**: botão em cada música; leva tom, duração, links, cifra,
  comentário e anexo. Cada banda fica com a sua cópia.
- Cadastro sem e-mail de confirmação (com a opção desligada no Supabase).
- Banco: migration `20261106200000_admin_publicas_copias.sql`.

## 1.1.0 — 06/11/2026 · Link do Cifra Club

- O Cifra Club recusa acessos vindos do servidor (HTTP 403), então a busca automática da cifra saiu.
- No lugar, cada música guarda o **link do Cifra Club** (aceita colar sem `https://`; links de outros
  sites são recusados). O link aparece como atalho "Cifra Club" na lista de músicas, no setlist e
  como botão "Abrir no Cifra Club" na tela de cifra.
- A cifra dentro do app continua: copiar no Cifra Club e colar na aba *Editar* (com troca de tom).
- Removido `api/cifra.php` e seus testes; o site não precisa mais de PHP.
- Arquivos CSS/JS com `?v=1.1.0` para os navegadores baixarem a versão nova.

## 1.0.0 — 06/11/2026 · GigTrack

- Novo nome: **Backline → GigTrack**, no domínio **gigtrack.com.br**.
- Hospedagem muda da Vercel para a **Hostinger**:
  - importador de cifras reescrito em PHP (`api/cifra.php`), com cache de 6 h e limite de uso;
  - `.htaccess` com HTTPS obrigatório, domínio sem `www`, cabeçalhos de segurança (CSP), cache e
    bloqueio das pastas internas.
- Celular e tablet:
  - botões com tamanho de dedo, campos de 16 px (sem zoom no iPhone), áreas seguras do iPhone;
  - listas de músicas e setlist reorganizadas em telas estreitas, sem rolagem lateral;
  - editor do show lado a lado a partir de 820 px (tablet deitado), empilhado abaixo disso;
  - tela de cifra em tela cheia no celular, com letra menor por padrão;
  - pode ser instalado como app (manifesto + ícones).
- supabase-js 2.119.0 e jsPDF 4.2.1 hospedados no próprio site (sem CDN).
- Link de confirmação de e-mail volta para o endereço do site.
- PDF do setlist baixado direto pelo navegador.
- Correção: ícone de calendário enorme no cabeçalho do show.
- Correção: títulos longos empurravam os botões do setlist para fora da tela.
- Repositório organizado para o GitHub, com testes automáticos (GitHub Actions).
