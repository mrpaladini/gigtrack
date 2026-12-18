<?php
/**
 * GigTrack — funções chamadas pelo app com rpc(nome, parâmetros).
 */
declare(strict_types=1);

function rpc_handle(string $name): void
{
    $p = body_json();
    $fns = [
        'is_app_admin' => 'rpc_is_app_admin',
        'create_band' => 'rpc_create_band',
        'join_band_with_code' => 'rpc_join_band_with_code',
        'create_invite_code' => 'rpc_create_invite_code',
        'list_public_songs' => 'rpc_list_public_songs',
        'copy_song_to_band' => 'rpc_copy_song_to_band',
        'save_musician' => 'rpc_save_musician',
        'add_default_instruments' => 'rpc_add_default_instruments',
        'admin_list_users' => 'rpc_admin_list_users',
        'admin_reset_password' => 'rpc_admin_reset_password',
        'admin_create_user' => 'rpc_admin_create_user',
        'admin_set_admin' => 'rpc_admin_set_admin',
        'admin_set_approved' => 'rpc_admin_set_approved',
        'admin_test_email' => 'rpc_admin_test_email',
    ];
    if (!isset($fns[$name])) {
        throw new ApiError('Função desconhecida.', 404, 'rpc_desconhecida');
    }
    ok($fns[$name]($p));
}

function band_row(string $id): ?array
{
    $r = q_one('SELECT * FROM bands WHERE id = ?', [$id]);
    return $r ? shape_row('bands', $r) : null;
}

function rpc_is_app_admin(array $p): bool
{
    return is_app_admin(uid());
}

function rpc_create_band(array $p): array
{
    $me = require_approved();
    $name = mb_substr(str_param($p, 'p_name'), 0, 200);
    if ($name === '') {
        throw new ApiError('Nome da banda não pode ser vazio.');
    }
    $id = uuid4();
    in_transaction(function () use ($id, $name, $me) {
        q('INSERT INTO bands (id, name, created_by) VALUES (?, ?, ?)', [$id, $name, $me]);
        q("INSERT INTO band_members (band_id, user_id, role) VALUES (?, ?, 'owner')", [$id, $me]);
    });
    return band_row($id);
}

function rpc_join_band_with_code(array $p): array
{
    $me = require_approved();
    $code = strtoupper(str_param($p, 'p_code'));
    $bandId = $code === '' ? null : q_val('SELECT band_id FROM band_invites WHERE code = ?', [$code]);
    if (!$bandId) {
        throw new ApiError('Código de convite inválido.');
    }
    q("INSERT IGNORE INTO band_members (band_id, user_id, role) VALUES (?, ?, 'editor')", [$bandId, $me]);
    return band_row($bandId);
}

function rpc_create_invite_code(array $p): string
{
    $me = require_approved();
    $bandId = uuid_param($p, 'p_band_id');
    if (!is_band_member($bandId, $me)) {
        throw new ApiError('Você não participa dessa banda.', 403, 'proibido');
    }
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($try = 0; $try < 10; $try++) {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        try {
            q('INSERT INTO band_invites (id, band_id, code, created_by) VALUES (?, ?, ?, ?)', [uuid4(), $bandId, $code, $me]);
            return $code;
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
        }
    }
    throw new ApiError('Não consegui gerar um código agora. Tente de novo.');
}

function rpc_list_public_songs(array $p): array
{
    require_approved();
    $query = mb_substr(str_param($p, 'p_query'), 0, 100);
    $like = '%' . addcslashes($query, '%_\\') . '%';
    $rows = q(
        "SELECT s.id, s.name, s.artist, s.song_key, s.duration_sec, s.youtube_url, s.spotify_url, s.chord_source_url,
                (s.chord_sheet IS NOT NULL AND CHAR_LENGTH(TRIM(s.chord_sheet)) > 0) AS has_chords, s.chord_key,
                COALESCE(p.display_name, '') AS shared_by, s.band_id, b.name AS band_name
           FROM songs s
           JOIN bands b ON b.id = s.band_id
           LEFT JOIN profiles p ON p.id = s.created_by
          WHERE s.is_public = 1 AND (s.name LIKE ? OR s.artist LIKE ?)
          ORDER BY s.name, s.artist
          LIMIT 300",
        [$like, $like]
    )->fetchAll();
    return array_map(function ($r) {
        $r['has_chords'] = (bool)$r['has_chords'];
        $r['duration_sec'] = (int)$r['duration_sec'];
        return $r;
    }, $rows);
}

/**
 * Copiar uma música para outra banda: precisa participar da banda de destino E (participar da
 * banda de origem OU a música ser pública). Cópia de música pública não leva comentário nem anexo.
 */
function rpc_copy_song_to_band(array $p): array
{
    $me = require_approved();
    $songId = uuid_param($p, 'p_song_id');
    $bandId = uuid_param($p, 'p_band_id');
    if (!is_band_member($bandId, $me)) {
        throw new ApiError('Você não participa da banda de destino.', 403, 'proibido');
    }
    $src = q_one('SELECT * FROM songs WHERE id = ?', [$songId]);
    if (!$src) {
        throw new ApiError('Música não encontrada.');
    }
    $own = is_band_member($src['band_id'], $me);
    if (!$own && !$src['is_public']) {
        throw new ApiError('Essa música não é pública.', 403, 'proibido');
    }
    if ($src['band_id'] === $bandId) {
        throw new ApiError('A música já está nessa banda.');
    }
    $id = uuid4();
    q(
        'INSERT INTO songs (id, band_id, name, artist, song_key, duration_sec, youtube_url, spotify_url, comment,
                            chord_sheet, chord_key, chord_source_url, chord_updated_at, sheet_path, sheet_name,
                            is_public, created_by, copied_from)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, 0, ?, ?)',
        [$id, $bandId, $src['name'], $src['artist'], $src['song_key'], $src['duration_sec'], $src['youtube_url'],
            $src['spotify_url'], $own ? $src['comment'] : '', $src['chord_sheet'], $src['chord_key'],
            $src['chord_source_url'], $src['chord_updated_at'], $me, $src['id']]
    );
    return shape_row('songs', q_one('SELECT * FROM songs WHERE id = ?', [$id]));
}

/* ------------------------------------------------------------------ integrantes e instrumentos */

/**
 * Cria ou altera um integrante da banda junto com os instrumentos que ele toca (tudo ou nada).
 * p_band_id, p_id (vazio = novo), p_name, p_instrument_ids (lista de ids de instrumentos da mesma banda).
 * Devolve o integrante com instrument_ids.
 */
function rpc_save_musician(array $p): array
{
    $me = require_approved();
    $bandId = uuid_param($p, 'p_band_id');
    if (!is_band_member($bandId, $me)) {
        throw new ApiError('Você não participa dessa banda.', 403, 'proibido');
    }
    $name = clean_short_name(str_param($p, 'p_name'), 120, 'integrante');
    $id = trim(str_param($p, 'p_id'));
    if ($id !== '') {
        $id = uuid_param($p, 'p_id');
        if (!q_val('SELECT 1 FROM musicians WHERE id = ? AND band_id = ?', [$id, $bandId])) {
            throw new ApiError('Integrante não encontrado.', 404, 'nao_encontrado');
        }
    }
    $raw = $p['p_instrument_ids'] ?? [];
    if (!is_array($raw) || count($raw) > 50) {
        throw new ApiError('Lista de instrumentos inválida.', 400, 'valor_invalido');
    }
    $instIds = [];
    foreach ($raw as $iid) {
        if (!is_uuid($iid)) {
            throw new ApiError('Lista de instrumentos inválida.', 400, 'valor_invalido');
        }
        $instIds[strtolower($iid)] = true;
    }
    $instIds = array_keys($instIds);
    if ($instIds) {
        $in = implode(',', array_fill(0, count($instIds), '?'));
        $found = (int)q_val("SELECT COUNT(*) FROM instruments WHERE band_id = ? AND id IN ($in)", array_merge([$bandId], $instIds));
        if ($found !== count($instIds)) {
            throw new ApiError('Instrumento de outra banda.', 403, 'proibido');
        }
    }
    in_transaction(function () use (&$id, $bandId, $name, $instIds) {
        if ($id === '') {
            $id = uuid4();
            q('INSERT INTO musicians (id, band_id, name) VALUES (?, ?, ?)', [$id, $bandId, $name]);
        } else {
            q('UPDATE musicians SET name = ? WHERE id = ?', [$name, $id]);
            q('DELETE FROM musician_instruments WHERE musician_id = ?', [$id]);
        }
        foreach ($instIds as $iid) {
            q('INSERT INTO musician_instruments (musician_id, instrument_id) VALUES (?, ?)', [$id, $iid]);
        }
    });
    $row = shape_row('musicians', q_one('SELECT * FROM musicians WHERE id = ?', [$id]));
    $row['instrument_ids'] = q('SELECT instrument_id FROM musician_instruments WHERE musician_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN);
    return $row;
}

/** Instrumentos mais comuns, para a banda começar rápido. Só cria os que ainda não existem. Devolve quantos criou. */
function rpc_add_default_instruments(array $p): int
{
    $me = require_approved();
    $bandId = uuid_param($p, 'p_band_id');
    if (!is_band_member($bandId, $me)) {
        throw new ApiError('Você não participa dessa banda.', 403, 'proibido');
    }
    $names = ['Voz', 'Backing vocal', 'Guitarra base', 'Guitarra solo', 'Violão', 'Baixo', 'Bateria', 'Teclado', 'Percussão'];
    $created = 0;
    in_transaction(function () use ($bandId, $names, &$created) {
        foreach ($names as $n) {
            if (!q_val('SELECT 1 FROM instruments WHERE band_id = ? AND name = ?', [$bandId, $n])) {
                q('INSERT INTO instruments (id, band_id, name) VALUES (?, ?, ?)', [uuid4(), $bandId, $n]);
                $created++;
            }
        }
    });
    return $created;
}

/* ------------------------------------------------------------------ administração */

function rpc_admin_list_users(array $p): array
{
    require_admin();
    $rows = q(
        "SELECT u.id, u.email, COALESCE(p.display_name, '') AS display_name, u.created_at, u.last_sign_in_at,
                (a.user_id IS NOT NULL) AS is_admin, COALESCE(p.must_change_password, 0) AS must_change_password,
                (SELECT COUNT(*) FROM band_members m WHERE m.user_id = u.id) AS band_count,
                (COALESCE(p.approved, 0) = 1 AND u.email_confirmed_at IS NOT NULL) AS approved,
                (u.email_confirmed_at IS NOT NULL) AS email_confirmed, p.approved_by
           FROM users u
           LEFT JOIN profiles p ON p.id = u.id
           LEFT JOIN app_admins a ON a.user_id = u.id
          ORDER BY approved ASC, u.created_at DESC"
    )->fetchAll();
    return array_map(function ($r) {
        return [
            'id' => $r['id'], 'email' => $r['email'], 'display_name' => $r['display_name'],
            'created_at' => to_iso($r['created_at']), 'last_sign_in_at' => to_iso($r['last_sign_in_at']),
            'is_admin' => (bool)$r['is_admin'], 'must_change_password' => (bool)$r['must_change_password'],
            'band_count' => (int)$r['band_count'], 'approved' => (bool)$r['approved'],
            'email_confirmed' => (bool)$r['email_confirmed'],
            'self_confirmed' => (bool)$r['approved'] && $r['approved_by'] === null,
        ];
    }, $rows);
}

/** Redefinir a senha de alguém. A pessoa troca no próximo login e as sessões dela são encerradas. */
function rpc_admin_reset_password(array $p): ?bool
{
    $me = require_admin();
    $userId = uuid_param($p, 'p_user_id');
    $pw = (string)($p['p_new_password'] ?? '');
    if (mb_strlen($pw) < GT_MIN_PASSWORD_ADMIN) {
        throw new ApiError('A senha precisa ter pelo menos ' . GT_MIN_PASSWORD_ADMIN . ' caracteres.');
    }
    if (!q_val('SELECT 1 FROM users WHERE id = ?', [$userId])) {
        throw new ApiError('Usuário não encontrado.');
    }
    in_transaction(function () use ($userId, $pw, $me) {
        q('UPDATE users SET password_hash = ?, email_confirmed_at = COALESCE(email_confirmed_at, UTC_TIMESTAMP()) WHERE id = ?',
            [password_hash($pw, PASSWORD_DEFAULT), $userId]);
        if ($userId !== $me) {
            q('UPDATE profiles SET must_change_password = 1 WHERE id = ?', [$userId]);
            q('DELETE FROM sessions WHERE user_id = ?', [$userId]);
        }
    });
    return null;
}

function rpc_admin_create_user(array $p): string
{
    $me = require_admin();
    return create_user_account(
        str_param($p, 'p_login'),
        str_param($p, 'p_display_name'),
        (string)($p['p_password'] ?? ''),
        bool_param($p, 'p_admin'),
        $me
    );
}

function rpc_admin_set_admin(array $p): ?bool
{
    $me = require_admin();
    $userId = uuid_param($p, 'p_user_id');
    $admin = bool_param($p, 'p_admin');
    if (!q_val('SELECT 1 FROM users WHERE id = ?', [$userId])) {
        throw new ApiError('Usuário não encontrado.');
    }
    if ($admin) {
        in_transaction(function () use ($userId, $me) {
            q('INSERT IGNORE INTO app_admins (user_id, created_by) VALUES (?, ?)', [$userId, $me]);
            q('UPDATE profiles SET approved = 1, approved_at = COALESCE(approved_at, UTC_TIMESTAMP()), approved_by = COALESCE(approved_by, ?) WHERE id = ?', [$me, $userId]);
            q('UPDATE users SET email_confirmed_at = COALESCE(email_confirmed_at, UTC_TIMESTAMP()) WHERE id = ?', [$userId]);
        });
    } else {
        if ($userId === $me) {
            throw new ApiError('Você não pode remover a si mesmo do grupo de administradores.');
        }
        q('DELETE FROM app_admins WHERE user_id = ?', [$userId]);
    }
    return null;
}

/** Manda um e-mail de teste (para o endereço informado ou para ADMIN_NOTIFY_EMAIL). */
function rpc_admin_test_email(array $p): array
{
    require_admin();
    $to = strtolower(str_param($p, 'p_to'));
    if ($to === '') {
        $to = strtolower(trim(explode(',', gt_cfg('ADMIN_NOTIFY_EMAIL'))[0] ?? ''));
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        throw new ApiError('Informe um e-mail válido para o teste.');
    }
    if (!mail_enabled()) {
        throw new ApiError('O envio de e-mails não está configurado no servidor (MAIL_PASS).');
    }
    [$text, $html] = email_layout('E-mail de teste', ['Se você está lendo isto, o GigTrack consegue enviar e-mails pelo ' . gt_cfg('MAIL_FROM') . '.'], ['Abrir o GigTrack', app_url('/')]);
    $sent = send_email($to, 'GigTrack: e-mail de teste', $text, $html, 'teste');
    $err = $sent ? '' : (string)q_val('SELECT error FROM email_log ORDER BY id DESC LIMIT 1');
    return ['ok' => $sent, 'to' => $to, 'error' => $err];
}

function rpc_admin_set_approved(array $p): ?bool
{
    $me = require_admin();
    $userId = uuid_param($p, 'p_user_id');
    $approved = bool_param($p, 'p_approved');
    if (!$approved && $userId === $me) {
        throw new ApiError('Você não pode bloquear a sua própria conta.');
    }
    if (!$approved && is_app_admin($userId)) {
        throw new ApiError('Tire a pessoa do grupo de administradores antes de bloquear a conta.');
    }
    $user = q_one("SELECT u.id, u.email, COALESCE(p.display_name, '') AS name, COALESCE(p.approved, 0) AS approved
                     FROM users u LEFT JOIN profiles p ON p.id = u.id WHERE u.id = ?", [$userId]);
    if (!$user) {
        throw new ApiError('Usuário não encontrado.');
    }
    $wasApproved = (bool)$user['approved'];
    in_transaction(function () use ($user, $approved, $me) {
        q('INSERT IGNORE INTO profiles (id, display_name) VALUES (?, ?)', [$user['id'], explode('@', $user['email'])[0]]);
        if ($approved) {
            q('UPDATE profiles SET approved = 1, approved_at = UTC_TIMESTAMP(), approved_by = ? WHERE id = ?', [$me, $user['id']]);
            q('UPDATE users SET email_confirmed_at = COALESCE(email_confirmed_at, UTC_TIMESTAMP()) WHERE id = ?', [$user['id']]);
        } else {
            q('UPDATE profiles SET approved = 0, approved_at = NULL, approved_by = NULL WHERE id = ?', [$user['id']]);
            q('DELETE FROM sessions WHERE user_id = ?', [$user['id']]);
        }
    });
    if ($approved && !$wasApproved) {
        email_account_approved($user['email'], $user['name'] ?: explode('@', $user['email'])[0]);
    }
    return null;
}
