<?php
/**
 * GigTrack — envio de e-mails pelo servidor de e-mail da própria Hostinger (SMTP), com a caixa
 * naoresponda@gigtrack.com.br. Sem bibliotecas nem serviços de terceiros.
 *
 * Configuração (gigtrack-config.php / gigtrack-email.php ou variáveis GIGTRACK_*):
 *   MAIL_HOST (smtp.hostinger.com) · MAIL_PORT (465) · MAIL_SECURE (ssl | tls | none)
 *   MAIL_USER · MAIL_PASS · MAIL_FROM · MAIL_FROM_NAME · APP_URL · ADMIN_NOTIFY_EMAIL
 * Sem MAIL_PASS (e com MAIL_SECURE diferente de none) os e-mails ficam desligados: nada quebra,
 * só não é enviado.
 *
 * Contas só com nome de usuário (ex.: gigadmin = gigadmin@gigtrack.com.br) não têm caixa de
 * e-mail de verdade: para elas não enviamos nada.
 */
declare(strict_types=1);

function mail_enabled(): bool
{
    return gt_cfg('MAIL_HOST') !== '' && (gt_cfg('MAIL_PASS') !== '' || gt_cfg('MAIL_SECURE') === 'none');
}

/** Endereço que recebe e-mail de verdade (e não um login do tipo usuario@gigtrack.com.br). */
function is_real_mailbox(string $email): bool
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    return !str_ends_with(strtolower($email), '@' . strtolower(gt_cfg('LOGIN_DOMAIN')));
}

function app_url(string $path = '/'): string
{
    return rtrim(gt_cfg('APP_URL'), '/') . $path;
}

/** Envia e registra em email_log. Nunca lança erro: devolve true/false. */
function send_email(string $to, string $subject, string $text, string $html, string $kind = ''): bool
{
    $error = '';
    $ok = false;
    if (!mail_enabled()) {
        $error = 'e-mail desligado (MAIL_PASS não configurado)';
    } elseif (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $error = 'destinatário inválido';
    } else {
        try {
            smtp_send($to, $subject, $text, $html);
            $ok = true;
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 480);
            error_log('GigTrack e-mail para ' . $to . ': ' . $error);
        }
    }
    try {
        q('INSERT INTO email_log (to_addr, subject, kind, ok, error) VALUES (?, ?, ?, ?, ?)',
            [mb_substr($to, 0, 255), mb_substr($subject, 0, 255), $kind, $ok ? 1 : 0, $error]);
    } catch (Throwable $e) {
        // o registro é só informativo
    }
    return $ok;
}

/* ------------------------------------------------------------------ SMTP */

function smtp_send(string $to, string $subject, string $text, string $html): void
{
    $host = gt_cfg('MAIL_HOST');
    $port = (int)(gt_cfg('MAIL_PORT') ?: 465);
    $secure = strtolower(gt_cfg('MAIL_SECURE') ?: 'ssl');
    $from = gt_cfg('MAIL_FROM') ?: gt_cfg('MAIL_USER');
    $fromName = gt_cfg('MAIL_FROM_NAME') ?: 'GigTrack';

    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        throw new RuntimeException("não conectou em $host:$port ($errstr)");
    }
    stream_set_timeout($fp, 20);
    try {
        smtp_expect($fp, 220);
        $ehloHost = parse_url(app_url(), PHP_URL_HOST) ?: 'localhost';
        smtp_cmd($fp, "EHLO $ehloHost", 250);
        if ($secure === 'tls') {
            smtp_cmd($fp, 'STARTTLS', 220);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('STARTTLS falhou');
            }
            smtp_cmd($fp, "EHLO $ehloHost", 250);
        }
        if (gt_cfg('MAIL_PASS') !== '') {
            smtp_cmd($fp, 'AUTH LOGIN', 334);
            smtp_cmd($fp, base64_encode(gt_cfg('MAIL_USER')), 334);
            smtp_cmd($fp, base64_encode(gt_cfg('MAIL_PASS')), 235, true);
        }
        smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', 250);
        smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtp_cmd($fp, 'DATA', 354);
        $msg = build_message($from, $fromName, $to, $subject, $text, $html);
        // "dot-stuffing": linha começando com ponto ganha outro ponto
        $msg = preg_replace('/^\./m', '..', $msg);
        fwrite($fp, $msg . "\r\n.\r\n");
        smtp_expect($fp, 250);
        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

function smtp_cmd($fp, string $cmd, $expect, bool $secret = false): string
{
    fwrite($fp, $cmd . "\r\n");
    try {
        return smtp_expect($fp, $expect);
    } catch (RuntimeException $e) {
        throw new RuntimeException(($secret ? '[senha]' : explode(' ', $cmd)[0]) . ': ' . $e->getMessage());
    }
}

function smtp_expect($fp, $expect): string
{
    $expect = (array)$expect;
    $resp = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $resp .= $line;
        if (strlen($line) < 4 || $line[3] !== '-') {
            break;
        }
    }
    $code = (int)substr($resp, 0, 3);
    if (!in_array($code, $expect, true)) {
        throw new RuntimeException('resposta do servidor: ' . trim($resp ?: 'sem resposta'));
    }
    return $resp;
}

function mime_header(string $s): string
{
    return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

function build_message(string $from, string $fromName, string $to, string $subject, string $text, string $html): string
{
    $boundary = 'gt' . bin2hex(random_bytes(12));
    $domain = substr(strrchr($from, '@') ?: '@gigtrack.com.br', 1);
    $h = [
        'Date: ' . date('r'),
        'From: ' . mime_header($fromName) . ' <' . $from . '>',
        'To: <' . $to . '>',
        'Subject: ' . mime_header($subject),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Auto-Submitted: auto-generated',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
    ];
    if (($reply = gt_cfg('ADMIN_NOTIFY_EMAIL')) !== '') {
        $h[] = 'Reply-To: <' . $reply . '>';
    }
    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" .
        chunk_split(base64_encode($text)) .
        "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" .
        chunk_split(base64_encode($html)) .
        "--$boundary--";
    return implode("\r\n", $h) . "\r\n\r\n" . $body;
}

/* ------------------------------------------------------------------ modelos */

/** Monta texto e HTML simples com a cara do GigTrack. $paras: parágrafos; $button: [rótulo, url]. */
function email_layout(string $title, array $paras, ?array $button = null, string $footer = ''): array
{
    $text = $title . "\n\n" . implode("\n\n", $paras);
    if ($button) {
        $text .= "\n\n" . $button[0] . ': ' . $button[1];
    }
    $text .= "\n\n— GigTrack · " . app_url('/') . ($footer ? "\n" . $footer : '');
    $e = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $html = '<!doctype html><html lang="pt-BR"><body style="margin:0;padding:24px;background:#ECEEEA;font-family:Arial,Helvetica,sans-serif;color:#1b1a20">'
        . '<div style="max-width:520px;margin:0 auto;background:#ffffff;border-radius:12px;padding:28px">'
        . '<div style="font-weight:800;font-size:20px;letter-spacing:.02em;margin-bottom:18px"><span style="color:#B8730E">●</span> GigTrack</div>'
        . '<h1 style="font-size:20px;margin:0 0 14px">' . $e($title) . '</h1>';
    foreach ($paras as $p) {
        $html .= '<p style="font-size:15px;line-height:1.5;margin:0 0 12px">' . $e($p) . '</p>';
    }
    if ($button) {
        $html .= '<p style="margin:22px 0"><a href="' . $e($button[1]) . '" style="background:#B8730E;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 20px;border-radius:8px;display:inline-block">' . $e($button[0]) . '</a></p>'
            . '<p style="font-size:12px;color:#6b6a70;word-break:break-all">Se o botão não abrir, copie este endereço: ' . $e($button[1]) . '</p>';
    }
    $html .= '<p style="font-size:12px;color:#6b6a70;margin-top:24px">Mensagem automática do GigTrack — não responda.' . ($footer ? ' ' . $e($footer) : '') . '</p>'
        . '</div></body></html>';
    return [$text, $html];
}

/** Avisa os administradores que uma conta nova está esperando liberação. */
function notify_admins_new_signup(string $name, string $email): void
{
    $to = [];
    foreach (q('SELECT u.email FROM app_admins a JOIN users u ON u.id = a.user_id')->fetchAll(PDO::FETCH_COLUMN) as $adm) {
        if (is_real_mailbox($adm)) {
            $to[] = strtolower($adm);
        }
    }
    foreach (preg_split('/[,;\s]+/', gt_cfg('ADMIN_NOTIFY_EMAIL')) as $extra) {
        if ($extra !== '' && filter_var($extra, FILTER_VALIDATE_EMAIL)) {
            $to[] = strtolower($extra);
        }
    }
    [$text, $html] = email_layout(
        'Nova conta no GigTrack',
        ["$name ($email) acabou de criar uma conta no GigTrack.", 'Se a pessoa confirmar o e-mail pelo link que recebeu, a conta é liberada automaticamente. Se precisar, você também pode liberar ou bloquear pela Administração (ícone de escudo no topo).'],
        ['Abrir o GigTrack', app_url('/')]
    );
    foreach (array_unique($to) as $addr) {
        send_email($addr, 'GigTrack: nova conta criada', $text, $html, 'novo_cadastro');
    }
}

function email_account_approved(string $email, string $name): void
{
    if (!is_real_mailbox($email)) {
        return;
    }
    [$text, $html] = email_layout(
        'Sua conta foi liberada',
        ["Olá, $name!", 'Um administrador liberou o seu acesso ao GigTrack. Já dá para entrar com o seu e-mail e a senha que você criou, montar o repertório e os setlists da banda.'],
        ['Entrar no GigTrack', app_url('/')]
    );
    send_email($email, 'Sua conta no GigTrack foi liberada', $text, $html, 'conta_liberada');
}

function email_confirm_address(string $email, string $name, string $token): bool
{
    [$text, $html] = email_layout(
        'Confirme o seu e-mail',
        ["Olá, $name!", 'Sua conta no GigTrack foi criada. Confirme que este e-mail é seu e o acesso é liberado na hora, sem precisar esperar um administrador.', 'O link vale por 48 horas. Se não foi você que criou a conta, ignore esta mensagem.'],
        ['Confirmar meu e-mail', app_url('/?confirmar=' . $token)]
    );
    return send_email($email, 'Confirme o seu e-mail no GigTrack', $text, $html, 'confirmar_email');
}

function email_password_reset(string $email, string $name, string $token): void
{
    [$text, $html] = email_layout(
        'Redefinir sua senha',
        ["Olá, $name!", 'Recebemos um pedido para redefinir a senha da sua conta no GigTrack. O link abaixo vale por 1 hora e só pode ser usado uma vez.', 'Se não foi você, ignore este e-mail: sua senha continua a mesma.'],
        ['Criar uma senha nova', app_url('/?redefinir=' . $token)]
    );
    send_email($email, 'GigTrack: redefinição de senha', $text, $html, 'redefinir_senha');
}
