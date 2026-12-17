<?php
/**
 * GigTrack — comandos de manutenção (linha de comando).
 *
 *   php bin/gigtrack.php status                     mostra conexão e migrações
 *   php bin/gigtrack.php migrar                     aplica as migrações pendentes de database/migrations
 *   php bin/gigtrack.php criar-admin <login> [senha] [nome]
 *        cria um administrador (ex.: gigadmin). Sem senha, pergunta. A troca no 1º acesso é obrigatória.
 *   php bin/gigtrack.php testar-email <destino>
 *        envia um e-mail de teste com a configuração MAIL_* (na homologação ele aparece no Mailpit).
 *   php bin/gigtrack.php senha <login> [senha]
 *        redefine a senha de alguém (troca obrigatória no próximo acesso) e encerra as sessões.
 *
 * No container de homologação:  docker compose exec app php bin/gigtrack.php status
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require __DIR__ . '/../api/lib/base.php';
require __DIR__ . '/../api/lib/auth.php';
require __DIR__ . '/../api/lib/email.php';

function out(string $msg): void
{
    fwrite(STDOUT, $msg . PHP_EOL);
}

function fail(string $msg): void
{
    fwrite(STDERR, 'ERRO: ' . $msg . PHP_EOL);
    exit(1);
}

function migrations_dir(): string
{
    return dirname(__DIR__) . '/database/migrations';
}

function ensure_migrations_table(): void
{
    db()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(150) NOT NULL PRIMARY KEY,
        applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

/** Divide um arquivo .sql em comandos (ignora comentários "--"; ";" no fim da linha encerra o comando). */
function split_sql(string $sql): array
{
    $stmts = [];
    $cur = '';
    foreach (preg_split('/\R/', $sql) as $line) {
        $trim = trim($line);
        if ($trim === '' || strpos($trim, '--') === 0) {
            continue;
        }
        $cur .= $line . "\n";
        if (substr($trim, -1) === ';') {
            $stmts[] = trim($cur);
            $cur = '';
        }
    }
    if (trim($cur) !== '') {
        $stmts[] = trim($cur);
    }
    return $stmts;
}

function cmd_migrar(): void
{
    ensure_migrations_table();
    $done = array_flip(q('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
    $files = glob(migrations_dir() . '/*.sql') ?: [];
    sort($files);
    $applied = 0;
    foreach ($files as $file) {
        $version = basename($file, '.sql');
        if (isset($done[$version])) {
            continue;
        }
        out("→ aplicando $version");
        foreach (split_sql((string)file_get_contents($file)) as $stmt) {
            db()->exec($stmt);  // DDL no MySQL faz commit implícito: cada arquivo deve ser idempotente
        }
        q('INSERT INTO schema_migrations (version) VALUES (?)', [$version]);
        $applied++;
    }
    out($applied ? "$applied migração(ões) aplicada(s)." : 'Banco já está atualizado.');
}

function cmd_status(): void
{
    $c = gt_config();
    out('GigTrack ' . GT_VERSION . ' · ambiente: ' . $c['APP_ENV']);
    out("MySQL: {$c['DB_USER']}@{$c['DB_HOST']}:{$c['DB_PORT']}/{$c['DB_NAME']}");
    out('Servidor: ' . q_val('SELECT VERSION()'));
    out('Arquivos: ' . $c['STORAGE_DIR'] . (is_dir($c['STORAGE_DIR']) ? '' : ' (ainda não existe)'));
    out('APP_SECRET: ' . (strlen($c['APP_SECRET']) >= 32 ? 'ok' : 'FALTANDO (mínimo 32 caracteres)'));
    ensure_migrations_table();
    $done = q('SELECT version, applied_at FROM schema_migrations ORDER BY version')->fetchAll();
    foreach ($done as $m) {
        out("  ✓ {$m['version']} ({$m['applied_at']} UTC)");
    }
    $files = glob(migrations_dir() . '/*.sql') ?: [];
    $pend = array_diff(array_map(fn($f) => basename($f, '.sql'), $files), array_column($done, 'version'));
    foreach ($pend as $p) {
        out("  … $p (pendente)");
    }
    if (in_array('users', q('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true)) {
        out('Usuários: ' . q_val('SELECT COUNT(*) FROM users') . ' · admins: ' . q_val('SELECT COUNT(*) FROM app_admins') .
            ' · bandas: ' . q_val('SELECT COUNT(*) FROM bands') . ' · músicas: ' . q_val('SELECT COUNT(*) FROM songs'));
    }
}

function cmd_criar_admin(array $args): void
{
    $login = $args[0] ?? '';
    if ($login === '') {
        fail('uso: php bin/gigtrack.php criar-admin <login> [senha] [nome]');
    }
    $password = $args[1] ?? '';
    if ($password === '') {
        fwrite(STDOUT, 'Senha inicial (mín. 8 caracteres): ');
        if (DIRECTORY_SEPARATOR === '/') {
            @shell_exec('stty -echo');
        }
        $password = trim((string)fgets(STDIN));
        if (DIRECTORY_SEPARATOR === '/') {
            @shell_exec('stty echo');
        }
        out('');
    }
    $email = normalize_login($login);
    if ($id = q_val('SELECT id FROM users WHERE email = ?', [$email])) {
        q('INSERT IGNORE INTO app_admins (user_id) VALUES (?)', [$id]);
        q('UPDATE profiles SET approved = 1, approved_at = COALESCE(approved_at, UTC_TIMESTAMP()) WHERE id = ?', [$id]);
        out("$email já existia: agora é administrador (senha não alterada).");
        return;
    }
    $id = create_user_account($login, $args[2] ?? $login, $password, true, null, true);
    out("Administrador criado: $email ($id). Troca de senha obrigatória no primeiro acesso.");
}

function ask_secret(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    if (DIRECTORY_SEPARATOR === '/') {
        @shell_exec('stty -echo');
    }
    $v = trim((string)fgets(STDIN));
    if (DIRECTORY_SEPARATOR === '/') {
        @shell_exec('stty echo');
    }
    out('');
    return $v;
}

function cmd_senha(array $args): void
{
    $login = $args[0] ?? '';
    if ($login === '') {
        fail('uso: php bin/gigtrack.php senha <login> [senha]');
    }
    $email = normalize_login($login);
    $id = q_val('SELECT id FROM users WHERE email = ?', [$email]);
    if (!$id) {
        fail("usuário não encontrado: $email");
    }
    $pw = $args[1] ?? '';
    if ($pw === '') {
        $pw = ask_secret('Nova senha temporária (mín. 8 caracteres): ');
    }
    if (mb_strlen($pw) < GT_MIN_PASSWORD_ADMIN) {
        fail('a senha precisa ter pelo menos ' . GT_MIN_PASSWORD_ADMIN . ' caracteres');
    }
    q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
    q('UPDATE profiles SET must_change_password = 1 WHERE id = ?', [$id]);
    q('DELETE FROM sessions WHERE user_id = ?', [$id]);
    out("Senha de $email redefinida. Troca obrigatória no próximo acesso.");
}

$argv = $_SERVER['argv'];
$cmd = $argv[1] ?? 'status';
try {
    switch ($cmd) {
        case 'migrar':
            cmd_migrar();
            break;
        case 'status':
            cmd_status();
            break;
        case 'criar-admin':
            cmd_criar_admin(array_slice($argv, 2));
            break;
        case 'senha':
            cmd_senha(array_slice($argv, 2));
            break;
        case 'testar-email':
            $to = $argv[2] ?? '';
            [$t, $h] = email_layout('E-mail de teste', ['Enviado pelo comando bin/gigtrack.php testar-email.'], ['Abrir o GigTrack', app_url('/')]);
            if (!send_email($to, 'GigTrack: e-mail de teste', $t, $h, 'teste')) {
                fail('não enviou: ' . q_val('SELECT error FROM email_log ORDER BY id DESC LIMIT 1'));
            }
            out("E-mail de teste enviado para $to.");
            break;
        default:
            fail("comando desconhecido: $cmd (use status, migrar, criar-admin, senha ou testar-email)");
    }
} catch (ApiError $e) {
    fail($e->getMessage());
} catch (Throwable $e) {
    fail($e->getMessage());
}
