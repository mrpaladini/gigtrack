<?php
/**
 * GigTrack — API (PHP + MySQL). Todas as chamadas do app passam por aqui:
 *   /api/index.php?r=<rota>
 *
 * Proteção contra CSRF: toda requisição que altera dados precisa do cabeçalho "X-GigTrack: 1".
 * Outro site não consegue enviar esse cabeçalho sem passar pelo CORS, que esta API não libera.
 */
declare(strict_types=1);

require __DIR__ . '/lib/base.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/tabelas.php';
require __DIR__ . '/lib/rpc.php';
require __DIR__ . '/lib/arquivos.php';
require __DIR__ . '/lib/email.php';

ini_set('display_errors', '0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$route = (string)($_GET['r'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($method === 'GET') {
        switch ($route) {
            case 'storage/file':
                storage_serve();
                exit;
            case 'health':
                $dbOk = (bool)q_val('SELECT 1');
                ok(['ok' => $dbOk, 'version' => GT_VERSION, 'env' => gt_cfg('APP_ENV')]);
                exit;
            case 'auth/session':
                auth_session();
                exit;
        }
        throw new ApiError('Rota não encontrada.', 404, 'rota');
    }

    if ($method !== 'POST') {
        throw new ApiError('Método não permitido.', 405, 'metodo');
    }
    if (($_SERVER['HTTP_X_GIGTRACK'] ?? '') !== '1') {
        throw new ApiError('Requisição recusada.', 403, 'csrf');
    }

    if (strpos($route, 'rpc/') === 0) {
        rpc_handle(substr($route, 4));
        exit;
    }
    switch ($route) {
        case 'auth/login':
            auth_login();
            break;
        case 'auth/signup':
            auth_signup();
            break;
        case 'auth/logout':
            auth_logout();
            break;
        case 'auth/password':
            auth_update_password();
            break;
        case 'auth/confirm':
            auth_confirm_email();
            break;
        case 'auth/resend-confirmation':
            auth_resend_confirmation();
            break;
        case 'auth/forgot':
            auth_forgot_password();
            break;
        case 'auth/reset':
            auth_reset_password();
            break;
        case 'db':
            db_handle();
            break;
        case 'storage/upload':
            storage_upload();
            break;
        case 'storage/copy':
            storage_copy();
            break;
        case 'storage/sign':
            storage_signed_url();
            break;
        default:
            throw new ApiError('Rota não encontrada.', 404, 'rota');
    }
} catch (ApiError $e) {
    json_out($e->status, ['data' => null, 'error' => ['message' => $e->getMessage(), 'code' => $e->errCode]]);
} catch (PDOException $e) {
    $state = (string)$e->getCode();
    $msg = 'Erro no banco de dados. Tente de novo.';
    $status = 500;
    if ($state === '22001') {
        $msg = 'Texto muito longo em algum campo.';
        $status = 400;
    } elseif ($state === '23000') {
        $msg = 'Registro duplicado ou ligado a outro que não existe.';
        $status = 409;
    } elseif (in_array($state, ['22007', '22003', '22008', 'HY000'], true) && stripos($e->getMessage(), 'incorrect') !== false
        || in_array($state, ['22007', '22003'], true)) {
        $msg = 'Valor inválido.';
        $status = 400;
    }
    error_log('GigTrack DB [' . $route . ']: ' . $e->getMessage());
    json_out($status, ['data' => null, 'error' => ['message' => $msg, 'code' => 'db_' . $state]]);
} catch (Throwable $e) {
    error_log('GigTrack [' . $route . ']: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    json_out(500, ['data' => null, 'error' => ['message' => 'Erro inesperado no servidor.', 'code' => 'interno']]);
}
