<?php
/**
 * GigTrack — acesso às tabelas pelo app.
 *
 * O navegador manda {table, op, select, filters, order, values}. Aqui cada tabela tem:
 *  - colunas conhecidas e seus tipos;
 *  - quais colunas podem ser gravadas em insert/update;
 *  - o "escopo": o SQL que limita as linhas que o usuário logado enxerga/altera
 *    (cada um só vê e altera o que é das próprias bandas).
 * Nada fora destas regras chega ao banco; todos os valores vão como parâmetros preparados.
 */
declare(strict_types=1);

const T_STR = 's', T_INT = 'i', T_BOOL = 'b', T_DT = 'dt', T_DATE = 'd', T_UUID = 'u';

function table_specs(): array
{
    static $specs = null;
    if ($specs !== null) {
        return $specs;
    }
    $songCols = [
        'id' => T_UUID, 'band_id' => T_UUID, 'name' => T_STR, 'artist' => T_STR, 'song_key' => T_STR,
        'duration_sec' => T_INT, 'youtube_url' => T_STR, 'spotify_url' => T_STR, 'sheet_path' => T_STR,
        'sheet_name' => T_STR, 'comment' => T_STR, 'chord_sheet' => T_STR, 'chord_key' => T_STR,
        'chord_source_url' => T_STR, 'chord_updated_at' => T_DT, 'is_public' => T_BOOL,
        'created_by' => T_UUID, 'copied_from' => T_UUID, 'created_at' => T_DT, 'updated_at' => T_DT,
    ];
    $songWritable = ['name', 'artist', 'song_key', 'duration_sec', 'youtube_url', 'spotify_url', 'sheet_path',
        'sheet_name', 'comment', 'chord_sheet', 'chord_key', 'chord_source_url', 'chord_updated_at', 'is_public'];
    $specs = [
        'profiles' => [
            'pk' => ['id'],
            'cols' => ['id' => T_UUID, 'display_name' => T_STR, 'must_change_password' => T_BOOL, 'approved' => T_BOOL,
                'approved_at' => T_DT, 'approved_by' => T_UUID, 'created_at' => T_DT],
            'insert' => null,
            'update' => ['display_name', 'must_change_password'],
            'notnull' => ['display_name' => ''],
            'open_to_pending' => true,
        ],
        'bands' => [
            'pk' => ['id'],
            'cols' => ['id' => T_UUID, 'name' => T_STR, 'logo_path' => T_STR, 'created_by' => T_UUID, 'created_at' => T_DT],
            'insert' => null,  // use rpc create_band
            'update' => ['name', 'logo_path'],
            'required' => ['name'],
        ],
        'band_members' => [
            'pk' => ['band_id', 'user_id'],
            'cols' => ['band_id' => T_UUID, 'user_id' => T_UUID, 'role' => T_STR, 'joined_at' => T_DT],
            'insert' => null,  // use rpc create_band / join_band_with_code
            'update' => null,
            'embeds' => ['profiles' => ['table' => 'profiles', 'local' => 'user_id', 'remote' => 'id']],
        ],
        'songs' => [
            'pk' => ['id'],
            'cols' => $songCols,
            'insert' => array_merge(['band_id'], $songWritable),
            'update' => $songWritable,
            'required' => ['name'],
            'notnull' => ['artist' => '', 'song_key' => '', 'youtube_url' => '', 'spotify_url' => '', 'duration_sec' => 0, 'is_public' => false],
        ],
        'shows' => [
            'pk' => ['id'],
            'cols' => ['id' => T_UUID, 'band_id' => T_UUID, 'name' => T_STR, 'venue' => T_STR, 'show_date' => T_DATE,
                'notes' => T_STR, 'created_at' => T_DT, 'updated_at' => T_DT],
            'insert' => ['band_id', 'name', 'venue', 'show_date', 'notes'],
            'update' => ['name', 'venue', 'show_date', 'notes'],
            'required' => ['name'],
            'notnull' => ['venue' => ''],
        ],
        'show_songs' => [
            'pk' => ['id'],
            'cols' => ['id' => T_UUID, 'show_id' => T_UUID, 'song_id' => T_UUID, 'position' => T_INT, 'note' => T_STR],
            'insert' => ['show_id', 'song_id', 'position', 'note'],
            'update' => ['position', 'note'],
            'notnull' => ['position' => 0],
            'embeds' => ['songs' => ['table' => 'songs', 'local' => 'song_id', 'remote' => 'id']],
        ],
        // Integrantes, instrumentos e escalação do show (2.4)
        'instruments' => [
            'pk' => ['id'],
            'cols' => ['id' => T_UUID, 'band_id' => T_UUID, 'name' => T_STR, 'created_at' => T_DT],
            'insert' => ['band_id', 'name'],
            'update' => ['name'],
            'required' => ['name'],
        ],
        'musicians' => [
            'pk' => ['id'],
            'cols' => ['id' => T_UUID, 'band_id' => T_UUID, 'name' => T_STR, 'created_at' => T_DT],
            'insert' => null,  // use rpc save_musician (grava o integrante e os instrumentos juntos)
            'update' => null,
            'required' => ['name'],
        ],
        'musician_instruments' => [
            'pk' => ['musician_id', 'instrument_id'],
            'cols' => ['musician_id' => T_UUID, 'instrument_id' => T_UUID],
            'insert' => null,  // use rpc save_musician
            'update' => null,
        ],
        'show_lineup' => [
            'pk' => ['id'],
            'cols' => ['id' => T_UUID, 'show_id' => T_UUID, 'instrument_id' => T_UUID, 'musician_id' => T_UUID,
                'position' => T_INT, 'created_at' => T_DT],
            'insert' => ['show_id', 'instrument_id', 'musician_id', 'position'],
            'update' => ['instrument_id', 'musician_id', 'position'],
            'notnull' => ['position' => 0],
        ],
    ];
    return $specs;
}

/** SQL (com alias t) + parâmetros que limitam as linhas visíveis/alteráveis. */
function table_scope(string $table, string $op, string $me): array
{
    $myBands = 'SELECT band_id FROM band_members WHERE user_id = ?';
    switch ($table) {
        case 'profiles':
            if ($op === 'select') {
                return ['(t.id = ? OR t.id IN (SELECT m2.user_id FROM band_members m1 JOIN band_members m2 ON m2.band_id = m1.band_id WHERE m1.user_id = ?))', [$me, $me]];
            }
            return ['t.id = ?', [$me]];
        case 'bands':
            if ($op === 'delete') {
                return ["t.id IN (SELECT band_id FROM band_members WHERE user_id = ? AND role = 'owner')", [$me]];
            }
            return ["t.id IN ($myBands)", [$me]];
        case 'band_members':
            if ($op === 'delete') {
                return ["(t.user_id = ? OR t.band_id IN (SELECT band_id FROM band_members WHERE user_id = ? AND role = 'owner'))", [$me, $me]];
            }
            return ["t.band_id IN ($myBands)", [$me]];
        case 'songs':
        case 'shows':
        case 'instruments':
        case 'musicians':
            return ["t.band_id IN ($myBands)", [$me]];
        case 'show_songs':
        case 'show_lineup':
            return ['t.show_id IN (SELECT s.id FROM shows s JOIN band_members m ON m.band_id = s.band_id WHERE m.user_id = ?)', [$me]];
        case 'musician_instruments':
            return ['t.musician_id IN (SELECT mu.id FROM musicians mu JOIN band_members m ON m.band_id = mu.band_id WHERE m.user_id = ?)', [$me]];
    }
    throw new ApiError('Tabela desconhecida.', 400, 'tabela_invalida');
}

function db_handle(): void
{
    $me = uid();
    $p = body_json();
    $table = (string)($p['table'] ?? '');
    $op = (string)($p['op'] ?? 'select');
    $specs = table_specs();
    if (!isset($specs[$table])) {
        throw new ApiError('Tabela desconhecida.', 400, 'tabela_invalida');
    }
    if (!in_array($op, ['select', 'insert', 'update', 'delete'], true)) {
        throw new ApiError('Operação inválida.', 400, 'op_invalida');
    }
    $spec = $specs[$table];
    $approved = is_approved($me);
    if (!$approved && empty($spec['open_to_pending'])) {
        if ($op === 'select') {
            ok([]);  // conta pendente/bloqueada: não enxerga nada, sem erro na tela de espera
            return;
        }
        throw new ApiError('Sua conta ainda aguarda liberação de um administrador.', 403, 'conta_pendente');
    }
    $select = parse_select($table, (string)($p['select'] ?? '*'));
    $filters = parse_filters($spec, $p['filters'] ?? []);
    $returning = !empty($p['returning']);

    switch ($op) {
        case 'select':
            $rows = run_select($table, $select, $filters, $p['order'] ?? [], $me, isset($p['limit']) ? (int)$p['limit'] : null);
            ok($rows);
            return;
        case 'insert':
            ok(run_insert($table, $p['values'] ?? null, $select, $returning, $me));
            return;
        case 'update':
            ok(run_update($table, $p['values'] ?? null, $filters, $select, $returning, $me));
            return;
        case 'delete':
            ok(run_delete($table, $filters, $me));
            return;
    }
}

/** "*" | "a,b,c" | "id,position,songs(*)" | "band_id,profiles(display_name)" */
function parse_select(string $table, string $select): array
{
    $spec = table_specs()[$table];
    $out = ['cols' => [], 'embeds' => []];
    $select = preg_replace('/\s+/', '', $select);
    if ($select === '') {
        $select = '*';
    }
    $parts = [];
    $depth = 0;
    $cur = '';
    foreach (str_split($select) as $ch) {
        if ($ch === '(') {
            $depth++;
        } elseif ($ch === ')') {
            $depth--;
        }
        if ($ch === ',' && $depth === 0) {
            $parts[] = $cur;
            $cur = '';
        } else {
            $cur .= $ch;
        }
    }
    $parts[] = $cur;
    foreach ($parts as $part) {
        if ($part === '*') {
            $out['cols'] = array_keys($spec['cols']);
        } elseif (preg_match('/^([a-z_]+)\(([a-z_,*]*)\)$/', $part, $m)) {
            if (!isset($spec['embeds'][$m[1]])) {
                throw new ApiError('Relação desconhecida: ' . $m[1], 400, 'select_invalido');
            }
            $out['embeds'][$m[1]] = parse_select($spec['embeds'][$m[1]]['table'], $m[2])['cols'];
        } elseif (isset($spec['cols'][$part])) {
            $out['cols'][] = $part;
        } else {
            throw new ApiError('Coluna desconhecida: ' . $part, 400, 'select_invalido');
        }
    }
    $out['cols'] = array_values(array_unique($out['cols']));
    return $out;
}

function parse_filters(array $spec, $filters): array
{
    if (!is_array($filters)) {
        throw new ApiError('Filtro inválido.', 400, 'filtro_invalido');
    }
    $out = [];
    foreach ($filters as $f) {
        $col = is_array($f) ? (string)($f['col'] ?? '') : '';
        $fop = is_array($f) ? (string)($f['op'] ?? 'eq') : '';
        if (!isset($spec['cols'][$col]) || $fop !== 'eq') {
            throw new ApiError('Filtro inválido.', 400, 'filtro_invalido');
        }
        $out[] = [$col, to_db_value($spec['cols'][$col], $f['val'] ?? null, $col)];
    }
    return $out;
}

function where_clause(string $table, string $op, array $filters, string $me): array
{
    [$scopeSql, $params] = table_scope($table, $op, $me);
    $sql = [$scopeSql];
    foreach ($filters as [$col, $val]) {
        if ($val === null) {
            $sql[] = "t.`$col` IS NULL";
        } else {
            $sql[] = "t.`$col` = ?";
            $params[] = $val;
        }
    }
    return [implode(' AND ', $sql), $params];
}

function run_select(string $table, array $select, array $filters, $order, string $me, ?int $limit = null): array
{
    $spec = table_specs()[$table];
    $cols = $select['cols'];
    // colunas necessárias para montar as relações embutidas
    $needed = $cols;
    foreach ($select['embeds'] as $name => $_) {
        $needed[] = $spec['embeds'][$name]['local'];
    }
    $needed = array_values(array_unique($needed));
    if (!$needed) {
        $needed = $spec['pk'];
    }
    [$where, $params] = where_clause($table, 'select', $filters, $me);
    $sql = 'SELECT ' . implode(', ', array_map(fn($c) => "t.`$c`", $needed)) . " FROM `$table` t WHERE $where";
    $orderSql = [];
    foreach ((is_array($order) ? $order : []) as $o) {
        $col = (string)($o['col'] ?? '');
        if (!isset($spec['cols'][$col])) {
            throw new ApiError('Ordenação inválida.', 400, 'ordem_invalida');
        }
        $asc = !array_key_exists('asc', $o) || $o['asc'];
        // padrão: nulos por último no ASC e primeiro no DESC
        $nullsFirst = array_key_exists('nullsFirst', $o) && $o['nullsFirst'] !== null ? (bool)$o['nullsFirst'] : !$asc;
        $orderSql[] = "(t.`$col` IS NULL) " . ($nullsFirst ? 'DESC' : 'ASC');
        $orderSql[] = "t.`$col` " . ($asc ? 'ASC' : 'DESC');
    }
    if ($orderSql) {
        $sql .= ' ORDER BY ' . implode(', ', $orderSql);
    }
    if ($limit !== null && $limit > 0) {
        $sql .= ' LIMIT ' . min($limit, 5000);
    }
    $rows = q($sql, $params)->fetchAll();

    foreach ($select['embeds'] as $name => $embedCols) {
        $e = $spec['embeds'][$name];
        $ids = array_values(array_unique(array_filter(array_column($rows, $e['local']))));
        $map = [];
        if ($ids) {
            $remoteCols = array_values(array_unique(array_merge($embedCols, [$e['remote']])));
            [$escope, $eparams] = table_scope($e['table'], 'select', $me);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $esql = 'SELECT ' . implode(', ', array_map(fn($c) => "t.`$c`", $remoteCols)) . " FROM `{$e['table']}` t WHERE $escope AND t.`{$e['remote']}` IN ($in)";
            foreach (q($esql, array_merge($eparams, $ids))->fetchAll() as $er) {
                $map[$er[$e['remote']]] = shape_row($e['table'], $er, $embedCols);
            }
        }
        foreach ($rows as &$r) {
            $r['__embed_' . $name] = $map[$r[$e['local']]] ?? null;
        }
        unset($r);
    }
    return array_map(function ($r) use ($table, $cols, $select) {
        $out = shape_row($table, $r, $cols);
        foreach ($select['embeds'] as $name => $_) {
            $out[$name] = $r['__embed_' . $name];
        }
        return $out;
    }, $rows);
}

/** Converte a linha do MySQL para o formato que o app espera (bool, int, ISO 8601). */
function shape_row(string $table, array $row, ?array $cols = null): array
{
    $types = table_specs()[$table]['cols'];
    $out = [];
    foreach ($cols ?? array_keys($row) as $c) {
        if (!array_key_exists($c, $row)) {
            continue;
        }
        $v = $row[$c];
        $t = $types[$c] ?? T_STR;
        if ($v !== null) {
            if ($t === T_BOOL) {
                $v = (bool)$v;
            } elseif ($t === T_INT) {
                $v = (int)$v;
            } elseif ($t === T_DT) {
                $v = to_iso((string)$v);
            } elseif ($t === T_DATE) {
                $v = substr((string)$v, 0, 10);
            } else {
                $v = (string)$v;
            }
        }
        $out[$c] = $v;
    }
    return $out;
}

function to_db_value(string $type, $v, string $col)
{
    if ($v === null) {
        return null;
    }
    switch ($type) {
        case T_BOOL:
            return filter_var($v, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        case T_INT:
            if (!is_numeric($v)) {
                throw new ApiError("Valor inválido em $col.", 400, 'valor_invalido');
            }
            return (int)$v;
        case T_DT:
            return from_iso($v);
        case T_DATE:
            if (!is_string($v) || ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v))) {
                throw new ApiError('Data inválida.', 400, 'valor_invalido');
            }
            return $v === '' ? null : $v;
        case T_UUID:
            if (!is_uuid($v)) {
                throw new ApiError("Identificador inválido em $col.", 400, 'valor_invalido');
            }
            return strtolower((string)$v);
        default:
            if (!is_scalar($v)) {
                throw new ApiError("Valor inválido em $col.", 400, 'valor_invalido');
            }
            return (string)$v;
    }
}

/** Valida e converte os valores enviados para gravar. */
function clean_values(string $table, $values, array $allowed, bool $isInsert, string $me): array
{
    $spec = table_specs()[$table];
    if (!is_array($values) || array_is_list($values)) {
        throw new ApiError('Dados inválidos.', 400, 'valor_invalido');
    }
    $out = [];
    foreach ($values as $col => $v) {
        if (!in_array($col, $allowed, true)) {
            throw new ApiError("Campo não permitido: $col", 400, 'campo_proibido');
        }
        $v = to_db_value($spec['cols'][$col], $v, $col);
        if ($v === null && array_key_exists($col, $spec['notnull'] ?? [])) {
            $v = $spec['notnull'][$col];
            if (is_bool($v)) {
                $v = $v ? 1 : 0;
            }
        }
        $out[$col] = $v;
    }
    foreach ($spec['required'] ?? [] as $req) {
        if (($isInsert || array_key_exists($req, $out)) && trim((string)($out[$req] ?? '')) === '') {
            throw new ApiError('Preencha o nome.', 400, 'campo_obrigatorio');
        }
    }
    // regras específicas
    if ($table === 'show_songs' && array_key_exists('note', $out) && $out['note'] !== null) {
        $note = trim(preg_replace('/\s+/u', ' ', (string)$out['note']));
        if (mb_strlen($note) > 300) {
            throw new ApiError('Comentário muito longo (máximo 300 caracteres).', 400, 'valor_invalido');
        }
        $out['note'] = $note === '' ? null : $note;
    }
    if ($table === 'instruments' && array_key_exists('name', $out)) {
        $out['name'] = clean_short_name((string)$out['name'], 80, 'instrumento');
    }
    if ($table === 'profiles' && array_key_exists('must_change_password', $out) && $out['must_change_password']) {
        throw new ApiError('Operação não permitida.', 403, 'proibido');
    }
    return $out;
}

/** Nome curto (instrumento, integrante): espaços normalizados, obrigatório e com tamanho máximo. */
function clean_short_name(string $name, int $max, string $what): string
{
    $name = trim((string)preg_replace('/\s+/u', ' ', $name));
    if ($name === '') {
        throw new ApiError('Preencha o nome do ' . $what . '.', 400, 'campo_obrigatorio');
    }
    if (mb_strlen($name) > $max) {
        throw new ApiError('Nome do ' . $what . ' muito longo (máximo ' . $max . ' caracteres).', 400, 'valor_invalido');
    }
    return $name;
}

/** Não deixa a banda ter dois instrumentos com o mesmo nome (sem diferenciar maiúsculas/acentos). */
function check_instrument_name_free(string $bandId, string $name, ?string $exceptId = null): void
{
    $dup = q_val('SELECT id FROM instruments WHERE band_id = ? AND name = ?' . ($exceptId ? ' AND id <> ?' : ''),
        $exceptId ? [$bandId, $name, $exceptId] : [$bandId, $name]);
    if ($dup) {
        throw new ApiError('Já existe o instrumento "' . $name . '" nesta banda.', 400, 'duplicado');
    }
}

/**
 * Escalação do show: o instrumento e o integrante precisam ser da mesma banda do show
 * (o integrante pode ficar vazio = "a definir").
 */
function check_lineup_refs(string $bandId, array $row): void
{
    if (array_key_exists('instrument_id', $row)) {
        if (!$row['instrument_id'] || !q_val('SELECT 1 FROM instruments WHERE id = ? AND band_id = ?', [$row['instrument_id'], $bandId])) {
            throw new ApiError('Instrumento de outra banda.', 403, 'proibido');
        }
    }
    if (!empty($row['musician_id']) && !q_val('SELECT 1 FROM musicians WHERE id = ? AND band_id = ?', [$row['musician_id'], $bandId])) {
        throw new ApiError('Integrante de outra banda.', 403, 'proibido');
    }
}

/** Arquivos anexados precisam ficar na pasta da própria banda. */
function check_file_path(?string $path, string $bandId): void
{
    if ($path === null || $path === '') {
        return;
    }
    if (strpos($path, $bandId . '/') !== 0) {
        throw new ApiError('Arquivo de outra banda.', 403, 'proibido');
    }
}

function run_insert(string $table, $values, array $select, bool $returning, string $me)
{
    $spec = table_specs()[$table];
    if ($spec['insert'] === null) {
        throw new ApiError('Operação não permitida.', 403, 'proibido');
    }
    $list = (is_array($values) && array_is_list($values)) ? $values : [$values];
    if (!$list || count($list) > 200) {
        throw new ApiError('Dados inválidos.', 400, 'valor_invalido');
    }
    $ids = [];
    in_transaction(function () use ($table, $list, $spec, $me, &$ids) {
        foreach ($list as $values) {
            $row = clean_values($table, $values, $spec['insert'], true, $me);
            $row['id'] = uuid4();
            if ($table === 'songs' || $table === 'shows' || $table === 'instruments') {
                if (empty($row['band_id']) || !is_band_member($row['band_id'], $me)) {
                    throw new ApiError('Você não participa dessa banda.', 403, 'proibido');
                }
            }
            if ($table === 'instruments') {
                check_instrument_name_free($row['band_id'], $row['name']);
            }
            if ($table === 'show_lineup') {
                $bandId = q_val('SELECT s.band_id FROM shows s JOIN band_members m ON m.band_id = s.band_id WHERE s.id = ? AND m.user_id = ?',
                    [$row['show_id'] ?? '', $me]);
                if (!$bandId) {
                    throw new ApiError('Show de outra banda.', 403, 'proibido');
                }
                if (!array_key_exists('instrument_id', $row)) {
                    throw new ApiError('Escolha o instrumento.', 400, 'campo_obrigatorio');
                }
                check_lineup_refs((string)$bandId, $row);
            }
            if ($table === 'songs') {
                $row['created_by'] = $me;
                check_file_path($row['sheet_path'] ?? null, $row['band_id']);
            }
            if ($table === 'show_songs') {
                $ok = q_val('SELECT 1 FROM shows s JOIN songs g ON g.band_id = s.band_id JOIN band_members m ON m.band_id = s.band_id
                              WHERE s.id = ? AND g.id = ? AND m.user_id = ?', [$row['show_id'] ?? '', $row['song_id'] ?? '', $me]);
                if (!$ok) {
                    throw new ApiError('Show ou música de outra banda.', 403, 'proibido');
                }
            }
            $cols = array_keys($row);
            q("INSERT INTO `$table` (" . implode(', ', array_map(fn($c) => "`$c`", $cols)) . ') VALUES (' .
                implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($row));
            $ids[] = $row['id'];
        }
    });
    if (!$returning) {
        return null;
    }
    return fetch_by_ids($table, $ids, $select, $me);
}

function fetch_by_ids(string $table, array $ids, array $select, string $me): array
{
    if (!$ids) {
        return [];
    }
    $rows = [];
    foreach ($ids as $id) {
        $r = run_select($table, $select, [['id', $id]], [], $me);
        if ($r) {
            $rows[] = $r[0];
        }
    }
    return $rows;
}

function matching_keys(string $table, string $op, array $filters, string $me): array
{
    $spec = table_specs()[$table];
    if (!$filters) {
        throw new ApiError('Informe qual registro alterar.', 400, 'sem_filtro');
    }
    [$where, $params] = where_clause($table, $op, $filters, $me);
    $sel = implode(', ', array_map(fn($c) => "t.`$c`", $spec['pk']));
    $extra = in_array('band_id', array_keys($spec['cols']), true) && !in_array('band_id', $spec['pk'], true) ? ', t.`band_id`' : '';
    return q("SELECT $sel$extra FROM `$table` t WHERE $where", $params)->fetchAll();
}

function key_where(array $pk, array $key): array
{
    return [implode(' AND ', array_map(fn($c) => "`$c` = ?", $pk)), array_map(fn($c) => $key[$c], $pk)];
}

function run_update(string $table, $values, array $filters, array $select, bool $returning, string $me)
{
    $spec = table_specs()[$table];
    if ($spec['update'] === null) {
        throw new ApiError('Operação não permitida.', 403, 'proibido');
    }
    $row = clean_values($table, $values, $spec['update'], false, $me);
    if (!$row) {
        throw new ApiError('Nada para salvar.', 400, 'valor_invalido');
    }
    $keys = matching_keys($table, 'update', $filters, $me);
    in_transaction(function () use ($table, $spec, $row, $keys) {
        foreach ($keys as $key) {
            if ($table === 'songs') {
                check_file_path($row['sheet_path'] ?? null, $key['band_id']);
            }
            if ($table === 'bands') {
                check_file_path($row['logo_path'] ?? null, $key['id']);
            }
            if ($table === 'instruments' && array_key_exists('name', $row)) {
                check_instrument_name_free($key['band_id'], $row['name'], $key['id']);
            }
            if ($table === 'show_lineup') {
                $bandId = q_val('SELECT s.band_id FROM show_lineup l JOIN shows s ON s.id = l.show_id WHERE l.id = ?', [$key['id']]);
                check_lineup_refs((string)$bandId, $row);
            }
            [$kw, $kp] = key_where($spec['pk'], $key);
            $set = implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($row)));
            q("UPDATE `$table` SET $set WHERE $kw", array_merge(array_values($row), $kp));
        }
    });
    if (!$returning) {
        return null;
    }
    return fetch_by_ids($table, array_column($keys, 'id'), $select, $me);
}

function run_delete(string $table, array $filters, string $me)
{
    $spec = table_specs()[$table];
    if ($table === 'profiles') {
        throw new ApiError('Operação não permitida.', 403, 'proibido');
    }
    $keys = matching_keys($table, 'delete', $filters, $me);
    in_transaction(function () use ($table, $spec, $keys) {
        foreach ($keys as $key) {
            [$kw, $kp] = key_where($spec['pk'], $key);
            q("DELETE FROM `$table` WHERE $kw", $kp);
        }
    });
    if ($table === 'bands') {
        foreach ($keys as $key) {
            storage_delete_band_folder($key['id']);
        }
    }
    return null;
}
