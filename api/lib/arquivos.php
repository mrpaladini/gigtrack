<?php
/**
 * GigTrack — arquivos das bandas (logos e partituras/anexos). Substitui o Supabase Storage.
 *
 * Os arquivos ficam numa pasta FORA do site (STORAGE_DIR), organizados como
 * <band_id>/<logos|sheets>/<nome>. O navegador só consegue abri-los por um link assinado
 * (HMAC com APP_SECRET) que vale algumas horas — igual ao createSignedUrl do Supabase.
 */
declare(strict_types=1);

const GT_MAX_FILE = 10 * 1024 * 1024;
const GT_FILE_TYPES = [
    'pdf' => 'application/pdf',
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
    'txt' => 'text/plain; charset=utf-8',
    'doc' => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'odt' => 'application/vnd.oasis.opendocument.text',
    'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
    'gp' => 'application/octet-stream', 'gp5' => 'application/octet-stream', 'gpx' => 'application/octet-stream',
    'mscz' => 'application/octet-stream', 'musicxml' => 'application/octet-stream', 'mxl' => 'application/octet-stream',
];
const GT_INLINE_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'txt', 'mp3', 'm4a', 'wav', 'ogg'];

function storage_root(): string
{
    $dir = rtrim(gt_cfg('STORAGE_DIR'), '/\\');
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        error_log('GigTrack: não consegui criar a pasta de arquivos ' . $dir);
        throw new ApiError('A pasta de arquivos do servidor não está configurada.', 500, 'storage');
    }
    return $dir;
}

/** Valida o caminho "<uuid da banda>/<logos|sheets>/<nome>" e devolve [band_id, extensão]. */
function storage_parse_path($path): array
{
    if (!is_string($path) || !preg_match('#^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/(logos|sheets)/([A-Za-z0-9][A-Za-z0-9._-]{0,180})$#', $path, $m)) {
        throw new ApiError('Caminho de arquivo inválido.', 400, 'caminho_invalido');
    }
    if (strpos($m[3], '..') !== false) {
        throw new ApiError('Caminho de arquivo inválido.', 400, 'caminho_invalido');
    }
    $ext = strtolower(pathinfo($m[3], PATHINFO_EXTENSION));
    return [$m[1], $ext];
}

function storage_require_member(string $bandId, string $me): void
{
    if (!is_approved($me) || !is_band_member($bandId, $me)) {
        throw new ApiError('Você não participa dessa banda.', 403, 'proibido');
    }
}

function storage_upload(): void
{
    $me = uid();
    $path = (string)($_POST['path'] ?? '');
    [$bandId, $ext] = storage_parse_path($path);
    storage_require_member($bandId, $me);
    // qualquer tipo é aceito (como no Supabase); os desconhecidos são entregues só como download
    if (!preg_match('/^[a-z0-9]{1,10}$/', $ext)) {
        throw new ApiError('O arquivo precisa ter uma extensão (ex.: .pdf).', 400, 'tipo_invalido');
    }
    $f = $_FILES['file'] ?? null;
    if (!$f || !is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $code = is_array($f) ? (int)($f['error'] ?? 0) : 0;
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiError('Arquivo muito grande (máx. 10 MB).', 413, 'grande_demais');
        }
        throw new ApiError('O arquivo não chegou ao servidor.', 400, 'sem_arquivo');
    }
    if ($f['size'] > GT_MAX_FILE) {
        throw new ApiError('Arquivo muito grande (máx. 10 MB).', 413, 'grande_demais');
    }
    $dest = storage_root() . '/' . $path;
    if (file_exists($dest)) {
        throw new ApiError('Já existe um arquivo com esse nome.', 409, 'ja_existe');
    }
    $dir = dirname($dest);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new ApiError('Não consegui gravar o arquivo no servidor.', 500, 'storage');
    }
    if (!move_uploaded_file($f['tmp_name'], $dest)) {
        throw new ApiError('Não consegui gravar o arquivo no servidor.', 500, 'storage');
    }
    @chmod($dest, 0640);
    ok(['path' => $path]);
}

function storage_copy(): void
{
    $me = uid();
    $p = body_json();
    [$fromBand] = storage_parse_path($p['from'] ?? '');
    [$toBand, $ext] = storage_parse_path($p['to'] ?? '');
    storage_require_member($fromBand, $me);
    storage_require_member($toBand, $me);
    $root = storage_root();
    $src = $root . '/' . $p['from'];
    $dst = $root . '/' . $p['to'];
    if (!is_file($src)) {
        throw new ApiError('Arquivo de origem não encontrado.', 404, 'nao_encontrado');
    }
    if (file_exists($dst)) {
        throw new ApiError('Já existe um arquivo com esse nome.', 409, 'ja_existe');
    }
    if (!is_dir(dirname($dst))) {
        @mkdir(dirname($dst), 0750, true);
    }
    if (!@copy($src, $dst)) {
        throw new ApiError('Não consegui copiar o arquivo.', 500, 'storage');
    }
    ok(['path' => $p['to']]);
}

function storage_sign(string $path, int $expires): string
{
    $secret = gt_cfg('APP_SECRET');
    if (strlen($secret) < 32) {
        throw new ApiError('APP_SECRET não configurado no servidor.', 500, 'config');
    }
    return rtrim(strtr(base64_encode(hash_hmac('sha256', $path . '|' . $expires, $secret, true)), '+/', '-_'), '=');
}

function storage_signed_url(): void
{
    $me = uid();
    $p = body_json();
    $paths = $p['paths'] ?? [];
    $ttl = max(60, min(86400, (int)($p['expiresIn'] ?? 21600)));
    if (!is_array($paths) || count($paths) > 500) {
        throw new ApiError('Lista de arquivos inválida.', 400, 'valor_invalido');
    }
    $out = [];
    $memberCache = [];
    foreach ($paths as $path) {
        try {
            [$bandId] = storage_parse_path($path);
        } catch (ApiError $e) {
            $out[] = ['path' => $path, 'signedUrl' => null, 'error' => $e->getMessage()];
            continue;
        }
        if (!isset($memberCache[$bandId])) {
            $memberCache[$bandId] = is_approved($me) && is_band_member($bandId, $me);
        }
        if (!$memberCache[$bandId]) {
            $out[] = ['path' => $path, 'signedUrl' => null, 'error' => 'Sem acesso a esse arquivo.'];
            continue;
        }
        $exp = time() + $ttl;
        $url = 'api/index.php?r=storage/file&p=' . rawurlencode($path) . '&e=' . $exp . '&s=' . storage_sign($path, $exp);
        $out[] = ['path' => $path, 'signedUrl' => '/' . $url, 'error' => null];
    }
    ok($out);
}

/** Entrega o arquivo de um link assinado (não precisa de login, como no Supabase). */
function storage_serve(): void
{
    $path = (string)($_GET['p'] ?? '');
    $exp = (int)($_GET['e'] ?? 0);
    $sig = (string)($_GET['s'] ?? '');
    [, $ext] = storage_parse_path($path);
    if ($exp < time() || !hash_equals(storage_sign($path, $exp), $sig)) {
        throw new ApiError('Link expirado ou inválido. Abra o arquivo de novo pelo GigTrack.', 403, 'link_invalido');
    }
    $file = storage_root() . '/' . $path;
    if (!is_file($file)) {
        throw new ApiError('Arquivo não encontrado.', 404, 'nao_encontrado');
    }
    $type = GT_FILE_TYPES[$ext] ?? 'application/octet-stream';
    $inline = in_array($ext, GT_INLINE_TYPES, true);
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($file));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . basename($path) . '"');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox");
    header('Cache-Control: private, max-age=' . max(0, $exp - time()));
    readfile($file);
}

function storage_delete_band_folder(string $bandId): void
{
    if (!is_uuid($bandId)) {
        return;
    }
    $dir = rtrim(gt_cfg('STORAGE_DIR'), '/\\') . '/' . strtolower($bandId);
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}
