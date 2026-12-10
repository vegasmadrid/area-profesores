/**
 * Visor de los vídeos de los eventos (Área de Profesores y Área Familias: el mismo archivo en los dos plugins).
 *
 * new VideosVisor(root, {
 *   eventos: [...],            // events from the API (id, titulo, fecha_label, curso_escolar, videos: [{v,t,c,d,m,e,tuyo}], tuyos…)
 *   aviso: '',                 // responsible-use text (below the player)
 *   avisoPrimeraVez: true,     // ask to accept it the first time a video is opened
 *   diasNuevo: 30,             // "Nuevo" badge on events published in the last N days not opened yet
 *   vistos: [ids],             // events already opened (families)
 *   destacadosTitulo: '…',     // heading of the highlighted strip ("Las actuaciones de vuestros hijos")
 *   onVisto: function (id) {}  // an event was opened
 * });
 */
(function () {
    'use strict';

    var ytListo = null;
    function cargarYT() {
        if (ytListo) { return ytListo; }
        ytListo = new Promise(function (ok, ko) {
            if (window.YT && window.YT.Player) { ok(window.YT); return; }
            var prev = window.onYouTubeIframeAPIReady;
            window.onYouTubeIframeAPIReady = function () {
                if (typeof prev === 'function') { prev(); }
                ok(window.YT);
            };
            var s = document.createElement('script');
            s.src = 'https://www.youtube.com/iframe_api';
            s.async = true;
            s.onerror = ko;
            document.head.appendChild(s);
            setTimeout(function () { if (!(window.YT && window.YT.Player)) { ko(new Error('timeout')); } }, 8000);
        });
        return ytListo;
    }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined && text !== null) { n.textContent = text; }
        return n;
    }

    function duracion(s) {
        s = parseInt(s, 10) || 0;
        if (!s) { return ''; }
        var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), x = s % 60;
        var mm = (h ? (m < 10 ? '0' : '') : '') + m;
        return (h ? h + ':' : '') + mm + ':' + (x < 10 ? '0' : '') + x;
    }

    function norm(t) {
        return String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    }

    function VideosVisor(root, opts) {
        this.root = root;
        this.o = Object.assign({
            eventos: [], aviso: '', avisoPrimeraVez: false, diasNuevo: 0, vistos: [],
            destacadosTitulo: 'Destacados', vacio: 'Todavía no hay vídeos publicados.',
            onVisto: null, storageKey: 'vv-aviso-ok'
        }, opts || {});
        this.vistos = {};
        var self = this;
        (this.o.vistos || []).forEach(function (id) { self.vistos[id] = true; });
        this.player = null;
        this.actual = null;
        this.idx = 0;
        this.filtro = '';
        this.cat = '';
        this.render();
    }

    VideosVisor.prototype.esNuevo = function (e) {
        if (!this.o.diasNuevo || this.vistos[e.id] || !e.publicado) { return false; }
        var t = Date.parse(String(e.publicado).replace(' ', 'T'));
        return !isNaN(t) && (Date.now() - t) < this.o.diasNuevo * 86400000;
    };

    VideosVisor.prototype.nuevos = function () {
        var self = this;
        return this.o.eventos.filter(function (e) { return self.esNuevo(e); }).length;
    };

    /* ------------------------------------------------------------ listado */

    VideosVisor.prototype.render = function () {
        var self = this, root = this.root;
        root.innerHTML = '';
        root.classList.add('vv');
        this.lista = el('div', 'vv-listado');
        this.vista = el('div', 'vv-evento');
        this.vista.hidden = true;
        root.appendChild(this.lista);
        root.appendChild(this.vista);

        if (!this.o.eventos.length) {
            this.lista.appendChild(el('p', 'vv-vacio', this.o.vacio));
            return;
        }

        // Search and categories.
        var barra = el('div', 'vv-barra');
        var buscar = el('input', 'vv-buscar');
        buscar.type = 'search';
        buscar.placeholder = 'Buscar evento o curso…';
        buscar.setAttribute('aria-label', 'Buscar vídeos');
        buscar.addEventListener('input', function () { self.filtro = norm(buscar.value); self.pintarListado(); });
        barra.appendChild(buscar);
        var cats = [];
        this.o.eventos.forEach(function (e) { if (e.categoria && cats.indexOf(e.categoria) === -1) { cats.push(e.categoria); } });
        if (cats.length > 1) {
            var chips = el('div', 'vv-cats');
            ['Todos'].concat(cats).forEach(function (c, i) {
                var b = el('button', 'vv-cat' + (i === 0 ? ' is-on' : ''), c);
                b.type = 'button';
                b.addEventListener('click', function () {
                    self.cat = i === 0 ? '' : c;
                    chips.querySelectorAll('.vv-cat').forEach(function (x) { x.classList.toggle('is-on', x === b); });
                    self.pintarListado();
                });
                chips.appendChild(b);
            });
            barra.appendChild(chips);
        }
        this.lista.appendChild(barra);
        this.cuerpo = el('div', 'vv-cuerpo');
        this.lista.appendChild(this.cuerpo);
        this.pintarListado();
    };

    VideosVisor.prototype.pintarListado = function () {
        var self = this, c = this.cuerpo, f = this.filtro;
        c.innerHTML = '';
        var visibles = this.o.eventos.filter(function (e) {
            if (self.cat && e.categoria !== self.cat) { return false; }
            if (!f) { return true; }
            if (norm(e.titulo + ' ' + e.categoria + ' ' + e.curso_escolar + ' ' + e.fecha_label).indexOf(f) !== -1) { return true; }
            return e.videos.some(function (v) { return norm(v.t + ' ' + v.c + ' ' + v.yt).indexOf(f) !== -1; });
        });

        // Highlighted: the videos of the family's children / the teacher's class.
        if (!f && !self.cat) {
            var dest = [];
            this.o.eventos.forEach(function (e) {
                e.videos.forEach(function (v, i) { if (v.tuyo && v.tuyo.length) { dest.push({ e: e, v: v, i: i }); } });
            });
            if (dest.length) {
                var sec = el('section', 'vv-destacados');
                sec.appendChild(el('h3', 'vv-h3', '⭐ ' + this.o.destacadosTitulo));
                var fila = el('div', 'vv-fila');
                dest.slice(0, 16).forEach(function (d) {
                    var a = el('button', 'vv-mini');
                    a.type = 'button';
                    var img = el('img');
                    img.src = d.v.m; img.alt = ''; img.loading = 'lazy';
                    var th = el('span', 'vv-thumb');
                    th.appendChild(img);
                    if (d.v.d) { th.appendChild(el('span', 'vv-dur', duracion(d.v.d))); }
                    a.appendChild(th);
                    a.appendChild(el('span', 'vv-mini-t', d.v.t));
                    a.appendChild(el('span', 'vv-mini-e', d.e.titulo));
                    a.appendChild(el('span', 'vv-tuyo', d.v.tuyo.join(', ')));
                    a.addEventListener('click', function () { self.abrir(d.e, d.i); });
                    fila.appendChild(a);
                });
                sec.appendChild(fila);
                c.appendChild(sec);
            }
        }

        if (!visibles.length) {
            c.appendChild(el('p', 'vv-vacio', 'No hay ningún vídeo que coincida con la búsqueda.'));
            return;
        }
        var grupos = [], porCurso = {};
        visibles.forEach(function (e) {
            if (!porCurso[e.curso_escolar]) { porCurso[e.curso_escolar] = []; grupos.push(e.curso_escolar); }
            porCurso[e.curso_escolar].push(e);
        });
        grupos.forEach(function (g, gi) {
            var sec = el(gi < 2 || f ? 'section' : 'details', 'vv-curso');
            var h = el(gi < 2 || f ? 'h3' : 'summary', 'vv-h3', 'Curso ' + g.replace('-', '/') + ' · ' + porCurso[g].length + (porCurso[g].length === 1 ? ' evento' : ' eventos'));
            sec.appendChild(h);
            var grid = el('div', 'vv-grid');
            porCurso[g].forEach(function (e) { grid.appendChild(self.tarjeta(e)); });
            sec.appendChild(grid);
            c.appendChild(sec);
        });
    };

    VideosVisor.prototype.tarjeta = function (e) {
        var self = this;
        var b = el('button', 'vv-card');
        b.type = 'button';
        var th = el('span', 'vv-thumb');
        if (e.portada) {
            var img = el('img');
            img.src = e.portada; img.alt = ''; img.loading = 'lazy';
            th.appendChild(img);
        }
        th.appendChild(el('span', 'vv-play', '▶'));
        if (e.videos.length) { th.appendChild(el('span', 'vv-dur', e.videos.length + (e.videos.length === 1 ? ' vídeo' : ' vídeos'))); }
        if (this.esNuevo(e)) { th.appendChild(el('span', 'vv-nuevo', 'Nuevo')); }
        b.appendChild(th);
        var body = el('span', 'vv-card-body');
        body.appendChild(el('span', 'vv-card-t', e.titulo));
        body.appendChild(el('span', 'vv-card-f', [e.fecha_label, e.categoria].filter(Boolean).join(' · ')));
        if (e.tuyos && e.tuyos.length) { body.appendChild(el('span', 'vv-tuyo', '⭐ ' + e.tuyos.join(', '))); }
        b.appendChild(body);
        b.addEventListener('click', function () { self.abrir(e, 0); });
        return b;
    };

    /* ------------------------------------------------------------ evento */

    VideosVisor.prototype.abrir = function (e, i) {
        var self = this, v = this.vista;
        this.actual = e;
        this.idx = i || 0;
        if (!this.vistos[e.id]) {
            this.vistos[e.id] = true;
            if (typeof this.o.onVisto === 'function') { this.o.onVisto(e.id); }
        }
        v.innerHTML = '';
        var volver = el('button', 'vv-volver', '← Todos los vídeos');
        volver.type = 'button';
        volver.addEventListener('click', function () { self.cerrar(); });
        v.appendChild(volver);
        var cab = el('div', 'vv-cab');
        cab.appendChild(el('h3', 'vv-ev-t', e.titulo));
        cab.appendChild(el('p', 'vv-ev-f', [e.fecha_label, e.videos.length ? e.videos.length + (e.videos.length === 1 ? ' vídeo' : ' vídeos') : '', e.duracion ? duracion(e.duracion) : ''].filter(Boolean).join(' · ')));
        if (e.descripcion) { cab.appendChild(el('p', 'vv-ev-d', e.descripcion)); }
        v.appendChild(cab);

        var cont = el('div', 'vv-cont');
        var izq = el('div', 'vv-izq');
        this.marco = el('div', 'vv-marco');
        izq.appendChild(this.marco);
        this.ahora = el('div', 'vv-ahora');
        izq.appendChild(this.ahora);
        if (this.o.aviso) { izq.appendChild(el('p', 'vv-aviso', this.o.aviso)); }
        cont.appendChild(izq);

        if (e.videos.length) {
            var ol = el('ol', 'vv-lista');
            e.videos.forEach(function (x, n) {
                var li = el('li');
                var b = el('button', 'vv-item');
                b.type = 'button';
                var th = el('span', 'vv-thumb');
                var img = el('img');
                img.src = x.m; img.alt = ''; img.loading = 'lazy';
                th.appendChild(img);
                if (x.d) { th.appendChild(el('span', 'vv-dur', duracion(x.d))); }
                b.appendChild(th);
                var t = el('span', 'vv-item-body');
                t.appendChild(el('span', 'vv-item-t', x.t));
                if (x.tuyo && x.tuyo.length) { t.appendChild(el('span', 'vv-tuyo', '⭐ ' + x.tuyo.join(', '))); }
                b.appendChild(t);
                b.addEventListener('click', function () { self.reproducir(n, true); });
                li.appendChild(b);
                ol.appendChild(li);
            });
            this.ol = ol;
            cont.appendChild(ol);
        }
        v.appendChild(cont);
        this.lista.hidden = true;
        v.hidden = false;
        this.root.scrollIntoView({ behavior: 'smooth', block: 'start' });

        var empezar = function () {
            if (e.videos.length) { self.reproducir(self.idx, i !== undefined && i > 0); } else { self.serie(e.lista); }
        };
        if (this.o.avisoPrimeraVez && this.o.aviso && !this.avisoAceptado()) {
            this.pedirAviso(empezar);
        } else {
            empezar();
        }
    };

    VideosVisor.prototype.avisoAceptado = function () {
        try { return window.localStorage.getItem(this.o.storageKey) === '1'; } catch (err) { return true; }
    };

    VideosVisor.prototype.pedirAviso = function (luego) {
        var self = this;
        var capa = el('div', 'vv-modal');
        capa.setAttribute('role', 'dialog');
        capa.setAttribute('aria-modal', 'true');
        var caja = el('div', 'vv-modal-caja');
        caja.appendChild(el('p', 'vv-modal-i', '🎬'));
        caja.appendChild(el('p', 'vv-modal-t', this.o.aviso));
        var b = el('button', 'vv-btn', 'Entendido');
        b.type = 'button';
        b.addEventListener('click', function () {
            try { window.localStorage.setItem(self.o.storageKey, '1'); } catch (err) { /* private mode */ }
            capa.remove();
            luego();
        });
        caja.appendChild(b);
        capa.appendChild(caja);
        this.root.appendChild(capa);
        b.focus();
    };

    VideosVisor.prototype.cerrar = function () {
        if (this.player && this.player.destroy) { try { this.player.destroy(); } catch (err) { /* ignore */ } }
        this.player = null;
        this.vista.hidden = true;
        this.vista.innerHTML = '';
        this.lista.hidden = false;
        this.pintarListado();
        this.root.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    /**
     * Our own cover with a play button. The YouTube player (with its "Watch on
     * YouTube" overlay) is only loaded when it is pressed, and then it starts at once.
     */
    VideosVisor.prototype.portada = function (videoId, fallback, titulo, alPulsar) {
        this.marco.innerHTML = '';
        var b = el('button', 'vv-poster');
        b.type = 'button';
        b.setAttribute('aria-label', 'Reproducir: ' + titulo);
        var img = el('img');
        img.alt = '';
        if (videoId) {
            img.src = 'https://i.ytimg.com/vi/' + encodeURIComponent(videoId) + '/maxresdefault.jpg';
            img.onerror = function () {
                img.onerror = function () { img.style.visibility = 'hidden'; };
                img.src = fallback || '';
            };
        } else {
            img.onerror = function () { img.style.visibility = 'hidden'; };
            img.src = fallback || '';
        }
        b.appendChild(img);
        b.appendChild(el('span', 'vv-poster-play', '▶'));
        b.addEventListener('click', alPulsar);
        this.marco.appendChild(b);
    };

    /** Whole playlist (events without the list of videos read from YouTube). */
    VideosVisor.prototype.serie = function (lista, auto) {
        var self = this;
        if (!auto) {
            this.portada('', this.actual.portada, this.actual.titulo, function () { self.serie(lista, true); });
            return;
        }
        this.marco.innerHTML = '';
        var f = el('iframe');
        f.src = 'https://www.youtube-nocookie.com/embed/videoseries?list=' + encodeURIComponent(lista) + '&rel=0&autoplay=1&playsinline=1';
        f.allow = 'accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture; fullscreen';
        f.allowFullscreen = true;
        f.title = this.actual.titulo;
        this.marco.appendChild(f);
    };

    VideosVisor.prototype.reproducir = function (n, auto) {
        var self = this, e = this.actual, x = e.videos[n];
        if (!x) { return; }
        this.idx = n;
        if (this.ol) {
            this.ol.querySelectorAll('.vv-item').forEach(function (b, k) { b.classList.toggle('is-on', k === n); });
        }
        // Now playing + previous / next.
        this.ahora.innerHTML = '';
        var t = el('div', 'vv-ahora-t');
        t.appendChild(el('strong', '', x.t));
        if (x.tuyo && x.tuyo.length) { t.appendChild(el('span', 'vv-tuyo', '⭐ ' + x.tuyo.join(', '))); }
        this.ahora.appendChild(t);
        var nav = el('div', 'vv-nav');
        var ant = el('button', 'vv-btn is-ghost', '◀ Anterior');
        ant.type = 'button';
        ant.disabled = n === 0;
        ant.addEventListener('click', function () { self.reproducir(n - 1, true); });
        var sig = el('button', 'vv-btn is-ghost', 'Siguiente ▶');
        sig.type = 'button';
        sig.disabled = n >= e.videos.length - 1;
        sig.addEventListener('click', function () { self.reproducir(n + 1, true); });
        nav.appendChild(ant);
        nav.appendChild(el('span', 'vv-pos', (n + 1) + ' de ' + e.videos.length));
        nav.appendChild(sig);
        this.ahora.appendChild(nav);

        if (!x.e) {
            // The video does not allow embedding: open it on YouTube.
            if (this.player && this.player.destroy) { try { this.player.destroy(); } catch (err) { /* ignore */ } }
            this.player = null;
            this.marco.innerHTML = '';
            var a = el('a', 'vv-externo');
            a.href = 'https://www.youtube.com/watch?v=' + encodeURIComponent(x.v);
            a.target = '_blank';
            a.rel = 'noopener';
            var img = el('img'); img.src = x.m; img.alt = '';
            a.appendChild(img);
            a.appendChild(el('span', 'vv-btn', 'Ver en YouTube ↗'));
            this.marco.appendChild(a);
            return;
        }

        if (!auto) {
            // First video of the event: our cover until it is pressed.
            if (this.player && this.player.destroy) { try { this.player.destroy(); } catch (err) { /* ignore */ } }
            this.player = null;
            this.portada(x.v, x.m, x.t, function () { self.reproducir(n, true); });
            return;
        }
        if (this.player && this.player.loadVideoById) {
            this.player.loadVideoById(x.v);
            return;
        }
        this.marco.innerHTML = '';
        var hueco = el('div');
        this.marco.appendChild(hueco);
        cargarYT().then(function (YT) {
            if (self.actual !== e) { return; }
            self.player = new YT.Player(hueco, {
                host: 'https://www.youtube-nocookie.com',
                videoId: x.v,
                playerVars: { rel: 0, playsinline: 1, autoplay: 1 },
                events: {
                    onStateChange: function (ev) {
                        // At the end of a video, the next one.
                        if (ev.data === 0 && self.actual === e && self.idx < e.videos.length - 1) {
                            self.reproducir(self.idx + 1, true);
                        }
                    }
                }
            });
        }).catch(function () {
            // Without the API: plain embed.
            if (self.actual !== e) { return; }
            self.marco.innerHTML = '';
            var f = el('iframe');
            f.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(x.v) + '?rel=0&playsinline=1&autoplay=1';
            f.allow = 'accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture; fullscreen';
            f.allowFullscreen = true;
            f.title = x.t;
            self.marco.appendChild(f);
        });
    };

    window.VideosVisor = VideosVisor;
    VideosVisor.duracion = duracion;
})();
