<?php
/**
 * GigTrack — comandos de manutenção (linha de comando).
 *
 *   php bin/gigtrack.php status                     mostra conexão e migrações
 *   php bin/gigtrack.php migrar                     aplica as migrações pendentes de database/migrations
 *   php bin/gigtrack.php criar-admin <login> [senha] [nome]
 *        cria um administrador (ex.: gigadmin). Sem senha, pergunta. A troca no 1º acesso é obrigatória.
 *   php bin/gigtrack.php senha <login> [senha]
 *        redefine a senha de alguém (troca obrigatória no próximo acesso) e encerra as sessões.
 *   php bin/gigtrack.php importar-supabase <dump.json> [--substituir]
 *        importa o export do Supabase (usuários com as senhas atuais, bandas, músicas, shows...).
 *        Com --substituir, APAGA antes todos os dados do GigTrack neste banco.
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

/** ISO 8601 com fuso → DATETIME UTC (ou null). */
function iso_utc($v): ?string
{
    return ($v === null || $v === '') ? null : from_iso($v);
}

const GT_APP_TABLES = ['show_songs', 'shows', 'songs', 'band_invites', 'band_members', 'bands', 'app_admins', 'profiles', 'sessions', 'login_attempts', 'users'];

function cmd_importar_supabase(array $args): void
{
    $file = $args[0] ?? '';
    $replace = in_array('--substituir', $args, true);
    if ($file === '' || !is_file($file)) {
        fail('uso: php bin/gigtrack.php importar-supabase <dump.json> [--substituir]');
    }
    $d = json_decode((string)file_get_contents($file), true);
    if (!is_array($d) || !isset($d['users'], $d['songs'])) {
        fail('arquivo não parece um export do Supabase do GigTrack');
    }
    $existing = (int)q_val('SELECT COUNT(*) FROM users');
    if ($existing > 0 && !$replace) {
        fail("o banco já tem $existing usuário(s). Use --substituir para apagar tudo e importar (cuidado: não use em produção com dados novos).");
    }
    $L = fn($k) => is_array($d[$k] ?? null) ? $d[$k] : [];
    $s = fn($v) => $v === null ? '' : (string)$v;

    $pdo = db();
    if ($replace) {
        out('Apagando os dados atuais...');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (GT_APP_TABLES as $t) {
            $pdo->exec("DELETE FROM `$t`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
    $pdo->beginTransaction();
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');  // songs.copied_from aponta para a própria tabela
        foreach ($L('users') as $u) {
            q('INSERT INTO users (id, email, password_hash, email_confirmed_at, last_sign_in_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?)',
                [$u['id'], strtolower($u['email']), $u['password_hash'] ?: password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
                    iso_utc($u['email_confirmed_at']), iso_utc($u['last_sign_in_at']), iso_utc($u['created_at']) ?? now_utc(), iso_utc($u['updated_at']) ?? now_utc()]);
        }
        foreach ($L('profiles') as $p) {
            q('INSERT INTO profiles (id, display_name, must_change_password, approved, approved_at, approved_by, created_at) VALUES (?,?,?,?,?,?,?)',
                [$p['id'], $s($p['display_name']), !empty($p['must_change_password']) ? 1 : 0, !empty($p['approved']) ? 1 : 0,
                    iso_utc($p['approved_at'] ?? null), $p['approved_by'] ?? null, iso_utc($p['created_at']) ?? now_utc()]);
        }
        foreach ($L('app_admins') as $a) {
            q('INSERT INTO app_admins (user_id, created_at, created_by) VALUES (?,?,?)', [$a['user_id'], iso_utc($a['created_at']) ?? now_utc(), $a['created_by'] ?? null]);
        }
        foreach ($L('bands') as $b) {
            q('INSERT INTO bands (id, name, logo_path, created_by, created_at) VALUES (?,?,?,?,?)',
                [$b['id'], $s($b['name']), $b['logo_path'] ?? null, $b['created_by'] ?? null, iso_utc($b['created_at']) ?? now_utc()]);
        }
        foreach ($L('band_members') as $m) {
            q('INSERT INTO band_members (band_id, user_id, role, joined_at) VALUES (?,?,?,?)',
                [$m['band_id'], $m['user_id'], $m['role'] === 'owner' ? 'owner' : 'editor', iso_utc($m['joined_at']) ?? now_utc()]);
        }
        foreach ($L('band_invites') as $i) {
            q('INSERT INTO band_invites (id, band_id, code, created_by, created_at) VALUES (?,?,?,?,?)',
                [$i['id'], $i['band_id'], $i['code'], $i['created_by'] ?? null, iso_utc($i['created_at']) ?? now_utc()]);
        }
        foreach ($L('songs') as $g) {
            q('INSERT INTO songs (id, band_id, name, artist, song_key, duration_sec, youtube_url, spotify_url, sheet_path, sheet_name, comment,
                                  chord_sheet, chord_key, chord_source_url, chord_updated_at, is_public, created_by, copied_from, created_at, updated_at)
               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$g['id'], $g['band_id'], $s($g['name']), $s($g['artist'] ?? ''), $s($g['song_key'] ?? ''), (int)($g['duration_sec'] ?? 0),
                    $s($g['youtube_url'] ?? ''), $s($g['spotify_url'] ?? ''), $g['sheet_path'] ?? null, $g['sheet_name'] ?? null, $g['comment'] ?? null,
                    $g['chord_sheet'] ?? null, $g['chord_key'] ?? null, $g['chord_source_url'] ?? null, iso_utc($g['chord_updated_at'] ?? null),
                    !empty($g['is_public']) ? 1 : 0, $g['created_by'] ?? null, $g['copied_from'] ?? null,
                    iso_utc($g['created_at']) ?? now_utc(), iso_utc($g['updated_at']) ?? now_utc()]);
        }
        foreach ($L('shows') as $w) {
            q('INSERT INTO shows (id, band_id, name, venue, show_date, notes, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)',
                [$w['id'], $w['band_id'], $s($w['name']), $s($w['venue'] ?? ''), $w['show_date'] ?: null, $w['notes'] ?? null,
                    iso_utc($w['created_at']) ?? now_utc(), iso_utc($w['updated_at']) ?? now_utc()]);
        }
        foreach ($L('show_songs') as $x) {
            q('INSERT INTO show_songs (id, show_id, song_id, position) VALUES (?,?,?,?)', [$x['id'], $x['show_id'], $x['song_id'], (int)$x['position']]);
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        // confere se todas as referências existem (o que o FOREIGN_KEY_CHECKS=0 deixaria passar)
        $orphans = (int)q_val('SELECT (SELECT COUNT(*) FROM songs s LEFT JOIN songs o ON o.id = s.copied_from WHERE s.copied_from IS NOT NULL AND o.id IS NULL)
                                    + (SELECT COUNT(*) FROM songs s LEFT JOIN bands b ON b.id = s.band_id WHERE b.id IS NULL)
                                    + (SELECT COUNT(*) FROM show_songs x LEFT JOIN songs s ON s.id = x.song_id WHERE s.id IS NULL)
                                    + (SELECT COUNT(*) FROM show_songs x LEFT JOIN shows w ON w.id = x.show_id WHERE w.id IS NULL)');
        if ($orphans > 0) {
            throw new RuntimeException("$orphans referência(s) quebrada(s) no export; nada foi importado.");
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        fail('importação cancelada: ' . $e->getMessage());
    }
    $counts = [];
    foreach (['users', 'profiles', 'app_admins', 'bands', 'band_members', 'band_invites', 'songs', 'shows', 'show_songs'] as $t) {
        $want = count($L($t));
        $got = (int)q_val("SELECT COUNT(*) FROM `$t`");
        $counts[] = "$t $got/$want" . ($got === $want ? '' : ' (DIFERENTE!)');
    }
    out('Importado: ' . implode(' · ', $counts));
    $files = $L('files');
    if ($files) {
        $root = rtrim(gt_cfg('STORAGE_DIR'), '/');
        // arquivos baixados do Supabase ficam em <pasta do dump>/arquivos/<band_id>/...
        $srcRoot = dirname(realpath($file)) . '/arquivos';
        $copied = 0;
        foreach ($files as $f) {
            $rel = (string)$f['name'];
            if (!preg_match('#^[0-9a-f-]{36}/(logos|sheets)/[A-Za-z0-9][A-Za-z0-9._-]*$#', $rel)) {
                continue;
            }
            $src = $srcRoot . '/' . $rel;
            $dst = $root . '/' . $rel;
            if (!is_file($src) || is_file($dst)) {
                continue;
            }
            foreach ([dirname(dirname($dst)), dirname($dst)] as $dir) {
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                    if (function_exists('posix_getuid') && posix_getuid() === 0) {
                        @chown($dir, 'www-data');
                    }
                }
            }
            copy($src, $dst);
            @chmod($dst, 0644);
            if (function_exists('posix_getuid') && posix_getuid() === 0) {
                @chown($dst, 'www-data');
            }
            $copied++;
        }
        if ($copied) {
            out("$copied arquivo(s) copiado(s) para $root");
        }
        $missing = array_filter($files, fn($f) => !is_file($root . '/' . $f['name']));
        out(count($files) . ' arquivo(s) no Supabase; faltando em ' . $root . ': ' . count($missing));
        foreach ($missing as $f) {
            out('  - ' . $f['name']);
        }
    }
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
        case 'importar-supabase':
            cmd_importar_supabase(array_slice($argv, 2));
            break;
        default:
            fail("comando desconhecido: $cmd (use status, migrar, criar-admin, senha ou importar-supabase)");
    }
} catch (ApiError $e) {
    fail($e->getMessage());
} catch (Throwable $e) {
    fail($e->getMessage());
}
