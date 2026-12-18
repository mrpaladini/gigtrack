<?php
/**
 * GigTrack — base da API: configuração, conexão MySQL, respostas JSON e utilitários.
 */
declare(strict_types=1);

const GT_VERSION = '2.4.0';

final class ApiError extends Exception
{
    public int $status;
    public string $errCode;

    public function __construct(string $message, int $status = 400, string $code = 'erro')
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errCode = $code;
    }
}

/**
 * Configuração. Ordem de leitura:
 *  1) variáveis de ambiente GIGTRACK_* (containers de homologação);
 *  2) arquivo PHP indicado em GIGTRACK_CONFIG_FILE;
 *  3) gigtrack-config.php UM NÍVEL ACIMA da pasta do site (Hostinger: fora da public_html);
 *  4) api/config.local.php (só para desenvolvimento; fora do Git).
 * Além disso, se existir gigtrack-email.php ao lado do gigtrack-config.php, as chaves dele
 * (MAIL_*) são somadas — assim a senha do e-mail fica num arquivo separado.
 */
function gt_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $root = dirname(__DIR__, 2);
    $defaults = [
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3306',
        'DB_NAME' => 'gigtrack',
        'DB_USER' => 'gigtrack',
        'DB_PASS' => '',
        'APP_SECRET' => '',
        'APP_ENV' => 'producao',
        'STORAGE_DIR' => dirname($root) . '/gigtrack-arquivos',
        'LOGIN_DOMAIN' => 'gigtrack.com.br',
        'SESSION_DAYS' => '30',
        // e-mail (SMTP da Hostinger)
        'APP_URL' => 'https://gigtrack.com.br',
        'MAIL_HOST' => 'smtp.hostinger.com',
        'MAIL_PORT' => '465',
        'MAIL_SECURE' => 'ssl',
        'MAIL_USER' => 'naoresponda@gigtrack.com.br',
        'MAIL_PASS' => '',
        'MAIL_FROM' => 'naoresponda@gigtrack.com.br',
        'MAIL_FROM_NAME' => 'GigTrack',
        'ADMIN_NOTIFY_EMAIL' => '',
    ];
    $file = [];
    $candidates = array_filter([
        getenv('GIGTRACK_CONFIG_FILE') ?: null,
        dirname($root) . '/gigtrack-config.php',
        __DIR__ . '/../config.local.php',
    ]);
    foreach ($candidates as $path) {
        if (is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                $file = $loaded;
            }
            $extra = dirname($path) . '/gigtrack-email.php';
            if (is_file($extra)) {
                $loadedMail = require $extra;
                if (is_array($loadedMail)) {
                    $file = array_merge($file, $loadedMail);
                }
            }
            break;
        }
    }
    $cfg = [];
    foreach ($defaults as $key => $def) {
        $env = getenv('GIGTRACK_' . $key);
        $cfg[$key] = ($env !== false && $env !== '') ? $env : (string)($file[$key] ?? $def);
    }
    return $cfg;
}

function gt_cfg(string $key): string
{
    return gt_config()[$key] ?? '';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', gt_cfg('DB_HOST'), gt_cfg('DB_PORT'), gt_cfg('DB_NAME'));
    try {
        $pdo = new PDO($dsn, gt_cfg('DB_USER'), gt_cfg('DB_PASS'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    } catch (PDOException $e) {
        error_log('GigTrack: falha ao conectar no MySQL: ' . $e->getMessage());
        throw new ApiError('O banco de dados está indisponível no momento. Tente de novo em instantes.', 503, 'db_indisponivel');
    }
    // Tudo em UTC; modo estrito para não truncar dados em silêncio
    $pdo->exec("SET time_zone = '+00:00', SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
    return $pdo;
}

/** Executa uma consulta preparada e devolve o statement. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function q_one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function q_val(string $sql, array $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
}

function is_uuid($v): bool
{
    return is_string($v) && (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

/** "2026-12-17 14:00:00" (UTC no banco) → "2026-12-17T14:00:00Z" */
function to_iso(?string $v): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    return str_replace(' ', 'T', substr($v, 0, 19)) . 'Z';
}

/** ISO 8601 vindo do navegador → DATETIME em UTC. */
function from_iso($v): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    try {
        $d = new DateTimeImmutable((string)$v);
    } catch (Exception $e) {
        throw new ApiError('Data/hora inválida.', 400, 'valor_invalido');
    }
    return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function json_out(int $status, $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function ok($data = null): void
{
    json_out(200, ['data' => $data, 'error' => null]);
}

function body_json(): array
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }
    $raw = file_get_contents('php://input') ?: '';
    if ($raw === '') {
        return $body = [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new ApiError('Requisição inválida.', 400, 'json_invalido');
    }
    return $body = $decoded;
}

function str_param(array $p, string $key, string $default = ''): string
{
    $v = $p[$key] ?? $default;
    if ($v === null) {
        return $default;
    }
    if (!is_scalar($v)) {
        throw new ApiError('Parâmetro inválido: ' . $key, 400, 'valor_invalido');
    }
    return trim((string)$v);
}

function bool_param(array $p, string $key, bool $default = false): bool
{
    if (!array_key_exists($key, $p)) {
        return $default;
    }
    return filter_var($p[$key], FILTER_VALIDATE_BOOLEAN);
}

function uuid_param(array $p, string $key): string
{
    $v = $p[$key] ?? '';
    if (!is_uuid($v)) {
        throw new ApiError('Identificador inválido.', 400, 'valor_invalido');
    }
    return strtolower($v);
}

/** Login sem "@" vira usuario@gigtrack.com.br (mesmo formato do app). */
function normalize_login(string $login): string
{
    $login = strtolower(trim($login));
    if ($login !== '' && strpos($login, '@') === false) {
        $login .= '@' . gt_cfg('LOGIN_DOMAIN');
    }
    return $login;
}

function in_transaction(callable $fn)
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
