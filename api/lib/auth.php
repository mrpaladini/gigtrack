<?php
/**
 * GigTrack — contas, login e sessões.
 *
 * Senhas com password_hash (bcrypt); hashes "$2a$" antigos continuam valendo e são regravados no login.
 * A sessão é um token aleatório num cookie HttpOnly; o banco guarda só o SHA-256 dele.
 */
declare(strict_types=1);

const GT_COOKIE = 'gt_sess';
const GT_MIN_PASSWORD_SELF = 6;    // cadastro / troca da própria senha
const GT_MIN_PASSWORD_ADMIN = 8;   // senhas definidas pelo administrador
const GT_LOGIN_MAX_FAILS_IP = 40;    // em 15 minutos (várias pessoas podem dividir o mesmo IP)
const GT_LOGIN_MAX_FAILS_EMAIL = 8;  // em 15 minutos

function current_user(): ?array
{
    static $resolved = false, $user = null;
    if ($resolved) {
        return $user;
    }
    $resolved = true;
    $token = $_COOKIE[GT_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{40,100}$/', $token)) {
        return null;
    }
    $hash = hash('sha256', $token);
    $row = q_one(
        'SELECT u.id, u.email, u.email_confirmed_at, s.last_seen_at FROM sessions s JOIN users u ON u.id = s.user_id
          WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP()',
        [$hash]
    );
    if (!$row) {
        clear_session_cookie();
        return null;
    }
    // renova a validade no máximo uma vez por hora (sessão "deslizante")
    if (strtotime($row['last_seen_at'] . ' UTC') < time() - 3600) {
        $days = max(1, (int)gt_cfg('SESSION_DAYS'));
        q('UPDATE sessions SET last_seen_at = UTC_TIMESTAMP(), expires_at = UTC_TIMESTAMP() + INTERVAL ' . $days . ' DAY WHERE token_hash = ?', [$hash]);
        set_session_cookie($token);
    }
    $user = ['id' => $row['id'], 'email' => $row['email'], 'email_confirmed_at' => $row['email_confirmed_at']];
    return $user;
}

function require_user(): array
{
    $u = current_user();
    if (!$u) {
        throw new ApiError('Sua sessão expirou. Entre de novo.', 401, 'sem_sessao');
    }
    return $u;
}

function uid(): string
{
    return require_user()['id'];
}

function set_session_cookie(string $token): void
{
    $days = max(1, (int)gt_cfg('SESSION_DAYS'));
    setcookie(GT_COOKIE, $token, [
        'expires' => time() + $days * 86400,
        'path' => '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clear_session_cookie(): void
{
    if (headers_sent()) {
        return;
    }
    setcookie(GT_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
}

function start_session(string $userId): void
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $days = max(1, (int)gt_cfg('SESSION_DAYS'));
    q(
        'INSERT INTO sessions (token_hash, user_id, expires_at, ip, user_agent)
         VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ' . $days . ' DAY, ?, ?)',
        [hash('sha256', $token), $userId, client_ip(), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]
    );
    q('UPDATE users SET last_sign_in_at = UTC_TIMESTAMP() WHERE id = ?', [$userId]);
    // limpeza ocasional
    if (random_int(1, 50) === 1) {
        q('DELETE FROM sessions WHERE expires_at < UTC_TIMESTAMP()');
        q('DELETE FROM login_attempts WHERE created_at < UTC_TIMESTAMP() - INTERVAL 2 DAY');
    }
    set_session_cookie($token);
}

function session_payload(?array $user): ?array
{
    if (!$user) {
        return null;
    }
    return ['user' => ['id' => $user['id'], 'email' => $user['email'], 'email_confirmed' => !empty($user['email_confirmed_at'])]];
}

/* ------------------------------------------------------------------ permissões */

function is_app_admin(?string $userId = null): bool
{
    $userId = $userId ?? (current_user()['id'] ?? null);
    if (!$userId) {
        return false;
    }
    return (bool)q_val('SELECT 1 FROM app_admins WHERE user_id = ?', [$userId]);
}

function require_admin(): string
{
    $me = uid();
    if (!is_app_admin($me)) {
        throw new ApiError('Acesso restrito aos administradores.', 403, 'proibido');
    }
    return $me;
}

function is_approved(string $userId): bool
{
    return (bool)q_val('SELECT approved FROM profiles WHERE id = ?', [$userId]) || is_app_admin($userId);
}

function require_approved(): string
{
    $me = uid();
    if (!is_approved($me)) {
        throw new ApiError('Sua conta ainda aguarda liberação de um administrador.', 403, 'conta_pendente');
    }
    return $me;
}

function is_band_member(string $bandId, string $userId): bool
{
    return (bool)q_val('SELECT 1 FROM band_members WHERE band_id = ? AND user_id = ?', [$bandId, $userId]);
}

function is_band_owner(string $bandId, string $userId): bool
{
    return (bool)q_val("SELECT 1 FROM band_members WHERE band_id = ? AND user_id = ? AND role = 'owner'", [$bandId, $userId]);
}

/* ------------------------------------------------------------------ rotas de auth */

function auth_login(): void
{
    $p = body_json();
    $email = normalize_login(str_param($p, 'email'));
    $password = (string)($p['password'] ?? '');
    $ip = client_ip();

    $failsIp = (int)q_val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND ok = 0 AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE', [$ip]);
    $failsEmail = (int)q_val('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND ok = 0 AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE', [$email]);
    if ($failsIp >= GT_LOGIN_MAX_FAILS_IP || $failsEmail >= GT_LOGIN_MAX_FAILS_EMAIL) {
        throw new ApiError('Muitas tentativas de login. Espere 15 minutos e tente de novo.', 429, 'muitas_tentativas');
    }

    $user = $email === '' ? null : q_one('SELECT id, email, password_hash, email_confirmed_at FROM users WHERE email = ?', [$email]);
    $valid = $user && $password !== '' && password_verify($password, $user['password_hash']);
    q('INSERT INTO login_attempts (ip, email, ok) VALUES (?, ?, ?)', [$ip, substr($email, 0, 255), $valid ? 1 : 0]);
    if (!$valid) {
        throw new ApiError('Usuário/e-mail ou senha incorretos.', 400, 'credenciais_invalidas');
    }
    // hash antigo ($2a$) → regrava no formato atual do PHP
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    }
    start_session($user['id']);
    ok(['session' => session_payload($user), 'user' => ['id' => $user['id'], 'email' => $user['email']]]);
}

function auth_signup(): void
{
    $p = body_json();
    $email = strtolower(str_param($p, 'email'));
    $password = (string)($p['password'] ?? '');
    $name = mb_substr(str_param($p, 'display_name'), 0, 120);

    if (!preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email) || strlen($email) > 255) {
        throw new ApiError('E-mail inválido.', 400, 'valor_invalido');
    }
    if (!is_real_mailbox($email)) {
        throw new ApiError('Use o seu e-mail pessoal para criar a conta.', 400, 'valor_invalido');
    }
    if (mb_strlen($password) < GT_MIN_PASSWORD_SELF) {
        throw new ApiError('A senha precisa ter pelo menos ' . GT_MIN_PASSWORD_SELF . ' caracteres.', 400, 'senha_curta');
    }
    $ip = client_ip();
    $recent = (int)q_val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND email LIKE ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR', [$ip, 'signup:%']);
    if ($recent >= 10) {
        throw new ApiError('Muitos cadastros a partir deste endereço. Tente mais tarde.', 429, 'muitas_tentativas');
    }
    q('INSERT INTO login_attempts (ip, email, ok) VALUES (?, ?, 1)', [$ip, substr('signup:' . $email, 0, 255)]);

    if (q_val('SELECT 1 FROM users WHERE email = ?', [$email])) {
        throw new ApiError('Já existe uma conta com esse e-mail.', 400, 'ja_existe');
    }
    if ($name === '') {
        $name = explode('@', $email)[0];
    }
    $id = uuid4();
    in_transaction(function () use ($id, $email, $password, $name) {
        // e-mail ainda não confirmado; a conta nasce pendente. Libera quando a pessoa confirma o
        // e-mail pelo link enviado, ou quando um administrador libera.
        q('INSERT INTO users (id, email, password_hash, email_confirmed_at) VALUES (?, ?, ?, NULL)',
            [$id, $email, password_hash($password, PASSWORD_DEFAULT)]);
        q('INSERT INTO profiles (id, display_name, approved) VALUES (?, ?, 0)', [$id, $name]);
    });
    start_session($id);
    $user = ['id' => $id, 'email' => $email, 'email_confirmed_at' => null];
    send_email_confirmation($id, $email, $name);
    notify_admins_new_signup($name, $email);
    ok(['session' => session_payload($user), 'user' => $user]);
}

/** Gera o link de confirmação e manda por e-mail. */
function send_email_confirmation(string $userId, string $email, string $name): bool
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    q('INSERT INTO email_verifications (token_hash, user_id, email, expires_at) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL 48 HOUR)',
        [hash('sha256', $token), $userId, $email]);
    return email_confirm_address($email, $name, $token);
}

/** Pode se liberar sozinho confirmando o e-mail? Só quem nunca confirmou (não vale para conta bloqueada). */
function can_self_confirm(string $userId): bool
{
    return (bool)q_val('SELECT 1 FROM users u JOIN profiles p ON p.id = u.id
                         WHERE u.id = ? AND u.email_confirmed_at IS NULL AND p.approved = 0', [$userId]);
}

/** Reenviar o e-mail de confirmação (tela "aguardando liberação"). */
function auth_resend_confirmation(): void
{
    $me = require_user();
    if (!can_self_confirm($me['id'])) {
        throw new ApiError('Esta conta não precisa (ou não pode) ser confirmada por e-mail. Aguarde um administrador.', 400, 'nao_aplicavel');
    }
    $recent = (int)q_val('SELECT COUNT(*) FROM email_verifications WHERE user_id = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR', [$me['id']]);
    if ($recent >= 3) {
        throw new ApiError('Você já pediu vários e-mails na última hora. Confira a caixa de entrada e o spam, ou tente mais tarde.', 429, 'muitas_tentativas');
    }
    $name = (string)q_val('SELECT display_name FROM profiles WHERE id = ?', [$me['id']]);
    if (!send_email_confirmation($me['id'], $me['email'], $name ?: explode('@', $me['email'])[0])) {
        throw new ApiError('Não consegui enviar o e-mail agora. Tente de novo em alguns minutos.', 503, 'email_falhou');
    }
    ok(['sent' => true, 'email' => $me['email']]);
}

/** Link do e-mail de confirmação: confirma o endereço e libera a conta (não precisa estar logado). */
function auth_confirm_email(): void
{
    $p = body_json();
    $token = (string)($p['token'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{40,60}$/', $token)) {
        throw new ApiError('Link de confirmação inválido.', 400, 'link_invalido');
    }
    $hash = hash('sha256', $token);
    $row = q_one('SELECT v.user_id, v.email, v.used_at, v.expires_at > UTC_TIMESTAMP() AS valid, u.email AS current_email
                    FROM email_verifications v JOIN users u ON u.id = v.user_id WHERE v.token_hash = ?', [$hash]);
    if (!$row || $row['email'] !== $row['current_email']) {
        throw new ApiError('Link de confirmação inválido.', 400, 'link_invalido');
    }
    if ($row['used_at'] !== null || !can_self_confirm($row['user_id'])) {
        // já confirmado antes (clicou duas vezes) ou conta liberada/bloqueada pelo admin
        $approved = (bool)q_val('SELECT approved FROM profiles WHERE id = ?', [$row['user_id']]);
        if ($approved) {
            ok(['confirmed' => true, 'approved' => true, 'already' => true]);
            return;
        }
        throw new ApiError('Este link não pode mais ser usado. Fale com um administrador do GigTrack.', 400, 'link_invalido');
    }
    if (!(int)$row['valid']) {
        throw new ApiError('Este link expirou. Entre na sua conta e peça um novo e-mail de confirmação.', 400, 'link_expirado');
    }
    in_transaction(function () use ($row) {
        q('UPDATE users SET email_confirmed_at = UTC_TIMESTAMP() WHERE id = ?', [$row['user_id']]);
        q('UPDATE profiles SET approved = 1, approved_at = UTC_TIMESTAMP(), approved_by = NULL WHERE id = ?', [$row['user_id']]);
        q('UPDATE email_verifications SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL', [$row['user_id']]);
    });
    ok(['confirmed' => true, 'approved' => true]);
}

/**
 * "Esqueci minha senha": manda um link por e-mail. A resposta é sempre a mesma, exista a conta
 * ou não (para ninguém descobrir quais e-mails estão cadastrados).
 */
function auth_forgot_password(): void
{
    $p = body_json();
    $email = normalize_login(str_param($p, 'email'));
    $ip = client_ip();
    $generic = ['sent' => true];
    if ($email === '') {
        throw new ApiError('Informe o seu e-mail.', 400, 'valor_invalido');
    }
    if (!is_real_mailbox($email)) {
        throw new ApiError('Contas que entram só com nome de usuário não recebem e-mail. Peça a um administrador para redefinir a sua senha.', 400, 'sem_email');
    }
    $recentIp = (int)q_val("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND email LIKE 'reset:%' AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR", [$ip]);
    $recentEmail = (int)q_val('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR', ['reset:' . $email]);
    q('INSERT INTO login_attempts (ip, email, ok) VALUES (?, ?, 1)', [$ip, substr('reset:' . $email, 0, 255)]);
    if ($recentIp >= 10 || $recentEmail >= 3) {
        ok($generic);  // sem dizer nada: só não manda mais e-mails por um tempo
        return;
    }
    $user = q_one("SELECT u.id, u.email, COALESCE(p.display_name, '') AS name FROM users u LEFT JOIN profiles p ON p.id = u.id WHERE u.email = ?", [$email]);
    if ($user) {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        q('INSERT INTO password_resets (token_hash, user_id, expires_at, ip) VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL 1 HOUR, ?)',
            [hash('sha256', $token), $user['id'], $ip]);
        email_password_reset($user['email'], $user['name'] ?: explode('@', $user['email'])[0], $token);
    }
    ok($generic);
}

/** Troca a senha a partir do link do e-mail. Encerra todas as sessões da pessoa. */
function auth_reset_password(): void
{
    $p = body_json();
    $token = (string)($p['token'] ?? '');
    $password = (string)($p['password'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{40,60}$/', $token)) {
        throw new ApiError('Link inválido. Peça um novo em "Esqueci minha senha".', 400, 'link_invalido');
    }
    if (mb_strlen($password) < GT_MIN_PASSWORD_SELF) {
        throw new ApiError('A senha precisa ter pelo menos ' . GT_MIN_PASSWORD_SELF . ' caracteres.', 400, 'senha_curta');
    }
    $hash = hash('sha256', $token);
    $row = q_one('SELECT user_id FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()', [$hash]);
    if (!$row) {
        throw new ApiError('Este link expirou ou já foi usado. Peça um novo em "Esqueci minha senha".', 400, 'link_invalido');
    }
    in_transaction(function () use ($row, $hash, $password) {
        q('UPDATE users SET password_hash = ?, email_confirmed_at = COALESCE(email_confirmed_at, UTC_TIMESTAMP()) WHERE id = ?',
            [password_hash($password, PASSWORD_DEFAULT), $row['user_id']]);
        q('UPDATE profiles SET must_change_password = 0 WHERE id = ?', [$row['user_id']]);
        q('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL', [$row['user_id']]);
        q('DELETE FROM sessions WHERE user_id = ?', [$row['user_id']]);
    });
    clear_session_cookie();
    ok(['reset' => true]);
}

function auth_logout(): void
{
    $token = $_COOKIE[GT_COOKIE] ?? '';
    if (is_string($token) && $token !== '') {
        q('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
    }
    clear_session_cookie();
    ok(null);
}

function auth_session(): void
{
    $u = current_user();
    ok(['session' => session_payload($u)]);
}

function auth_update_password(): void
{
    $me = require_user();
    $p = body_json();
    $password = (string)($p['password'] ?? '');
    if (mb_strlen($password) < GT_MIN_PASSWORD_SELF) {
        throw new ApiError('A senha precisa ter pelo menos ' . GT_MIN_PASSWORD_SELF . ' caracteres.', 400, 'senha_curta');
    }
    $hash = (string)q_val('SELECT password_hash FROM users WHERE id = ?', [$me['id']]);
    if (password_verify($password, $hash)) {
        throw new ApiError('A nova senha precisa ser diferente da atual.', 400, 'senha_igual');
    }
    q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $me['id']]);
    q('UPDATE profiles SET must_change_password = 0 WHERE id = ?', [$me['id']]);
    // encerra as outras sessões da pessoa (a atual continua)
    $current = hash('sha256', (string)($_COOKIE[GT_COOKIE] ?? ''));
    q('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?', [$me['id'], $current]);
    ok(['user' => $me]);
}

/** Cria um usuário (usado pelo admin e pelo comando bin/gigtrack.php). Devolve o id. */
function create_user_account(string $login, string $name, string $password, bool $admin, ?string $createdBy, bool $mustChange = true): string
{
    $login = strtolower(trim($login));
    if ($login === '') {
        throw new ApiError('Informe o e-mail ou o nome de usuário.');
    }
    if (strpos($login, '@') !== false) {
        if (!preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $login)) {
            throw new ApiError('E-mail inválido.');
        }
        $email = $login;
    } else {
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,30}$/', $login)) {
            throw new ApiError('Nome de usuário inválido: use de 3 a 31 letras sem acento, números, ponto, hífen ou sublinhado.');
        }
        $email = $login . '@' . gt_cfg('LOGIN_DOMAIN');
    }
    if (mb_strlen($password) < GT_MIN_PASSWORD_ADMIN) {
        throw new ApiError('A senha precisa ter pelo menos ' . GT_MIN_PASSWORD_ADMIN . ' caracteres.');
    }
    if (q_val('SELECT 1 FROM users WHERE email = ?', [$email])) {
        throw new ApiError('Já existe uma conta com esse e-mail ou usuário.');
    }
    $name = mb_substr(trim($name), 0, 120);
    if ($name === '') {
        $name = explode('@', $email)[0];
    }
    $id = uuid4();
    in_transaction(function () use ($id, $email, $password, $name, $admin, $createdBy, $mustChange) {
        q('INSERT INTO users (id, email, password_hash, email_confirmed_at) VALUES (?, ?, ?, UTC_TIMESTAMP())',
            [$id, $email, password_hash($password, PASSWORD_DEFAULT)]);
        q('INSERT INTO profiles (id, display_name, approved, approved_at, approved_by, must_change_password)
           VALUES (?, ?, 1, UTC_TIMESTAMP(), ?, ?)', [$id, $name, $createdBy, $mustChange ? 1 : 0]);
        if ($admin) {
            q('INSERT INTO app_admins (user_id, created_by) VALUES (?, ?)', [$id, $createdBy]);
        }
    });
    return $id;
}
