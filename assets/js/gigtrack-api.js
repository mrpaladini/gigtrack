/* GigTrack — cliente da API própria (PHP + MySQL).
 *
 * Interface usada pelo app.js e pelo cifra-ui.js:
 *   db.from('songs').select('*').eq('band_id', id).order('name')
 *   db.from('songs').insert(obj) / .update(obj).eq(...) / .delete().eq(...)   (+ .select().single())
 *   db.rpc('create_band', { p_name })
 *   db.auth.signInWithPassword / signUp / signOut / updateUser / getSession / onAuthStateChange
 *   db.storage.from('band-files').upload / createSignedUrl / copy
 * Toda resposta é { data, error } com error = { message, code } ou null.
 * O login fica num cookie HttpOnly (o JavaScript não vê o token).
 */
(function () {
  'use strict';

  function createClient(baseUrl) {
    var base = (baseUrl || '/api/').replace(/\/?$/, '/') + 'index.php?r=';
    var listeners = [];
    var session = null;
    var sessionLoaded = null;

    function emit(event, s) {
      listeners.slice().forEach(function (cb) { try { cb(event, s); } catch (e) { setTimeout(function () { throw e; }); } });
    }

    function netError(e) {
      return { data: null, error: { message: 'Sem conexão com o servidor. Verifique a internet e tente de novo.', code: 'rede', cause: String(e && e.message || e) } };
    }

    async function request(route, body, opts) {
      opts = opts || {};
      var init = { method: opts.method || 'POST', credentials: 'same-origin', headers: { 'X-GigTrack': '1', 'Accept': 'application/json' } };
      if (opts.form) init.body = opts.form;
      else if (init.method === 'POST') { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body || {}); }
      var res;
      try { res = await fetch(base + route, init); } catch (e) { return netError(e); }
      var json = null;
      try { json = await res.json(); } catch (e) {
        return { data: null, error: { message: 'Resposta inválida do servidor (HTTP ' + res.status + ').', code: 'http_' + res.status } };
      }
      if (json && json.error && json.error.code === 'sem_sessao' && session) {
        session = null;
        emit('SIGNED_OUT', null);
      }
      return { data: json ? json.data : null, error: json ? json.error : null };
    }

    /* ------------------------------------------------------------ consultas */
    function Query(table) {
      this.q = { table: table, op: 'select', select: '*', filters: [], order: [], returning: false };
      this.mode = 'many';
      this._promise = null;
    }
    Query.prototype.select = function (cols) {
      if (this.q.op === 'select') this.q.select = cols || '*';
      else { this.q.returning = true; this.q.select = cols || '*'; }
      return this;
    };
    Query.prototype.insert = function (values) { this.q.op = 'insert'; this.q.values = values; return this; };
    Query.prototype.update = function (values) { this.q.op = 'update'; this.q.values = values; return this; };
    Query.prototype.delete = function () { this.q.op = 'delete'; return this; };
    Query.prototype.eq = function (col, val) { this.q.filters.push({ col: col, op: 'eq', val: val }); return this; };
    Query.prototype.order = function (col, o) {
      o = o || {};
      this.q.order.push({ col: col, asc: o.ascending !== false, nullsFirst: (o.nullsFirst === undefined ? null : !!o.nullsFirst) });
      return this;
    };
    Query.prototype.limit = function (n) { this.q.limit = n; return this; };
    Query.prototype.single = function () { this.mode = 'single'; return this; };
    Query.prototype.maybeSingle = function () { this.mode = 'maybe'; return this; };
    Query.prototype._run = async function () {
      var r = await request('db', this.q);
      if (r.error) return r;
      var data = r.data;
      if (this.mode !== 'many' && Array.isArray(data)) {
        if (data.length > 1) return { data: null, error: { message: 'Mais de um registro encontrado.', code: 'varios' } };
        if (!data.length) {
          if (this.mode === 'single') return { data: null, error: { message: 'Registro não encontrado.', code: 'nao_encontrado' } };
          data = null;
        } else data = data[0];
      }
      return { data: data, error: null };
    };
    Query.prototype.then = function (resolve, reject) {
      if (!this._promise) this._promise = this._run();
      return this._promise.then(resolve, reject);
    };

    /* ------------------------------------------------------------ auth */
    function loadSession() {
      if (!sessionLoaded) {
        sessionLoaded = request('auth/session', null, { method: 'GET' }).then(function (r) {
          session = (!r.error && r.data && r.data.session) || null;
          return session;
        });
      }
      return sessionLoaded;
    }

    var auth = {
      getSession: async function () {
        var s = await loadSession();
        return { data: { session: s }, error: null };
      },
      onAuthStateChange: function (cb) {
        listeners.push(cb);
        loadSession().then(function (s) { cb('INITIAL_SESSION', s); });
        return { data: { subscription: { unsubscribe: function () { listeners = listeners.filter(function (x) { return x !== cb; }); } } } };
      },
      signInWithPassword: async function (cred) {
        var r = await request('auth/login', { email: cred.email, password: cred.password });
        if (r.error) return { data: { user: null, session: null }, error: r.error };
        session = r.data.session; sessionLoaded = Promise.resolve(session);
        emit('SIGNED_IN', session);
        return { data: r.data, error: null };
      },
      signUp: async function (cred) {
        var meta = (cred.options && cred.options.data) || {};
        var r = await request('auth/signup', { email: cred.email, password: cred.password, display_name: meta.display_name || '' });
        if (r.error) return { data: { user: null, session: null }, error: r.error };
        session = r.data.session; sessionLoaded = Promise.resolve(session);
        if (session) emit('SIGNED_IN', session);
        return { data: r.data, error: null };
      },
      signOut: async function () {
        var r = await request('auth/logout', {});
        session = null; sessionLoaded = Promise.resolve(null);
        emit('SIGNED_OUT', null);
        return { error: r.error && r.error.code !== 'rede' ? r.error : null };
      },
      /** Confirma o e-mail pelo token do link (libera a conta). Não precisa estar logado. */
      confirmEmail: function (token) { return request('auth/confirm', { token: token }); },
      /** Reenvia o e-mail de confirmação para a conta logada. */
      resendConfirmation: function () { return request('auth/resend-confirmation', {}); },
      /** Pede o link de "esqueci minha senha" por e-mail. */
      requestPasswordReset: function (email) { return request('auth/forgot', { email: email }); },
      /** Cria a senha nova a partir do token do link. */
      resetPassword: function (token, password) { return request('auth/reset', { token: token, password: password }); },
      updateUser: async function (attrs) {
        if (!attrs || !attrs.password) return { data: null, error: { message: 'Nada para alterar.', code: 'valor_invalido' } };
        return request('auth/password', { password: attrs.password });
      }
    };

    /* ------------------------------------------------------------ arquivos */
    function bucket() {
      return {
        upload: async function (path, file) {
          var fd = new FormData();
          fd.append('path', path);
          fd.append('file', file, file.name || 'arquivo');
          return request('storage/upload', null, { form: fd });
        },
        copy: function (from, to) { return request('storage/copy', { from: from, to: to }); },
        createSignedUrl: async function (path, expiresIn) {
          var r = await request('storage/sign', { paths: [path], expiresIn: expiresIn });
          if (r.error) return r;
          var item = r.data && r.data[0];
          if (!item || !item.signedUrl) return { data: null, error: { message: (item && item.error) || 'Sem acesso a esse arquivo.', code: 'proibido' } };
          return { data: { signedUrl: item.signedUrl }, error: null };
        },
        createSignedUrls: function (paths, expiresIn) { return request('storage/sign', { paths: paths, expiresIn: expiresIn }); }
      };
    }

    return {
      from: function (table) { return new Query(table); },
      rpc: function (name, params) { return request('rpc/' + encodeURIComponent(name), params || {}); },
      auth: auth,
      storage: { from: bucket }
    };
  }

  window.GigTrackAPI = { createClient: createClient };
})();
