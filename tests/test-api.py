#!/usr/bin/env python3
"""GigTrack — teste da API PHP + MySQL contra um servidor de verdade (homologação).

Uso:
    python tests/test-api.py [URL] [login-admin] [senha-admin]
    ex.: python tests/test-api.py http://localhost:8080 gigadmin "SuaSenha"

Cria contas de teste (teste-xxxx@teste.local), bandas, músicas, shows e arquivos, e confere
as regras de acesso: quem não participa da banda não vê nem altera nada dela, conta pendente
não cria banda, só admin usa a administração, links de arquivo expiram, etc.
Os dados de teste ficam no banco (use num banco de homologação, nunca no de produção).
Só usa a biblioteca padrão do Python.
"""
import http.cookiejar
import json
import os
import random
import string
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

BASE = (sys.argv[1] if len(sys.argv) > 1 else os.environ.get('GT_URL', 'http://localhost:8080')).rstrip('/')
ADMIN_LOGIN = sys.argv[2] if len(sys.argv) > 2 else os.environ.get('GT_ADMIN_LOGIN', 'gigadmin')
ADMIN_PASS = sys.argv[3] if len(sys.argv) > 3 else os.environ.get('GT_ADMIN_PASS', '')

passed = failed = 0


def check(name, cond, detail=''):
    global passed, failed
    if cond:
        passed += 1
        print('  ok   ' + name)
    else:
        failed += 1
        print('  FALHA ' + name + ('  -> ' + str(detail) if detail else ''))


class Client:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def raw(self, route, body=None, method='POST', headers=None, data=None):
        url = BASE + '/api/index.php?r=' + route
        h = {'X-GigTrack': '1'}
        if headers is not None:
            h = headers
        if data is None and method == 'POST':
            data = json.dumps(body or {}).encode()
            h = dict(h, **{'Content-Type': 'application/json'})
        req = urllib.request.Request(url, data=data, method=method, headers=h)
        try:
            with self.op.open(req, timeout=20) as r:
                return r.status, r.read(), dict(r.headers)
        except urllib.error.HTTPError as e:
            return e.code, e.read(), dict(e.headers)

    def call(self, route, body=None, method='POST', **kw):
        st, raw, _ = self.raw(route, body, method, **kw)
        try:
            j = json.loads(raw)
        except Exception:
            return st, None, {'message': raw[:200]}
        return st, j.get('data'), j.get('error')

    def db(self, table, op='select', **q):
        q.update(table=table, op=op)
        return self.call('db', q)

    def rpc(self, name, **params):
        return self.call('rpc/' + name, params)

    def upload(self, path, content, filename):
        boundary = '----gt' + uuid.uuid4().hex
        parts = []
        parts.append(('--%s\r\nContent-Disposition: form-data; name="path"\r\n\r\n%s\r\n' % (boundary, path)).encode())
        parts.append(('--%s\r\nContent-Disposition: form-data; name="file"; filename="%s"\r\nContent-Type: application/pdf\r\n\r\n' % (boundary, filename)).encode() + content + b'\r\n')
        parts.append(('--%s--\r\n' % boundary).encode())
        body = b''.join(parts)
        st, raw, _ = self.raw('storage/upload', data=body, headers={'X-GigTrack': '1', 'Content-Type': 'multipart/form-data; boundary=' + boundary})
        j = json.loads(raw)
        return st, j.get('data'), j.get('error')


def rnd(n=6):
    return ''.join(random.choice(string.ascii_lowercase + string.digits) for _ in range(n))


def main():
    if not ADMIN_PASS:
        print('Informe a senha do admin: python tests/test-api.py URL login senha')
        sys.exit(2)
    print('GigTrack API em ' + BASE)

    anon = Client()
    st, data, err = anon.call('health', method='GET')
    check('health responde e o banco conecta', st == 200 and data and data.get('ok'), err)
    st, data, err = anon.call('auth/session', method='GET')
    check('sem login: sessão vazia', st == 200 and data['session'] is None, data)
    st, data, err = anon.db('songs')
    check('sem login: tabelas bloqueadas (401)', st == 401 and err['code'] == 'sem_sessao', err)
    st, _, err = anon.call('auth/login', {'email': 'x@y.z', 'password': 'x'}, headers={})
    check('sem cabeçalho X-GigTrack: recusado (CSRF)', st == 403 and err['code'] == 'csrf', err)

    # --- admin
    admin = Client()
    st, data, err = admin.call('auth/login', {'email': ADMIN_LOGIN, 'password': ADMIN_PASS})
    check('admin entra (login sem @ vira @gigtrack.com.br)', st == 200 and data['session'], err)
    if st != 200:
        print('Não consegui entrar como admin; confira login/senha.')
        sys.exit(1)
    st, data, err = admin.rpc('is_app_admin')
    check('is_app_admin = true para o admin', data is True, err)

    # --- cadastro de duas pessoas
    tag = rnd()
    a, b = Client(), Client()
    ea, eb = 'teste-a-%s@teste.local' % tag, 'teste-b-%s@teste.local' % tag
    st, data, err = a.call('auth/signup', {'email': ea, 'password': 'senhaA123', 'display_name': 'Teste A ' + tag})
    check('cadastro cria conta e já entra', st == 200 and data['session'] and data['user']['email'] == ea, err)
    uid_a = data['user']['id'] if data else None
    st, data, err = a.call('auth/signup', {'email': ea, 'password': 'senhaA123'})
    check('cadastro repetido: "Já existe"', st == 400 and 'existe' in err['message'], err)
    st, data, err = b.call('auth/signup', {'email': eb, 'password': 'curta'})
    check('senha curta recusada', st == 400, err)
    st, data, err = b.call('auth/signup', {'email': eb, 'password': 'senhaB123', 'display_name': 'Teste B ' + tag})
    uid_b = data['user']['id'] if data else None

    st, data, err = a.db('profiles', select='*', filters=[{'col': 'id', 'op': 'eq', 'val': uid_a}])
    check('perfil novo nasce pendente', st == 200 and data and data[0]['approved'] is False, (data, err))
    st, data, err = a.call('auth/session', method='GET')
    check('cadastro novo: e-mail ainda não confirmado', data['session']['user']['email_confirmed'] is False, data)
    st, data, err = a.call('auth/resend-confirmation', {})
    check('reenviar confirmação (200; 503 se o servidor não tem e-mail configurado)', st in (200, 503), err)
    st, data, err = anon.call('auth/confirm', {'token': 'y' * 43})
    check('link de confirmação inválido é recusado', st == 400 and err['code'] == 'link_invalido', err)
    st, data, err = anon.call('auth/signup', {'email': 'x%s@gigtrack.com.br' % tag, 'password': 'senha12345'})
    check('não cria conta com e-mail @gigtrack.com.br (reservado para logins)', st == 400, err)
    st, data, err = a.rpc('create_band', p_name='Banda ' + tag)
    check('conta pendente não cria banda', st == 403 and 'liberação' in err['message'], err)
    st, data, err = a.db('bands')
    check('conta pendente: lista de bandas vazia, sem erro', st == 200 and data == [], err)
    st, data, err = a.db('profiles', 'update', values={'approved': True}, filters=[{'col': 'id', 'op': 'eq', 'val': uid_a}])
    check('ninguém se aprova sozinho', st == 400 and err['code'] == 'campo_proibido', err)
    st, data, err = a.rpc('admin_list_users')
    check('não-admin não lista usuários', st == 403, err)

    st, users, err = admin.rpc('admin_list_users')
    mine = [u for u in (users or []) if u['email'] in (ea, eb)]
    check('admin vê as contas novas como pendentes', len(mine) == 2 and all(not u['approved'] for u in mine), err)
    check('pendentes aparecem primeiro', users and users[0]['approved'] is False, users[:2] if users else err)
    for u in (uid_a, uid_b):
        st, _, err = admin.rpc('admin_set_approved', p_user_id=u, p_approved=True)
    check('admin libera as contas', st == 200, err)

    # --- bandas
    st, band, err = a.rpc('create_band', p_name='Banda ' + tag)
    check('A cria banda (vira owner)', st == 200 and band and band['name'] == 'Banda ' + tag, err)
    band_id = band['id']
    st, data, err = a.db('band_members', select='band_id,user_id,role,profiles(display_name)')
    check('membros com nome embutido (profiles)', data and data[0]['role'] == 'owner' and data[0]['profiles']['display_name'] == 'Teste A ' + tag, data)
    st, data, err = b.db('bands', filters=[{'col': 'id', 'op': 'eq', 'val': band_id}])
    check('B não vê a banda de A', st == 200 and data == [], data)
    st, data, err = b.db('songs', 'insert', values={'band_id': band_id, 'name': 'Invasora'})
    check('B não insere música na banda de A', st == 403, err)

    # --- músicas
    st, data, err = a.db('songs', 'insert', values={'band_id': band_id, 'name': 'Música 1', 'artist': 'Artista', 'song_key': 'G',
                                                   'duration_sec': 245, 'comment': 'só nossa', 'is_public': True,
                                                   'chord_sheet': 'G  D\nLetra', 'chord_key': 'G'}, returning=True, select='*')
    check('A cria música (insert + select)', st == 200 and data and data[0]['duration_sec'] == 245 and data[0]['is_public'] is True, err)
    song_id = data[0]['id'] if data else None
    check('created_by preenchido pelo servidor', data and data[0]['created_by'] == uid_a, data)
    st, data, err = a.db('songs', 'insert', values={'band_id': band_id, 'name': 'Música 2', 'artist': None})
    check('campo nulo vira padrão vazio', st == 200, err)
    st, data, err = a.db('songs', 'insert', values={'band_id': band_id, 'name': '  '})
    check('música sem nome recusada', st == 400, err)
    st, data, err = a.db('songs', 'insert', values={'band_id': band_id, 'name': 'X', 'created_by': uid_b})
    check('não grava colunas proibidas (created_by)', st == 400 and err['code'] == 'campo_proibido', err)
    st, data, err = a.db('songs', filters=[{'col': 'band_id', 'op': 'eq', 'val': band_id}], order=[{'col': 'name', 'asc': True}])
    check('lista músicas da banda ordenadas', st == 200 and [s['name'] for s in data] == ['Música 1', 'Música 2'], data)
    now = time.strftime('%Y-%m-%dT%H:%M:%S.000Z', time.gmtime())
    st, data, err = a.db('songs', 'update', values={'chord_key': 'A', 'chord_updated_at': now},
                         filters=[{'col': 'id', 'op': 'eq', 'val': song_id}], returning=True, select='*')
    check('update com data ISO (cifra)', st == 200 and data[0]['chord_key'] == 'A' and data[0]['chord_updated_at'].endswith('Z'), (data, err))
    st, data, err = b.db('songs', 'update', values={'name': 'hack'}, filters=[{'col': 'id', 'op': 'eq', 'val': song_id}], returning=True, select='*')
    check('B não altera música de A (nenhuma linha)', st == 200 and data == [], data)
    st, data, err = a.db('songs', 'update', values={'name': 'x'}, filters=[])
    check('update sem filtro recusado', st == 400, err)

    # --- shows e setlist
    st, show, err = a.db('shows', 'insert', values={'band_id': band_id, 'name': 'Show ' + tag, 'show_date': '2027-01-20', 'venue': 'Bar'}, returning=True, select='*')
    check('cria show', st == 200 and show[0]['show_date'] == '2027-01-20', err)
    show_id = show[0]['id']
    st, show2, err = a.db('shows', 'insert', values={'band_id': band_id, 'name': 'Sem data', 'show_date': None}, returning=True, select='*')
    st, data, err = a.db('shows', filters=[{'col': 'band_id', 'op': 'eq', 'val': band_id}], order=[{'col': 'show_date', 'asc': True, 'nullsFirst': False}])
    check('shows sem data vão para o fim', data and data[-1]['show_date'] is None, data)
    st, data, err = a.db('show_songs', 'insert', values={'show_id': show_id, 'song_id': song_id, 'position': 0})
    check('adiciona música ao setlist', st == 200, err)
    st, data, err = a.db('show_songs', select='id,position,song_id,note,songs(*)', filters=[{'col': 'show_id', 'op': 'eq', 'val': show_id}], order=[{'col': 'position'}])
    check('setlist traz a música embutida', st == 200 and data[0]['songs']['name'] == 'Música 1', (data, err))
    row_id = data[0]['id']
    st, _, err = a.db('show_songs', 'update', values={'note': '  Neste momento   cumprimentar o público '}, filters=[{'col': 'id', 'op': 'eq', 'val': row_id}])
    st, data, err = a.db('show_songs', filters=[{'col': 'id', 'op': 'eq', 'val': row_id}])
    check('comentário do setlist salvo (espaços limpos)', st == 200 and data[0]['note'] == 'Neste momento cumprimentar o público', (data, err))
    st, _, err = a.db('show_songs', 'update', values={'note': 'x' * 301}, filters=[{'col': 'id', 'op': 'eq', 'val': row_id}])
    check('comentário longo demais é recusado', st == 400, err)
    st, _, err = a.db('show_songs', 'update', values={'note': '   '}, filters=[{'col': 'id', 'op': 'eq', 'val': row_id}])
    st, data, err = a.db('show_songs', filters=[{'col': 'id', 'op': 'eq', 'val': row_id}])
    check('comentário vazio vira nulo', data[0]['note'] is None, data)
    st, data, err = b.db('show_songs', select='id,position,song_id,songs(*)', filters=[{'col': 'show_id', 'op': 'eq', 'val': show_id}])
    check('B não vê o setlist de A', data == [], data)

    # --- convite
    st, code, err = a.rpc('create_invite_code', p_band_id=band_id)
    check('gera código de convite', st == 200 and isinstance(code, str) and len(code) == 6, err)
    st, data, err = b.rpc('join_band_with_code', p_code=' ' + code.lower() + ' ')
    check('B entra com o código (minúsculo e espaços)', st == 200 and data['id'] == band_id, err)
    st, data, err = b.db('songs', filters=[{'col': 'band_id', 'op': 'eq', 'val': band_id}])
    check('agora B vê as músicas', len(data) == 2, data)
    st, data, err = b.db('profiles', select='id,display_name')
    check('B vê o nome de A (colega de banda)', any(p['id'] == uid_a for p in data), data)
    st, data, err = b.rpc('join_band_with_code', p_code='ZZZZZZ')
    check('código inválido', st == 400 and 'inválido' in err['message'], err)

    # --- arquivos
    pdf = b'%PDF-1.4 teste GigTrack ' + tag.encode()
    path = band_id + '/sheets/' + rnd(10) + '.pdf'
    st, data, err = a.upload(path, pdf, 'partitura.pdf')
    check('upload de anexo', st == 200 and data['path'] == path, err)
    st, data, err = a.upload(path, pdf, 'partitura.pdf')
    check('não sobrescreve arquivo existente', st == 409, err)
    outsider = Client()
    oe = 'teste-c-%s@teste.local' % tag
    outsider.call('auth/signup', {'email': oe, 'password': 'senhaC123'})
    st, data, err = outsider.upload(band_id + '/sheets/' + rnd(10) + '.pdf', pdf, 'x.pdf')
    check('quem não é da banda não envia arquivo', st == 403, err)
    st, data, err = a.upload(band_id + '/../etc/passwd', pdf, 'x.pdf')
    check('caminho com ../ recusado', st == 400, err)
    st, data, err = a.db('songs', 'update', values={'sheet_path': path, 'sheet_name': 'partitura.pdf'}, filters=[{'col': 'id', 'op': 'eq', 'val': song_id}])
    check('liga o anexo à música', st == 200, err)
    st, data, err = a.db('songs', 'update', values={'sheet_path': str(uuid.uuid4()) + '/sheets/x.pdf'}, filters=[{'col': 'id', 'op': 'eq', 'val': song_id}])
    check('não aponta anexo de outra banda', st == 403, err)
    st, data, err = a.call('storage/sign', {'paths': [path], 'expiresIn': 120})
    url = data[0]['signedUrl'] if data else None
    check('gera link assinado', st == 200 and url, err)
    st, raw, hdr = anon.raw(url.split('?r=', 1)[1] if url else '', method='GET', headers={})
    check('link assinado abre sem login e devolve o arquivo', st == 200 and raw == pdf, (st, raw[:80]))
    check('arquivo vem com CSP sandbox e nosniff', 'sandbox' in hdr.get('Content-Security-Policy', '') and hdr.get('X-Content-Type-Options') == 'nosniff', hdr)
    st, raw, _ = anon.raw(url.split('?r=', 1)[1].replace('&s=', '&s=x'), method='GET', headers={})
    check('assinatura adulterada: 403', st == 403)
    st, data, err = outsider.call('storage/sign', {'paths': [path]})
    check('quem não é da banda não gera link', data and data[0]['signedUrl'] is None, data)

    # --- cópia e músicas públicas
    st, band2, err = b.rpc('create_band', p_name='Outra ' + tag)
    st, copy, err = b.rpc('copy_song_to_band', p_song_id=song_id, p_band_id=band2['id'])
    check('B copia música da banda comum para a dele (com comentário)', st == 200 and copy['copied_from'] == song_id and copy['comment'] == 'só nossa', err)
    dest = band2['id'] + '/sheets/' + rnd(8) + '-partitura.pdf'
    st, data, err = b.call('storage/copy', {'from': path, 'to': dest})
    check('copia o anexo para a outra banda', st == 200, err)
    admin.rpc('admin_set_approved', p_user_id=outsider.call('auth/session', method='GET')[1]['session']['user']['id'], p_approved=True)
    st, pubs, err = outsider.rpc('list_public_songs', p_query='música 1')
    hit = [p for p in (pubs or []) if p['id'] == song_id]
    check('busca pública (sem acento/maiúscula)', hit and hit[0]['has_chords'] is True and hit[0]['shared_by'] == 'Teste A ' + tag, (pubs, err))
    st, band3, err = outsider.rpc('create_band', p_name='C ' + tag)
    st, copy, err = outsider.rpc('copy_song_to_band', p_song_id=song_id, p_band_id=band3['id'])
    check('cópia de pública não leva comentário', st == 200 and copy['comment'] == '' and copy['sheet_path'] is None, err)
    st, data, err = outsider.call('storage/copy', {'from': path, 'to': band3['id'] + '/sheets/roubado.pdf'})
    check('não copia anexo de banda alheia', st == 403, err)
    st, copy, err = outsider.rpc('copy_song_to_band', p_song_id=copy['id'], p_band_id=band_id)
    check('não copia para banda da qual não participa', st == 403, err)

    # --- senhas, admin
    st, data, err = a.call('auth/password', {'password': 'senhaA123'})
    check('nova senha igual à atual recusada', st == 400 and 'diferente' in err['message'], err)
    st, data, err = a.call('auth/password', {'password': 'senhaA456'})
    check('troca a própria senha', st == 200, err)
    st, data, err = admin.rpc('admin_reset_password', p_user_id=uid_b, p_new_password='Temp-12345')
    check('admin redefine senha de B', st == 200, err)
    st, data, err = b.db('bands')
    check('sessões de B encerradas no reset', st == 401, err)
    b2 = Client()
    st, data, err = b2.call('auth/login', {'email': eb, 'password': 'Temp-12345'})
    st, prof, err = b2.db('profiles', filters=[{'col': 'id', 'op': 'eq', 'val': uid_b}])
    check('B entra com a temporária e precisa trocar', prof and prof[0]['must_change_password'] is True, (prof, err))
    st, data, err = b2.db('profiles', 'update', values={'must_change_password': True}, filters=[{'col': 'id', 'op': 'eq', 'val': uid_b}])
    check('usuário não liga must_change_password sozinho', st == 403, err)
    st, data, err = admin.rpc('admin_create_user', p_login='t' + tag, p_display_name='Novo', p_password='Senha-1234', p_admin=False)
    check('admin cria usuário por nome de usuário', st == 200 and len(data) == 36, err)
    nu = Client()
    st, data, err = nu.call('auth/login', {'email': 't' + tag, 'password': 'Senha-1234'})
    check('usuário criado entra só com o nome', st == 200 and data['user']['email'] == 't%s@gigtrack.com.br' % tag, err)
    st, data, err = admin.rpc('admin_create_user', p_login='t' + tag, p_display_name='', p_password='Senha-1234')
    check('usuário duplicado recusado', st == 400, err)
    st, data, err = admin.rpc('admin_set_admin', p_user_id=uid_a, p_admin=True)
    st, data, err = a.rpc('admin_set_approved', p_user_id=uid_b, p_approved=False)
    check('A (agora admin) bloqueia B', st == 200, err)
    st, data, err = b2.db('bands')
    check('B bloqueado perde a sessão', st == 401, err)
    b3 = Client()
    b3.call('auth/login', {'email': eb, 'password': 'Temp-12345'})
    st, data, err = b3.call('auth/resend-confirmation', {})
    check('conta bloqueada não se libera pela confirmação de e-mail', st == 400 and err['code'] == 'nao_aplicavel', err)
    st, data, err = a.rpc('admin_set_approved', p_user_id=uid_a, p_approved=False)
    check('admin não bloqueia a si mesmo', st == 400, err)
    st, admin_me, err = admin.call('auth/session', method='GET')
    st, data, err = admin.rpc('admin_set_admin', p_user_id=admin_me['session']['user']['id'], p_admin=False)
    check('admin não se remove do grupo', st == 400, err)
    admin.rpc('admin_set_admin', p_user_id=uid_a, p_admin=False)

    # --- esqueci minha senha (o e-mail em si é conferido no Mailpit da homologação)
    st, data, err = anon.call('auth/forgot', {'email': ea})
    check('esqueci a senha: resposta genérica para conta existente', st == 200 and data == {'sent': True}, err)
    st, data2, err = anon.call('auth/forgot', {'email': 'ninguem-%s@teste.local' % tag})
    check('esqueci a senha: mesma resposta para e-mail que não existe', st == 200 and data2 == data, err)
    st, data, err = anon.call('auth/forgot', {'email': 't' + tag})
    check('conta só com nome de usuário: orienta a falar com o admin', st == 400 and err['code'] == 'sem_email', err)
    st, data, err = anon.call('auth/reset', {'token': 'x' * 43, 'password': 'qualquer123'})
    check('link de redefinição inválido é recusado', st == 400 and err['code'] == 'link_invalido', err)
    st, data, err = admin.rpc('admin_test_email', p_to='nao-e-email')
    check('teste de e-mail recusa endereço inválido', st == 400, err)

    # --- força bruta
    bf = Client()
    codes = [bf.call('auth/login', {'email': 'ninguem-%s@teste.local' % tag, 'password': 'x'})[0] for _ in range(9)]
    check('login bloqueado após várias tentativas erradas', codes[-1] == 429, codes)

    # --- integrantes, instrumentos e escalação do show (2.4)
    F = lambda col, val: [{'col': col, 'op': 'eq', 'val': val}]
    st, n, err = a.rpc('add_default_instruments', p_band_id=band_id)
    check('instrumentos comuns criados', st == 200 and n == 9, (n, err))
    st, n, err = a.rpc('add_default_instruments', p_band_id=band_id)
    check('instrumentos comuns não duplicam', st == 200 and n == 0, (n, err))
    st, insts, err = a.db('instruments', filters=F('band_id', band_id), order=[{'col': 'name', 'asc': True}])
    byname = {i['name']: i['id'] for i in (insts or [])}
    check('lista instrumentos da banda', st == 200 and 'Guitarra base' in byname and 'Guitarra solo' in byname, (insts, err))
    st, data, err = a.db('instruments', 'insert', values={'band_id': band_id, 'name': '  Gaita   de  boca '}, returning=True, select='*')
    check('cria instrumento (espaços normalizados)', st == 200 and data[0]['name'] == 'Gaita de boca', (data, err))
    gaita = data[0]['id'] if data else None
    st, data, err = a.db('instruments', 'insert', values={'band_id': band_id, 'name': 'guitarra BASE'})
    check('instrumento com nome repetido é recusado', st == 400 and err['code'] == 'duplicado', err)
    st, data, err = a.db('instruments', 'update', values={'name': 'Voz'}, filters=F('id', gaita))
    check('renomear para nome já usado é recusado', st == 400 and err['code'] == 'duplicado', err)
    st, data, err = a.db('instruments', 'update', values={'name': 'Gaita'}, filters=F('id', gaita), returning=True, select='*')
    check('renomeia instrumento', st == 200 and data[0]['name'] == 'Gaita', (data, err))
    st, data, err = outsider.db('instruments', 'insert', values={'band_id': band_id, 'name': 'Intruso'})
    check('estranho não cria instrumento na banda', st == 403, err)
    st, data, err = outsider.db('instruments', filters=F('band_id', band_id))
    check('estranho não vê os instrumentos', st == 200 and data == [], data)

    st, marcio, err = a.rpc('save_musician', p_band_id=band_id, p_name='Marcio', p_instrument_ids=[byname['Guitarra base'], byname['Violão']])
    check('cadastra integrante com instrumentos', st == 200 and marcio and sorted(marcio['instrument_ids']) == sorted([byname['Guitarra base'], byname['Violão']]), (marcio, err))
    st, bruno, err = a.rpc('save_musician', p_band_id=band_id, p_name='Bruno', p_instrument_ids=[byname['Guitarra solo']])
    check('cadastra outro integrante', st == 200 and bruno['name'] == 'Bruno', err)
    st, data, err = a.rpc('save_musician', p_band_id=band_id, p_id=marcio['id'], p_name='Marcio S.', p_instrument_ids=[byname['Guitarra base']])
    check('edita integrante e troca os instrumentos', st == 200 and data['name'] == 'Marcio S.' and data['instrument_ids'] == [byname['Guitarra base']], (data, err))
    st, data, err = a.rpc('save_musician', p_band_id=band_id, p_name='  ', p_instrument_ids=[])
    check('integrante sem nome é recusado', st == 400, err)
    st, ob, err = outsider.rpc('create_band', p_name='Banda do estranho ' + tag)
    st, oi, err = outsider.db('instruments', 'insert', values={'band_id': ob['id'], 'name': 'Tuba'}, returning=True, select='*')
    tuba = oi[0]['id']
    st, data, err = a.rpc('save_musician', p_band_id=band_id, p_name='Zé', p_instrument_ids=[tuba])
    check('integrante não recebe instrumento de outra banda', st == 403, err)
    st, data, err = outsider.rpc('save_musician', p_band_id=band_id, p_name='Intruso', p_instrument_ids=[])
    check('estranho não cadastra integrante na banda', st == 403, err)
    st, data, err = a.db('musicians', 'insert', values={'band_id': band_id, 'name': 'direto'})
    check('integrante só entra pela função save_musician', st == 403, err)
    st, links, err = a.db('musician_instruments', select='musician_id,instrument_id')
    check('lista quem toca o quê', st == 200 and {'musician_id': bruno['id'], 'instrument_id': byname['Guitarra solo']} in links, (links, err))
    st, data, err = outsider.db('musician_instruments')
    check('estranho não vê quem toca o quê', st == 200 and data == [], data)

    st, data, err = a.db('show_lineup', 'insert', values=[
        {'show_id': show_id, 'instrument_id': byname['Guitarra base'], 'musician_id': marcio['id'], 'position': 0},
        {'show_id': show_id, 'instrument_id': byname['Guitarra solo'], 'musician_id': bruno['id'], 'position': 1},
        {'show_id': show_id, 'instrument_id': byname['Voz'], 'musician_id': None, 'position': 2}])
    check('monta a escalação do show (com função a definir)', st == 200, err)
    st, lineup, err = a.db('show_lineup', filters=F('show_id', show_id), order=[{'col': 'position', 'asc': True}])
    check('lê a escalação na ordem', st == 200 and [r['musician_id'] for r in lineup] == [marcio['id'], bruno['id'], None], (lineup, err))
    voz_row = lineup[2]['id']
    st, data, err = a.db('show_lineup', 'update', values={'musician_id': bruno['id']}, filters=F('id', voz_row), returning=True, select='*')
    check('escala alguém na função a definir', st == 200 and data[0]['musician_id'] == bruno['id'], (data, err))
    st, data, err = a.db('show_lineup', 'update', values={'instrument_id': tuba}, filters=F('id', voz_row))
    check('escalação não aceita instrumento de outra banda', st == 403, err)
    st, data, err = a.db('show_lineup', 'insert', values={'show_id': show_id, 'instrument_id': byname['Baixo'], 'musician_id': None, 'position': 3})
    check('insere função sem integrante', st == 200, err)
    st, data, err = outsider.db('show_lineup', 'insert', values={'show_id': show_id, 'instrument_id': tuba, 'musician_id': None})
    check('estranho não mexe na escalação', st == 403, err)
    st, data, err = outsider.db('show_lineup', filters=F('show_id', show_id))
    check('estranho não vê a escalação', st == 200 and data == [], data)
    st, data, err = a.db('musicians', 'delete', filters=F('id', bruno['id']))
    st2, lineup, _ = a.db('show_lineup', filters=F('show_id', show_id), order=[{'col': 'position', 'asc': True}])
    check('excluir integrante deixa a função "a definir"', st == 200 and len(lineup) == 4 and lineup[1]['musician_id'] is None, (err, lineup))
    st, data, err = a.db('instruments', 'delete', filters=F('id', byname['Baixo']))
    st2, lineup, _ = a.db('show_lineup', filters=F('show_id', show_id))
    check('excluir instrumento tira da escalação', st == 200 and len(lineup) == 3, lineup)
    st, data, err = outsider.db('bands', 'delete', filters=F('id', ob['id']))

    # --- membros e exclusão
    st, data, err = outsider.db('band_members', 'delete', filters=[{'col': 'band_id', 'op': 'eq', 'val': band_id}, {'col': 'user_id', 'op': 'eq', 'val': uid_a}])
    st2, data2, _ = a.db('band_members', filters=[{'col': 'band_id', 'op': 'eq', 'val': band_id}])
    check('estranho não remove membros', any(m['user_id'] == uid_a for m in data2), data2)
    st, data, err = a.db('band_members', 'delete', filters=[{'col': 'band_id', 'op': 'eq', 'val': band_id}, {'col': 'user_id', 'op': 'eq', 'val': uid_b}])
    st2, data2, _ = a.db('band_members', filters=[{'col': 'band_id', 'op': 'eq', 'val': band_id}])
    check('owner remove integrante', st == 200 and not any(m['user_id'] == uid_b for m in data2), data2)
    st, data, err = a.db('songs', 'delete', filters=[{'col': 'id', 'op': 'eq', 'val': song_id}])
    st2, data2, _ = a.db('show_songs', filters=[{'col': 'show_id', 'op': 'eq', 'val': show_id}])
    check('excluir música tira do setlist', st == 200 and data2 == [], data2)
    st, data, err = a.db('bands', 'delete', filters=[{'col': 'id', 'op': 'eq', 'val': band_id}])
    st2, data2, _ = a.db('bands', filters=[{'col': 'id', 'op': 'eq', 'val': band_id}])
    check('owner exclui a banda', st == 200 and data2 == [], (err, data2))
    st, raw, _ = anon.raw(url.split('?r=', 1)[1], method='GET', headers={})
    check('arquivos da banda excluída somem', st == 404, st)

    st, data, err = a.call('auth/logout', {})
    st, data, err = a.call('auth/session', method='GET')
    check('logout encerra a sessão', data['session'] is None, data)

    print('\n%d ok, %d falha(s)' % (passed, failed))
    sys.exit(1 if failed else 0)


if __name__ == '__main__':
    main()
