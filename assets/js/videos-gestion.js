/**
 * Pestaña Vídeos › Gestionar (cuentas de Comunicación y administradores).
 *
 * - Eventos: every event (drafts, published, hidden) with its warnings.
 * - Vídeos subidos: latest uploads of the channel without an event → create the
 *   event (the unlisted playlist is created on YouTube) or add them to one.
 * - Importar listas: playlists of the channel that are not events yet (the old ones).
 * - Editor of an event: name, date, order, course and detail of each video, names
 *   on YouTube, publish / schedule / withdraw and announce it in the class spaces.
 */
(function () {
    'use strict';

    var datosEl = document.getElementById('ap-videos-data');
    var root = document.getElementById('ap-videos-gestion');
    var visor = document.getElementById('ap-videos-visor');
    if (!datosEl || !root || !window.AreaProfesoresData) { return; }
    var D = JSON.parse(datosEl.textContent);
    var AJAX = window.AreaProfesoresData.ajax_url;
    var NONCE = window.AreaProfesoresData.nonce;
    var cambios = false; // something changed: reload the viewer when going back to "Ver"

    /* ------------------------------------------------------------ utilidades */

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined && text !== null) { n.textContent = text; }
        return n;
    }
    function btn(text, cls, fn) {
        var b = el('button', cls || 'ap-btn ap-btn-sm ap-btn-outline', text);
        b.type = 'button';
        if (fn) { b.addEventListener('click', fn); }
        return b;
    }
    function campo(label, input, ancho) {
        var l = el('label', 'vg-campo' + (ancho ? ' is-ancho' : ''));
        l.appendChild(el('span', '', label));
        l.appendChild(input);
        return l;
    }
    function input(type, value, attrs) {
        var i = el(type === 'textarea' ? 'textarea' : 'input');
        if (type !== 'textarea') { i.type = type; }
        i.value = value || '';
        Object.keys(attrs || {}).forEach(function (k) { i.setAttribute(k, attrs[k]); });
        return i;
    }
    function selectCategoria(valor) {
        var s = el('select');
        s.appendChild(new Option('—', ''));
        (D.categorias || []).forEach(function (c) { s.appendChild(new Option(c, c, false, c === valor)); });
        if (valor && D.categorias.indexOf(valor) === -1) { s.appendChild(new Option(valor, valor, true, true)); }
        return s;
    }
    function selectCurso(valor) {
        var s = el('select');
        s.appendChild(new Option('— Curso —', ''));
        Object.keys(D.cursos).forEach(function (g) {
            var og = el('optgroup');
            og.label = g;
            Object.keys(D.cursos[g]).forEach(function (k) { og.appendChild(new Option(D.cursos[g][k], k, false, k === valor)); });
            s.appendChild(og);
        });
        s.value = valor || '';
        return s;
    }
    function cursoLabel(k) {
        var out = '';
        Object.keys(D.cursos).forEach(function (g) {
            if (D.cursos[g][k] !== undefined) { out = D.cursos[g][k].replace(/ \(todos los grupos\)$/, '').replace(/^Toda /, ''); }
        });
        return out;
    }
    function nombreYT(ev, curso, detalle) {
        if (!curso && !detalle) { return ''; }
        var t = String(D.plantilla || '{evento} · {curso} · {detalle}')
            .replace('{evento}', ev.titulo)
            .replace('{curso}', curso ? cursoLabel(curso) : '')
            .replace('{detalle}', detalle || '')
            .replace('{fecha}', ev.fecha ? ev.fecha.split('-').reverse().join('/') : '');
        return t.replace(/(\s*·\s*){2,}/g, ' · ').replace(/^(\s*[·|\-–]\s*)+|(\s*[·|\-–]\s*)+$/g, '').trim().slice(0, 100);
    }
    var PRIV = { 'public': 'Público', 'unlisted': 'Oculto', 'private': 'Privado', 'deleted': 'Borrado', 'borrada': 'Borrada' };
    var ESTADO = { publicado: 'Publicado', borrador: 'Borrador', oculto: 'Retirado', programado: 'Programado' };
    function badge(text, cls) { return el('span', 'vg-badge ' + (cls || ''), text); }

    function api(op, datos) {
        var fd = new FormData();
        fd.append('action', 'ap_videos');
        fd.append('nonce', NONCE);
        fd.append('op', op);
        Object.keys(datos || {}).forEach(function (k) {
            var v = datos[k];
            if (Array.isArray(v)) {
                v.forEach(function (x) { fd.append(k + '[]', x); });
            } else if (v && typeof v === 'object') {
                Object.keys(v).forEach(function (a) {
                    Object.keys(v[a]).forEach(function (b) { fd.append(k + '[' + a + '][' + b + ']', v[a][b]); });
                });
            } else if (v !== undefined && v !== null) {
                fd.append(k, v);
            }
        });
        return fetch(AJAX, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || 'Error'); }
                return j.data;
            });
    }

    var aviso = el('div');
    function mensaje(tipo, texto) {
        aviso.innerHTML = '';
        if (!texto) { return; }
        var m = el('div', 'vg-aviso ' + tipo, texto);
        aviso.appendChild(m);
        aviso.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
    function ocupado(b, texto) {
        if (!b) { return function () {}; }
        var antes = b.textContent;
        b.disabled = true;
        b.textContent = texto || 'Un momento…';
        return function () { b.disabled = false; b.textContent = antes; };
    }

    /* ------------------------------------------------------------ estructura */

    var tabs = el('div', 'vg-tabs');
    var cuerpo = el('div');
    var secciones = {};
    [['eventos', 'Eventos'], ['subidas', 'Vídeos subidos sin evento'], ['importar', 'Importar listas del canal']].forEach(function (t) {
        var b = btn(t[1], 'vg-tab', function () { ir(t[0]); });
        b.dataset.t = t[0];
        tabs.appendChild(b);
    });
    root.appendChild(tabs);
    root.appendChild(aviso);
    root.appendChild(cuerpo);
    if (!D.conectado) {
        var nc = el('div', 'vg-aviso info');
        nc.appendChild(document.createTextNode('El canal de YouTube no está conectado: se pueden añadir listas pegando su dirección, pero no ver los vídeos subidos, crear listas ni comprobar los avisos. '));
        if (D.conexiones) {
            var a = el('a', '', 'Conectarlo en Conexiones › YouTube');
            a.href = D.conexiones;
            nc.appendChild(a);
        } else {
            nc.appendChild(document.createTextNode('Pide a un administrador que lo conecte (Área Profesores › Conexiones › YouTube).'));
        }
        root.insertBefore(nc, tabs);
    }

    var actual = '';
    function ir(t, extra) {
        actual = t;
        tabs.querySelectorAll('.vg-tab').forEach(function (b) { b.classList.toggle('is-on', b.dataset.t === t); });
        mensaje('', '');
        cuerpo.innerHTML = '';
        cuerpo.appendChild(el('p', 'vg-cargando', 'Cargando…'));
        if (t === 'eventos') { pintarEventos(); }
        if (t === 'subidas') { pintarSubidas(extra || null, false); }
        if (t === 'importar') { pintarImportar(); }
        if (t === 'editar') { pintarEditor(extra); }
    }

    // "Ver" / "Gestionar".
    document.querySelectorAll('[data-vg-modo]').forEach(function (b) {
        b.addEventListener('click', function () {
            var g = b.getAttribute('data-vg-modo') === 'gestionar';
            document.querySelectorAll('[data-vg-modo]').forEach(function (x) {
                var on = x === b;
                x.classList.toggle('ap-btn-primary', on);
                x.classList.toggle('ap-btn-outline', !on);
            });
            if (!g && cambios) {
                // Show the families' view with the latest changes.
                window.location.hash = 'videos';
                window.location.reload();
                return;
            }
            visor.hidden = g;
            root.hidden = !g;
            if (g && !actual) { ir('eventos'); }
        });
    });

    /* ------------------------------------------------------------ eventos */

    function pintarEventos() {
        api('panel').then(function (r) {
            cuerpo.innerHTML = '';
            var cab = el('div', 'vg-acciones');
            if (D.conectado) {
                cab.appendChild(btn('+ Nuevo evento con los vídeos subidos', 'ap-btn ap-btn-sm ap-btn-primary', function () { ir('subidas'); }));
            }
            cab.appendChild(btn('Añadir una lista de YouTube', 'ap-btn ap-btn-sm ap-btn-outline', function () { ir('importar'); }));
            cuerpo.appendChild(cab);
            if (!r.eventos.length) {
                cuerpo.appendChild(el('p', 'vg-sub', 'Todavía no hay eventos. Crea el primero con los vídeos subidos o importa las listas antiguas del canal.'));
                return;
            }
            var lista = el('div', 'vg-lista-ev');
            r.eventos.forEach(function (e) {
                var f = el('div', 'vg-ev');
                var th = el('span', 'vv-thumb');
                if (e.miniatura) { var img = el('img'); img.src = e.miniatura; img.alt = ''; img.loading = 'lazy'; th.appendChild(img); }
                f.appendChild(th);
                var info = el('div');
                info.appendChild(el('div', 'vg-ev-t', e.titulo));
                var m = el('div', 'vg-ev-m');
                m.appendChild(badge(ESTADO[e.estado] || e.estado, 'is-' + e.estado));
                m.appendChild(document.createTextNode(' ' + [e.fecha_label, e.total + (e.total === 1 ? ' vídeo' : ' vídeos'), e.estado === 'publicado' ? e.vistas + (e.vistas === 1 ? ' familia lo ha abierto' : ' familias lo han abierto') : ''].filter(Boolean).join(' · ')));
                if (e.problemas.length) {
                    m.appendChild(document.createTextNode(' '));
                    m.appendChild(badge('⚠ ' + e.problemas.length + (e.problemas.length === 1 ? ' aviso' : ' avisos'), 'is-problema'));
                }
                info.appendChild(m);
                f.appendChild(info);
                f.appendChild(btn('Editar', 'ap-btn ap-btn-sm ap-btn-outline', function () { ir('editar', e.id); }));
                lista.appendChild(f);
            });
            cuerpo.appendChild(lista);
        }).catch(function (err) { cuerpo.innerHTML = ''; mensaje('error', err.message); });
    }

    /* ------------------------------------------------------------ vídeos subidos */

    /**
     * @param destino event id to add the videos to (null = new event)
     */
    function pintarSubidas(destino, refrescar) {
        api('subidas', { refrescar: refrescar ? 1 : '' }).then(function (r) {
            cuerpo.innerHTML = '';
            var cab = el('div', 'vg-acciones');
            cab.appendChild(btn('↻ Volver a mirar en YouTube', 'ap-btn ap-btn-sm ap-btn-outline', function () { cuerpo.innerHTML = ''; cuerpo.appendChild(el('p', 'vg-cargando', 'Cargando…')); pintarSubidas(destino, true); }));
            if (r.descartados) {
                cab.appendChild(btn('Volver a mostrar los ' + r.descartados + ' descartados', 'ap-btn ap-btn-sm ap-btn-outline', function () {
                    api('descartar', { tipo: 'video', restaurar: 1 }).then(function () { pintarSubidas(destino, false); });
                }));
            }
            cuerpo.appendChild(cab);
            cuerpo.appendChild(el('p', 'vg-sub', 'Últimos vídeos subidos al canal que todavía no están en ningún evento. Marca los del evento (en el orden en que los marques quedarán en la lista; luego se puede cambiar).'));
            if (!r.videos.length) {
                cuerpo.appendChild(el('p', 'vg-sub', 'No hay vídeos nuevos: todos los subidos están ya en algún evento (o descartados).'));
                return;
            }
            var orden = [];
            var grid = el('div', 'vg-grid');
            var cuenta = el('strong');
            function actualizar() {
                cuenta.textContent = orden.length ? orden.length + (orden.length === 1 ? ' vídeo elegido' : ' vídeos elegidos') : 'Ningún vídeo elegido';
                crear.disabled = !orden.length;
                desc.disabled = !orden.length;
            }
            r.videos.forEach(function (v) {
                var l = el('label', 'vg-sel');
                var c = el('input');
                c.type = 'checkbox';
                c.addEventListener('change', function () {
                    var i = orden.indexOf(v.video_id);
                    if (c.checked && i === -1) { orden.push(v.video_id); }
                    if (!c.checked && i !== -1) { orden.splice(i, 1); }
                    l.classList.toggle('is-on', c.checked);
                    actualizar();
                });
                l.appendChild(c);
                var th = el('span', 'vv-thumb');
                var img = el('img'); img.src = v.miniatura; img.alt = ''; img.loading = 'lazy';
                th.appendChild(img);
                if (v.duracion) { th.appendChild(el('span', 'vv-dur', window.VideosVisor.duracion(v.duracion))); }
                l.appendChild(th);
                l.appendChild(el('span', 'vg-sel-t', v.titulo));
                var m = el('span', 'vg-sel-m', (v.subido || '').slice(0, 10).split('-').reverse().join('/') + ' ');
                m.appendChild(badge(PRIV[v.privacidad] || v.privacidad, 'is-' + v.privacidad));
                if (v.curso_label) { m.appendChild(document.createTextNode(' ' + v.curso_label)); }
                if (!v.procesado) { m.appendChild(document.createTextNode(' · procesándose')); }
                l.appendChild(m);
                grid.appendChild(l);
            });
            cuerpo.appendChild(grid);

            // Bottom bar: new event / add to an event.
            var barra = el('div', 'vg-barra');
            barra.appendChild(cuenta);
            var dest = el('select');
            dest.appendChild(new Option('Crear un evento nuevo', ''));
            var titulo = input('text', '', { maxlength: 150, placeholder: 'Ej.: Festival de Navidad 2025' });
            var fecha = input('date', D.hoy);
            var cat = selectCategoria('');
            var cTitulo = campo('Nombre del evento', titulo, true);
            var cFecha = campo('Fecha', fecha);
            var cCat = campo('Categoría', cat);
            api('panel').then(function (p) {
                p.eventos.forEach(function (e) {
                    if (e.playlist_id) { dest.appendChild(new Option('Añadir a: ' + e.titulo, e.id, false, String(e.id) === String(destino))); }
                });
                cambiarDestino();
            });
            function cambiarDestino() {
                var nuevo = !dest.value;
                cTitulo.hidden = !nuevo; cFecha.hidden = !nuevo; cCat.hidden = !nuevo;
                crear.textContent = nuevo ? 'Crear el evento' : 'Añadir al evento';
            }
            dest.addEventListener('change', cambiarDestino);
            barra.appendChild(campo('¿Dónde?', dest));
            barra.appendChild(cTitulo);
            barra.appendChild(cFecha);
            barra.appendChild(cCat);
            var crear = btn('Crear el evento', 'ap-btn ap-btn-primary', function () {
                if (!dest.value && !titulo.value.trim()) { mensaje('error', 'Escribe el nombre del evento.'); titulo.focus(); return; }
                var listo = ocupado(crear, 'Creando la lista en YouTube…');
                var p = dest.value
                    ? api('anadir', { evento: dest.value, videos: orden })
                    : api('crear', { titulo: titulo.value.trim(), fecha: fecha.value, categoria: cat.value, videos: orden });
                p.then(function (r2) {
                    cambios = true;
                    ir('editar', r2.evento.id);
                    setTimeout(function () {
                        mensaje(r2.aviso ? 'error' : 'ok', r2.aviso || 'Hecho. Ahora marca el curso de cada vídeo, revisa el orden y publícalo.');
                    }, 400);
                }).catch(function (err) { listo(); mensaje('error', err.message); });
            });
            var desc = btn('No son de un evento (descartar)', 'ap-btn ap-btn-sm ap-btn-outline', function () {
                if (!window.confirm('Estos vídeos dejarán de salir aquí (siguen en el canal). ¿Continuar?')) { return; }
                api('descartar', { tipo: 'video', ids: orden }).then(function () { pintarSubidas(destino, false); });
            });
            barra.appendChild(crear);
            barra.appendChild(desc);
            cuerpo.appendChild(barra);
            actualizar();
        }).catch(function (err) { cuerpo.innerHTML = ''; mensaje('error', err.message); });
    }

    /* ------------------------------------------------------------ importar */

    function pintarImportar() {
        cuerpo.innerHTML = '';
        // Paste the address of a playlist.
        var caja = el('div', 'vg-barra');
        caja.style.position = 'static';
        var url = input('text', '', { placeholder: 'https://www.youtube.com/playlist?list=…' });
        var tit = input('text', '', { placeholder: D.conectado ? '(el de la lista)' : 'Nombre del evento' });
        var fe = input('date', D.hoy);
        var pub = el('input'); pub.type = 'checkbox'; pub.checked = true;
        var lp = el('label', 'vg-campo'); lp.appendChild(el('span', '', 'Publicar ya')); lp.appendChild(pub);
        caja.appendChild(campo('Dirección de una lista de YouTube', url, true));
        caja.appendChild(campo('Nombre del evento', tit));
        caja.appendChild(campo('Fecha', fe));
        caja.appendChild(lp);
        var bi = btn('Añadir', 'ap-btn ap-btn-primary', function () {
            var listo = ocupado(bi);
            api('importar', { lista: url.value, titulo: tit.value, fecha: fe.value, publicar: pub.checked ? 1 : '' }).then(function (r) {
                cambios = true;
                ir('editar', r.evento.id);
                setTimeout(function () { mensaje(r.aviso ? 'error' : 'ok', r.aviso || 'Lista añadida. Revisa el curso de cada vídeo.'); }, 400);
            }).catch(function (err) { listo(); mensaje('error', err.message); });
        });
        caja.appendChild(bi);
        cuerpo.appendChild(caja);

        if (!D.conectado) { return; }
        var zona = el('div');
        zona.appendChild(el('p', 'vg-cargando', 'Leyendo las listas del canal…'));
        cuerpo.appendChild(el('h3', 'vv-h3', 'Listas del canal que todavía no están en los vídeos'));
        cuerpo.appendChild(el('p', 'vg-sub', 'Para traer las listas de la web antigua: marca las que son de eventos e impórtalas. La fecha del evento es la de creación de la lista (se puede cambiar después). Las que no son de eventos, márcalas como «No es de eventos» y dejarán de salir.'));
        cuerpo.appendChild(zona);
        api('listas').then(function (r) {
            zona.innerHTML = '';
            var desc = r.listas.filter(function (l) { return l.descartada; }).length;
            var verDesc = false;
            var tabla = el('table', 'vg-listas');
            var acciones = el('div', 'vg-acciones');
            var pubTodas = el('input'); pubTodas.type = 'checkbox'; pubTodas.checked = true;
            var lpt = el('label'); lpt.appendChild(pubTodas); lpt.appendChild(document.createTextNode(' Publicarlas ya en el Área Familias (ya las veían en la web antigua)'));
            var bImp = btn('Importar las marcadas', 'ap-btn ap-btn-sm ap-btn-primary', importar);
            var bDesc = btn('Marcar como «No es de eventos»', 'ap-btn ap-btn-sm ap-btn-outline', function () {
                var ids = marcadas().map(function (l) { return l.id; });
                if (!ids.length) { return; }
                api('descartar', { tipo: 'lista', ids: ids }).then(pintarImportar);
            });
            acciones.appendChild(bImp);
            acciones.appendChild(bDesc);
            acciones.appendChild(lpt);
            if (desc) {
                acciones.appendChild(btn('Ver también las ' + desc + ' que no son de eventos', 'ap-btn ap-btn-sm ap-btn-outline', function (ev) {
                    verDesc = !verDesc;
                    ev.target.textContent = verDesc ? 'Ocultar las que no son de eventos' : 'Ver también las ' + desc + ' que no son de eventos';
                    pintarTabla();
                }));
            }
            zona.appendChild(acciones);
            zona.appendChild(tabla);
            var checks = [];
            function marcadas() {
                return checks.filter(function (c) { return c.box.checked; }).map(function (c) { return c.l; });
            }
            function pintarTabla() {
                tabla.innerHTML = '';
                checks = [];
                var head = el('tr');
                var todas = el('input'); todas.type = 'checkbox';
                todas.addEventListener('change', function () { checks.forEach(function (c) { c.box.checked = todas.checked; }); });
                var th0 = el('th'); th0.appendChild(todas); head.appendChild(th0);
                ['', 'Lista', 'Vídeos', 'Creada', 'En YouTube'].forEach(function (h) { head.appendChild(el('th', '', h)); });
                tabla.appendChild(head);
                var n = 0;
                r.listas.forEach(function (l) {
                    if (l.descartada && !verDesc) { return; }
                    n++;
                    var tr = el('tr', l.descartada ? 'is-desc' : '');
                    var box = el('input'); box.type = 'checkbox';
                    checks.push({ box: box, l: l });
                    var td = el('td'); td.appendChild(box); tr.appendChild(td);
                    var ti = el('td'); if (l.miniatura) { var img = el('img'); img.src = l.miniatura; img.alt = ''; img.loading = 'lazy'; ti.appendChild(img); } tr.appendChild(ti);
                    tr.appendChild(el('td', '', l.titulo));
                    tr.appendChild(el('td', '', String(l.total)));
                    tr.appendChild(el('td', '', (l.fecha_dia || '').split('-').reverse().join('/')));
                    var tp = el('td'); tp.appendChild(badge(PRIV[l.privacidad] || l.privacidad, 'is-' + l.privacidad)); tr.appendChild(tp);
                    tabla.appendChild(tr);
                });
                if (!n) {
                    var tr0 = el('tr'); var td0 = el('td', '', 'No queda ninguna lista por importar.'); td0.colSpan = 6; tr0.appendChild(td0); tabla.appendChild(tr0);
                }
            }
            function importar() {
                var ls = marcadas();
                if (!ls.length) { mensaje('error', 'Marca las listas que quieres importar.'); return; }
                var listo = ocupado(bImp, 'Importando…');
                var hechas = 0, fallos = [];
                var siguiente = function () {
                    if (!ls.length) {
                        listo();
                        cambios = true;
                        mensaje(fallos.length ? 'error' : 'ok', hechas + ' listas importadas.' + (fallos.length ? ' Con problemas: ' + fallos.join(' · ') : ' Revisa en «Eventos» el curso de cada vídeo (se ha adivinado por el título cuando se podía).'));
                        api('listas').then(function (r2) { r = r2; pintarTabla(); });
                        return;
                    }
                    var l = ls.shift();
                    bImp.textContent = 'Importando… (' + (hechas + fallos.length + 1) + ')';
                    api('importar', { lista: l.id, fecha: l.fecha_dia, publicar: pubTodas.checked ? 1 : '' })
                        .then(function (x) { hechas++; if (x.aviso) { fallos.push(l.titulo + ': ' + x.aviso); } })
                        .catch(function (err) { fallos.push(l.titulo + ': ' + err.message); })
                        .then(siguiente);
                };
                siguiente();
            }
            pintarTabla();
        }).catch(function (err) { zona.innerHTML = ''; mensaje('error', err.message); });
    }

    /* ------------------------------------------------------------ editor */

    function pintarEditor(id) {
        tabs.querySelectorAll('.vg-tab').forEach(function (b) { b.classList.remove('is-on'); });
        api('evento', { evento: id }).then(function (r) { editor(r.evento); })
            .catch(function (err) { cuerpo.innerHTML = ''; mensaje('error', err.message); });
    }

    function editor(ev) {
        cuerpo.innerHTML = '';
        var hecho = function (r) {
            cambios = true;
            if (r.evento) { editor(r.evento); }
            mensaje(r.aviso ? 'error' : 'ok', r.aviso ? (r.mensaje ? r.mensaje + ' ' : '') + r.aviso : (r.mensaje || 'Hecho.'));
            return r;
        };
        var fallo = function (listo) { return function (err) { if (listo) { listo(); } mensaje('error', err.message); }; };

        cuerpo.appendChild(btn('← Todos los eventos', 'vv-volver', function () { ir('eventos'); }));

        // State.
        var est = el('p', 'vg-sub');
        est.appendChild(badge(ESTADO[ev.estado] || ev.estado, 'is-' + ev.estado));
        var txt = '';
        if (ev.estado === 'publicado') { txt = ' Lo ven las familias desde el ' + (ev.publicado || '').slice(0, 10).split('-').reverse().join('/') + ' · ' + ev.vistas + (ev.vistas === 1 ? ' familia lo ha abierto.' : ' familias lo han abierto.'); }
        if (ev.estado === 'programado') { txt = ' Las familias lo verán desde el ' + ev.publicar_en.slice(0, 16).replace(/(\d+)-(\d+)-(\d+) /, '$3/$2/$1 a las ') + '.'; }
        if (ev.estado === 'borrador') { txt = ' Todavía no lo ven las familias.'; }
        if (ev.estado === 'oculto') { txt = ' Retirado: no lo ven las familias.'; }
        est.appendChild(document.createTextNode(txt));
        if (ev.playlist_id) {
            est.appendChild(document.createTextNode(' Lista en YouTube: '));
            est.appendChild(badge(PRIV[ev.privacidad] || ev.privacidad || '?', 'is-' + ev.privacidad));
            var ay = el('a', '', ' abrir ↗');
            ay.href = 'https://www.youtube.com/playlist?list=' + encodeURIComponent(ev.playlist_id);
            ay.target = '_blank'; ay.rel = 'noopener';
            est.appendChild(ay);
        }
        cuerpo.appendChild(est);

        // Problems with their fix.
        if (ev.problemas.length) {
            var pr = el('div', 'vg-problemas');
            pr.appendChild(el('strong', '', '⚠ Hay que revisar:'));
            var ul = el('ul');
            ev.problemas.forEach(function (p) {
                var li = el('li', '', p.texto);
                if (p.arreglo) {
                    var b = btn(p.arreglo === 'quitar_video' ? 'Quitarlo de la lista' : 'Arreglar: pasar a oculto', 'vg-mini-btn', function () {
                        var listo = ocupado(b);
                        api(p.arreglo, { evento: ev.id, video: p.video }).then(hecho).catch(fallo(listo));
                    });
                    li.appendChild(b);
                }
                ul.appendChild(li);
            });
            pr.appendChild(ul);
            cuerpo.appendChild(pr);
        }

        // Event details.
        var cab = el('div', 'vg-ed-cab');
        var titulo = input('text', ev.titulo, { maxlength: 150 });
        var fecha = input('date', ev.fecha);
        var cat = selectCategoria(ev.categoria);
        var descr = input('textarea', ev.descripcion, { rows: 2, placeholder: 'Opcional: lo ven las familias debajo del título' });
        cab.appendChild(campo('Nombre del evento', titulo, true));
        cab.appendChild(campo('Fecha', fecha));
        cab.appendChild(campo('Categoría', cat));
        cuerpo.appendChild(cab);
        var cd = campo('Descripción', descr, true);
        cd.style.marginBottom = '14px';
        cuerpo.appendChild(cd);

        // Actions.
        var acc = el('div', 'vg-acciones');
        var bGuardar = btn('Guardar', 'ap-btn ap-btn-sm ap-btn-primary', function () { guardar(); });
        acc.appendChild(bGuardar);
        if (ev.estado !== 'publicado') {
            var bPub = btn('Guardar y publicar ya', 'ap-btn ap-btn-sm ap-btn-primary', function () {
                guardar().then(function () {
                    var listo = ocupado(bPub);
                    api('publicar', { evento: ev.id }).then(function (r) { hecho(r); ofrecerAnuncio(r.comunicado); }).catch(fallo(listo));
                });
            });
            acc.appendChild(bPub);
            acc.appendChild(btn('Programar…', 'ap-btn ap-btn-sm ap-btn-outline', function () {
                var cuando = window.prompt('¿Cuándo lo verán las familias? (día y hora: AAAA-MM-DD HH:MM)', D.hoy + ' 17:00');
                if (!cuando) { return; }
                guardar().then(function () {
                    api('publicar', { evento: ev.id, cuando: cuando }).then(function (r) { hecho(r); ofrecerAnuncio(r.comunicado); }).catch(fallo());
                });
            }));
        } else {
            acc.appendChild(btn('Anunciarlo en los espacios', 'ap-btn ap-btn-sm ap-btn-outline', function () {
                api('comunicado', { evento: ev.id }).then(function (r) { anunciar(r.comunicado); }).catch(fallo());
            }));
        }
        if (ev.estado === 'publicado' || ev.estado === 'programado') {
            acc.appendChild(btn('Retirar del Área Familias', 'ap-btn ap-btn-sm ap-btn-outline', function () {
                if (!window.confirm('Las familias dejarán de verlo (no se borra nada de YouTube). ¿Continuar?')) { return; }
                api('despublicar', { evento: ev.id }).then(hecho).catch(fallo());
            }));
        }
        if (D.conectado && ev.playlist_id) {
            acc.appendChild(btn('+ Añadir vídeos', 'ap-btn ap-btn-sm ap-btn-outline', function () { ir('subidas', ev.id); }));
            var bSync = btn('↻ Actualizar desde YouTube', 'ap-btn ap-btn-sm ap-btn-outline', function () {
                var listo = ocupado(bSync);
                api('sincronizar', { evento: ev.id }).then(hecho).catch(fallo(listo));
            });
            acc.appendChild(bSync);
            var bNom = btn('Poner los nombres en YouTube', 'ap-btn ap-btn-sm ap-btn-outline', function () {
                if (!window.confirm('Se guardan los cambios y se cambia en YouTube el nombre de la lista (por el del evento) y el de cada vídeo con curso o detalle (por el nombre en verde). ¿Continuar?')) { return; }
                guardar().then(function () {
                    var listo = ocupado(bNom, 'Cambiando nombres…');
                    api('nombres', { evento: ev.id }).then(hecho).catch(fallo(listo));
                });
            });
            acc.appendChild(bNom);
        }
        acc.appendChild(btn('Borrar el evento', 'ap-btn ap-btn-sm ap-btn-outline vg-peligro', function () {
            if (!window.confirm('Se borra el evento de la web (las familias dejan de verlo). La lista y los vídeos siguen en YouTube. ¿Borrar?')) { return; }
            api('borrar', { evento: ev.id }).then(function (r) { cambios = true; ir('eventos'); setTimeout(function () { mensaje('ok', r.mensaje); }, 300); }).catch(fallo());
        }));
        cuerpo.appendChild(acc);

        // Videos.
        cuerpo.appendChild(el('h3', 'vv-h3', ev.videos.length + (ev.videos.length === 1 ? ' vídeo' : ' vídeos')));
        if (ev.videos.length) {
            cuerpo.appendChild(el('p', 'vg-sub', 'Marca el curso de cada vídeo y, si quieres, un detalle (la canción, «Baile», «Entrega de orlas»…). Con eso cada familia ve primero las actuaciones de sus hijos y todos los vídeos se llaman igual. Ordena con las flechas.'));
        } else if (!ev.playlist_id) {
            cuerpo.appendChild(el('p', 'vg-sub', 'Este evento no tiene lista de YouTube.'));
        } else {
            cuerpo.appendChild(el('p', 'vg-sub', 'La lista no tiene vídeos (o el canal no está conectado y no se puede leer). Las familias verán la lista de YouTube completa.'));
        }
        var cont = el('div', 'vg-videos');
        var filas = [];
        ev.videos.forEach(function (v) {
            var f = el('div', 'vg-v' + (v.visible ? '' : ' is-mal'));
            var ord = el('div', 'vg-orden');
            ord.appendChild(btn('▲', 'vg-ord', function () { mover(f, -1); }));
            ord.appendChild(btn('▼', 'vg-ord', function () { mover(f, 1); }));
            f.appendChild(ord);
            var th = el('a', 'vv-thumb');
            th.href = 'https://www.youtube.com/watch?v=' + encodeURIComponent(v.video_id);
            th.target = '_blank'; th.rel = 'noopener';
            th.title = 'Ver en YouTube';
            var img = el('img'); img.src = v.miniatura; img.alt = ''; img.loading = 'lazy';
            th.appendChild(img);
            if (v.duracion) { th.appendChild(el('span', 'vv-dur', window.VideosVisor.duracion(v.duracion))); }
            f.appendChild(th);
            var der = el('div');
            var c = el('div', 'vg-v-campos');
            var sc = selectCurso(v.curso);
            var det = input('text', v.detalle, { maxlength: 150, placeholder: 'Detalle (opcional)' });
            c.appendChild(sc);
            c.appendChild(det);
            var portada = el('label', 'vg-sub');
            portada.style.margin = '0';
            var rp = el('input'); rp.type = 'radio'; rp.name = 'vg-portada'; rp.value = v.video_id;
            rp.checked = ev.portada ? ev.portada === v.video_id : filas.length === 0;
            portada.appendChild(rp);
            portada.appendChild(document.createTextNode(' Portada'));
            c.appendChild(portada);
            if (v.privacidad && v.privacidad !== 'unlisted') { c.appendChild(badge(PRIV[v.privacidad] || v.privacidad, 'is-' + v.privacidad)); }
            c.appendChild(btn('Quitar', 'vg-mini-btn is-peligro', function () {
                if (!window.confirm('Se quita el vídeo de la lista del evento (sigue en el canal de YouTube). ¿Quitar?')) { return; }
                api('quitar_video', { evento: ev.id, video: v.id }).then(hecho).catch(fallo());
            }));
            der.appendChild(c);
            var yt = el('p', 'vg-v-yt');
            var pinta = function () {
                yt.innerHTML = '';
                yt.appendChild(document.createTextNode('En YouTube: «' + v.titulo + '»'));
                var nuevo = nombreYT({ titulo: titulo.value.trim() || ev.titulo, fecha: fecha.value }, sc.value, det.value.trim());
                if (nuevo && nuevo !== v.titulo) {
                    yt.appendChild(document.createTextNode(' → '));
                    yt.appendChild(el('b', '', '«' + nuevo + '»'));
                }
            };
            sc.addEventListener('change', pinta);
            det.addEventListener('input', pinta);
            titulo.addEventListener('input', pinta);
            pinta();
            der.appendChild(yt);
            f.appendChild(der);
            f._v = v; f._curso = sc; f._det = det; f._portada = rp;
            filas.push(f);
            cont.appendChild(f);
        });
        cuerpo.appendChild(cont);

        function mover(f, d) {
            var i = filas.indexOf(f), j = i + d;
            if (j < 0 || j >= filas.length) { return; }
            filas.splice(i, 1);
            filas.splice(j, 0, f);
            filas.forEach(function (x) { cont.appendChild(x); });
        }

        function guardar() {
            var videos = {};
            var portada = '';
            filas.forEach(function (f) {
                videos[f._v.id] = { curso: f._curso.value, detalle: f._det.value };
                if (f._portada.checked) { portada = f._v.video_id; }
            });
            var listo = ocupado(bGuardar, 'Guardando…');
            return api('guardar', {
                evento: ev.id, titulo: titulo.value, fecha: fecha.value, categoria: cat.value, descripcion: descr.value,
                portada: portada, videos: videos, orden: filas.map(function (f) { return f._v.id; })
            }).then(hecho).catch(function (err) { listo(); mensaje('error', err.message); throw err; });
        }
    }

    function ofrecerAnuncio(com) {
        if (!com) { return; }
        setTimeout(function () {
            var caja = el('div', 'vg-aviso info');
            caja.appendChild(el('strong', '', '¿Lo anunciamos? '));
            caja.appendChild(document.createTextNode('Se abre la pestaña Comunicados con el mensaje preparado y todos los espacios marcados; lo revisas y lo publicas (o lo programas).'));
            var b = btn('Anunciarlo en los espacios', 'ap-btn ap-btn-sm ap-btn-primary', function () { anunciar(com); });
            b.style.marginLeft = '8px';
            caja.appendChild(b);
            aviso.appendChild(caja);
        }, 50);
    }

    function anunciar(com) {
        if (D.anunciar && typeof window.apComunicadoRellenar === 'function' && window.apComunicadoRellenar(com) !== false) {
            return;
        }
        // Without the Comunicados tab (or without Chat spaces): the text to copy.
        mensaje('info', 'No se puede preparar el comunicado desde aquí (no tienes la pestaña Comunicados o no hay espacios de Chat conectados). Este es el texto para anunciarlo:\n\n' + com.titulo + '\n\n' + com.mensaje);
        aviso.querySelector('.vg-aviso').style.whiteSpace = 'pre-line';
    }
})();
