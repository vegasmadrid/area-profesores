<?php
/**
 * Vídeos de los eventos (actuaciones de Navidad, fin de curso, graduaciones…).
 *
 * The person who records a performance uploads the videos to the school's YouTube
 * channel as "unlisted". In the "Vídeos" tab of the Área de Profesores the
 * Comunicación accounts (and the administrators) see the latest uploads that are
 * not in any event yet, create the event (the web creates the unlisted playlist
 * on YouTube), order the videos, mark the course of each one (so every title
 * follows the same pattern and each family sees their children's performances
 * first), publish it in the Área Familias and announce it in the class spaces.
 *
 * Every family sees every published event. Teachers see them in the same tab.
 *
 * Tables: wp_ap_videos_eventos (one row per event = one YouTube playlist),
 * wp_ap_videos (videos of each event, in order, with their course) and
 * wp_ap_videos_vistas (which families have opened each event).
 *
 * API for the Área Familias: GET /area-profesores/v1/videos?email=… and
 * POST /area-profesores/v1/videos/visto (email, evento_id).
 *
 * Every day the published events are read again from YouTube and Comunicación is
 * told by e-mail if a list or a video became public by mistake, was deleted or
 * made private, and when there are new uploads without an event.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Area_Profesores_Videos {

    const SLUG      = 'area-profesores-videos';
    const OPTION    = 'ap_videos_ajustes';
    const CRON      = 'ap_videos_diario';
    const DESCARTES = 'ap_videos_descartes'; // uploads / playlists that are not events

    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'register_menu'), 26);
        add_action('admin_post_ap_videos_guardar', array($this, 'handle_save'));
        add_action('wp_ajax_ap_videos', array($this, 'ajax'));
        add_action('rest_api_init', array($this, 'register_routes'));
        add_action(self::CRON, array(__CLASS__, 'revision_diaria'));
        add_action('init', array($this, 'programar_cron'), 40);
    }

    public function programar_cron() {
        if (!wp_next_scheduled(self::CRON)) {
            // Every day at about 7:00 (site time).
            $t = strtotime(current_time('Y-m-d') . ' 07:00:00') - (int) (get_option('gmt_offset') * HOUR_IN_SECONDS);
            wp_schedule_event($t > time() ? $t : $t + DAY_IN_SECONDS, 'daily', self::CRON);
        }
    }

    /* ---------------------------------------------------------------------
     * Tablas
     * ------------------------------------------------------------------- */

    public static function t($name) {
        global $wpdb;
        return $wpdb->prefix . 'ap_' . $name;
    }

    public static function create_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE " . self::t('videos_eventos') . " (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            titulo VARCHAR(200) NOT NULL DEFAULT '',
            fecha DATE DEFAULT NULL,
            categoria VARCHAR(40) NOT NULL DEFAULT '',
            descripcion TEXT DEFAULT NULL,
            playlist_id VARCHAR(64) NOT NULL DEFAULT '',
            playlist_privacidad VARCHAR(20) NOT NULL DEFAULT '',
            portada VARCHAR(20) NOT NULL DEFAULT '',
            estado VARCHAR(20) NOT NULL DEFAULT 'borrador',
            publicar_en DATETIME DEFAULT NULL,
            publicado DATETIME DEFAULT NULL,
            creado_por BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            creado DATETIME DEFAULT NULL,
            actualizado DATETIME DEFAULT NULL,
            sincronizado DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY playlist_id (playlist_id),
            KEY estado (estado)
        ) $c;");

        dbDelta("CREATE TABLE " . self::t('videos') . " (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            evento_id BIGINT(20) UNSIGNED NOT NULL,
            video_id VARCHAR(20) NOT NULL DEFAULT '',
            item_id VARCHAR(100) NOT NULL DEFAULT '',
            posicion INT(11) NOT NULL DEFAULT 0,
            titulo VARCHAR(255) NOT NULL DEFAULT '',
            curso VARCHAR(30) NOT NULL DEFAULT '',
            detalle VARCHAR(150) NOT NULL DEFAULT '',
            duracion INT(11) NOT NULL DEFAULT 0,
            miniatura VARCHAR(255) NOT NULL DEFAULT '',
            privacidad VARCHAR(20) NOT NULL DEFAULT '',
            incrustable TINYINT(1) NOT NULL DEFAULT 1,
            procesado TINYINT(1) NOT NULL DEFAULT 1,
            disponible TINYINT(1) NOT NULL DEFAULT 1,
            subido DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY evento (evento_id, posicion),
            KEY video_id (video_id)
        ) $c;");

        dbDelta("CREATE TABLE " . self::t('videos_vistas') . " (
            evento_id BIGINT(20) UNSIGNED NOT NULL,
            quien CHAR(32) NOT NULL,
            fecha DATETIME NOT NULL,
            PRIMARY KEY  (evento_id, quien)
        ) $c;");
    }

    /* ---------------------------------------------------------------------
     * Ajustes y permisos
     * ------------------------------------------------------------------- */

    public static function ajustes() {
        $o = get_option(self::OPTION, array());
        return array_merge(array(
            'intro'          => __('Vídeos de las actuaciones y eventos del colegio. Pulsa en un evento para verlo.', 'area-profesores'),
            'aviso'          => __('Estos vídeos son solo para uso familiar. Por favor, no los descarguéis, compartáis ni publiquéis en redes sociales: en ellos salen otros niños y niñas.', 'area-profesores'),
            'plantilla'      => '{evento} · {curso} · {detalle}',
            'com_titulo'     => __('🎬 Vídeos: {evento}', 'area-profesores'),
            'com_texto'      => __("Ya podéis ver los vídeos de *{evento}* en el Área de Familias, pestaña «Vídeos»:\n{enlace}\n\nRecordad que son solo para uso familiar: por favor, no los compartáis ni los publiquéis en redes sociales.", 'area-profesores'),
            'dias_nuevo'     => 30,
            'categorias'     => "Navidad\nCarnaval\nFin de curso\nGraduación\nFiestas del colegio\nOtros",
        ), is_array($o) ? $o : array());
    }

    public static function categorias() {
        return array_values(array_filter(array_map('trim', explode("\n", (string) self::ajustes()['categorias']))));
    }

    /** Comunicación accounts and WordPress administrators. */
    public static function puede_gestionar($user_id) {
        return $user_id && Area_Profesores_Cuentas::tiene($user_id, 'comunicacion');
    }

    public static function enlace_familias() {
        $u = Area_Profesores_Reservas::panel_familias();
        if ($u === '') {
            $u = Area_Profesores_Matriculas::url_familias();
        }
        return $u !== '' ? strtok($u, '#') . '#videos' : '';
    }

    /* ---------------------------------------------------------------------
     * Cursos de cada vídeo
     *
     * A video can be of one class ("I3A"), of a whole level ("nivel:I3" = 3 años
     * A and B), of a stage ("etapa:infantil") or of the whole school ("todos").
     * ------------------------------------------------------------------- */

    /** Options for the select: group label => [ value => label ]. */
    public static function opciones_curso() {
        $C = 'Area_Profesores_Cursos';
        $out = array(__('General', 'area-profesores') => array('todos' => __('Todo el colegio', 'area-profesores')));
        foreach ($C::get_etapas() as $ek => $el) {
            $g = array('etapa:' . $ek => sprintf(__('Toda %s', 'area-profesores'), $el));
            $niveles = array();
            foreach ($C::get_cursos() as $k => $c) {
                if ($c['etapa'] === $ek) {
                    $niveles[$c['nivel']][] = $k;
                }
            }
            foreach ($niveles as $nivel => $cursos) {
                if (count($cursos) > 1) {
                    $g['nivel:' . $nivel] = sprintf(__('%s (todos los grupos)', 'area-profesores'), $C::get_nivel_label($nivel));
                }
                foreach ($cursos as $k) {
                    $g[$k] = $C::get_curso($k)['label'];
                }
            }
            $out[$el] = $g;
        }
        return $out;
    }

    public static function curso_valido($curso) {
        foreach (self::opciones_curso() as $g) {
            if (isset($g[$curso])) {
                return true;
            }
        }
        return false;
    }

    /** Short label: "3 años A", "3 años", "Infantil", "Todo el colegio". */
    public static function curso_label($curso) {
        $C = 'Area_Profesores_Cursos';
        if ($curso === '') {
            return '';
        }
        if ($curso === 'todos') {
            return __('Todo el colegio', 'area-profesores');
        }
        if (strpos($curso, 'nivel:') === 0) {
            return $C::get_nivel_label(substr($curso, 6));
        }
        if (strpos($curso, 'etapa:') === 0) {
            return $C::get_etapa_label(substr($curso, 6));
        }
        $c = $C::get_curso($curso);
        return $c ? $c['label'] : '';
    }

    /** Courses (keys) a value covers. */
    private static function cursos_de($curso) {
        $out = array();
        foreach (Area_Profesores_Cursos::get_cursos() as $k => $c) {
            if ($k === $curso
                || (strpos($curso, 'nivel:') === 0 && $c['nivel'] === substr($curso, 6))
                || (strpos($curso, 'etapa:') === 0 && $c['etapa'] === substr($curso, 6))) {
                $out[] = $k;
            }
        }
        return $out;
    }

    /** End year of the school year of a date (2025-12-19 → 2026). */
    public static function fin_curso_de($fecha) {
        $ts = $fecha ? strtotime($fecha . ' 12:00:00') : 0;
        return Area_Profesores_Cursos::get_fin_curso_escolar($ts ? $ts : null);
    }

    public static function curso_escolar_de($fecha) {
        $fin = self::fin_curso_de($fecha);
        return ($fin - 1) . '-' . $fin;
    }

    /**
     * Promotions ("2040A") of the pupils of a video: the course on the date of the
     * event. A pupil matches if their current course belongs to that promotion, so
     * last year's "3 años A" performance is highlighted for today's 4 años A.
     */
    public static function promos($curso, $fecha) {
        if ($curso === '' || $curso === 'todos') {
            return array();
        }
        $fin = self::fin_curso_de($fecha);
        $out = array();
        foreach (self::cursos_de($curso) as $k) {
            $c = Area_Profesores_Cursos::get_curso($k);
            $out[] = ($fin + $c['offset']) . $c['grupo'];
        }
        return $out;
    }

    /** Current promotion of a course key ("I4A" → "2040A"). */
    public static function promo_actual($curso_key) {
        $c = Area_Profesores_Cursos::get_curso($curso_key);
        return $c ? Area_Profesores_Cursos::get_promocion($curso_key) . $c['grupo'] : '';
    }

    /**
     * Guess the course from a YouTube title ("Festival Navidad 3 años A",
     * "1º EP B - Villancico", "2º ESO"). '' if there is none or several.
     */
    public static function adivinar_curso($titulo) {
        $t = remove_accents(str_replace(array('º', 'ª', '°'), 'o', (string) $titulo));
        $patrones = array(
            'PC1'  => '/\b1\s*ano\b/i',
            'PC2'  => '/\b2\s*anos\b/i',
            'I3'   => '/\b3\s*anos\b/i',
            'I4'   => '/\b4\s*anos\b/i',
            'I5'   => '/\b5\s*anos\b/i',
        );
        for ($n = 1; $n <= 6; $n++) {
            $patrones['EP' . $n] = '/\b' . $n . '\s*(?:o|er|ero)?\s*(?:de\s+)?(?:E\.?\s?P\.?|primaria)(?![a-z])/i';
        }
        for ($n = 1; $n <= 4; $n++) {
            $patrones['ESO' . $n] = '/\b' . $n . '\s*(?:o)?\s*(?:de\s+)?E\.?S\.?O\.?(?![a-z])/i';
        }
        for ($n = 1; $n <= 2; $n++) {
            $patrones['BACH' . $n] = '/\b' . $n . '\s*(?:o)?\s*(?:de\s+)?bach\w*/i';
        }
        $hallados = array();
        foreach ($patrones as $nivel => $re) {
            if (preg_match($re, $t, $m, PREG_OFFSET_CAPTURE)) {
                $resto = substr($t, $m[0][1] + strlen($m[0][0]));
                $grupo = '';
                if (preg_match('/^\s*[-–]?\s*([AB])\s*(?:y|e|,|&|\/|-)?\s*([AB])?(?![A-Za-z])/', $resto, $g)) {
                    $grupo = (!empty($g[2]) && $g[2] !== $g[1]) ? '' : $g[1];
                }
                $hallados[$nivel] = $grupo;
            }
        }
        if (count($hallados) !== 1) {
            return '';
        }
        $nivel = key($hallados);
        $grupo = current($hallados);
        $cursos = self::cursos_de('nivel:' . $nivel);
        if (count($cursos) === 1) {
            return $cursos[0];
        }
        if ($grupo !== '') {
            $k = Area_Profesores_Cursos::curso_de_nivel($nivel, $grupo);
            return $k !== '' ? $k : 'nivel:' . $nivel;
        }
        return 'nivel:' . $nivel;
    }

    /* ---------------------------------------------------------------------
     * Eventos y vídeos
     * ------------------------------------------------------------------- */

    public static function get_evento($id) {
        global $wpdb;
        $e = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t('videos_eventos') . " WHERE id = %d", $id), ARRAY_A);
        return $e ? $e : null;
    }

    public static function eventos() {
        global $wpdb;
        return (array) $wpdb->get_results("SELECT * FROM " . self::t('videos_eventos') . " ORDER BY fecha DESC, id DESC", ARRAY_A);
    }

    public static function videos_de($evento_id) {
        global $wpdb;
        return (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::t('videos') . " WHERE evento_id = %d ORDER BY posicion ASC, id ASC", $evento_id), ARRAY_A);
    }

    /** Published (and, if scheduled, its time has come). */
    public static function es_visible($e) {
        return $e['estado'] === 'publicado' && (empty($e['publicar_en']) || strtotime($e['publicar_en']) <= current_time('timestamp'));
    }

    /** Can families see this video? (exists, not private, processed) */
    public static function video_visible($v) {
        return (int) $v['disponible'] === 1 && $v['privacidad'] !== 'private' && (int) $v['procesado'] === 1;
    }

    /** Name of the video inside its event: "3 años A · Villancico" (or the YouTube title). */
    public static function nombre_corto($v) {
        $p = array_filter(array(self::curso_label($v['curso']), trim((string) $v['detalle'])));
        return $p ? implode(' · ', $p) : (string) $v['titulo'];
    }

    /** Title following the school's pattern, for YouTube: "Festival de Navidad 2025 · 3 años A · Villancico". */
    public static function nombre_youtube($e, $v) {
        if ($v['curso'] === '' && trim((string) $v['detalle']) === '') {
            return '';
        }
        $t = strtr((string) self::ajustes()['plantilla'], array(
            '{evento}'  => $e['titulo'],
            '{curso}'   => self::curso_label($v['curso']),
            '{detalle}' => trim((string) $v['detalle']),
            '{fecha}'   => $e['fecha'] ? date_i18n('j/n/Y', strtotime($e['fecha'] . ' 12:00:00')) : '',
        ));
        // Remove the separators of the empty parts.
        $t = preg_replace('/(\s*[·|\-–]\s*)+$/u', '', preg_replace('/^(\s*[·|\-–]\s*)+/u', '', $t));
        $t = preg_replace('/(\s*·\s*){2,}/u', ' · ', $t);
        return trim(mb_substr($t, 0, 100));
    }

    public static function vistas($evento_id) {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::t('videos_vistas') . " WHERE evento_id = %d", $evento_id));
    }

    public static function registrar_vista($evento_id, $email) {
        global $wpdb;
        $email = strtolower(trim((string) $email));
        if (!$evento_id || $email === '' || !self::get_evento($evento_id)) {
            return false;
        }
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO " . self::t('videos_vistas') . " (evento_id, quien, fecha) VALUES (%d, %s, %s)", $evento_id, md5($email), current_time('mysql')));
        return true;
    }

    /** Video ids that are already in some event. */
    private static function ids_en_eventos() {
        global $wpdb;
        return array_flip((array) $wpdb->get_col("SELECT DISTINCT video_id FROM " . self::t('videos')));
    }

    private static function descartes() {
        $d = get_option(self::DESCARTES, array());
        return array_merge(array('videos' => array(), 'listas' => array()), is_array($d) ? $d : array());
    }

    /* ---------------------------------------------------------------------
     * Sincronización con YouTube
     * ------------------------------------------------------------------- */

    /**
     * Read the event's playlist again: new videos added directly in YouTube appear,
     * removed ones disappear, titles / privacy / thumbnails are updated. The course
     * and detail written here are kept.
     *
     * @return true|WP_Error
     */
    public static function sincronizar($evento_id) {
        global $wpdb;
        $Y = 'Area_Profesores_YouTube';
        $e = self::get_evento($evento_id);
        if (!$e || $e['playlist_id'] === '' || !$Y::is_connected()) {
            return new WP_Error('videos', __('Este evento no tiene lista de YouTube o el canal no está conectado.', 'area-profesores'));
        }
        $lista = $Y::lista($e['playlist_id']);
        if (is_wp_error($lista)) {
            return $lista;
        }
        if ($lista === null) {
            $wpdb->update(self::t('videos_eventos'), array('playlist_privacidad' => 'borrada', 'sincronizado' => current_time('mysql')), array('id' => $evento_id));
            return true;
        }
        $items = $Y::elementos($e['playlist_id']);
        if (is_wp_error($items)) {
            return $items;
        }
        $det = $Y::videos(wp_list_pluck($items, 'video_id'));
        if (is_wp_error($det)) {
            return $det;
        }
        $actuales = array();
        foreach (self::videos_de($evento_id) as $v) {
            $actuales[$v['video_id']] = $v;
        }
        $vistos = array();
        foreach (array_values($items) as $pos => $it) {
            $vid = $it['video_id'];
            if (isset($vistos[$vid])) {
                // The same video twice in the list: keep the first one.
                continue;
            }
            $vistos[$vid] = true;
            $d = isset($det[$vid]) ? $det[$vid] : null;
            $fila = array(
                'item_id'     => $it['item_id'],
                'posicion'    => $pos,
                'titulo'      => $d ? $d['titulo'] : $it['titulo'],
                'duracion'    => $d ? $d['duracion'] : 0,
                'miniatura'   => $d ? $d['miniatura'] : '',
                'privacidad'  => $d ? $d['privacidad'] : 'deleted',
                'incrustable' => $d ? (int) $d['incrustable'] : 1,
                'procesado'   => $d ? (int) $d['procesado'] : 1,
                'disponible'  => $d ? 1 : 0,
                'subido'      => $d && $d['subido'] ? gmdate('Y-m-d H:i:s', strtotime($d['subido'])) : null,
            );
            if (isset($actuales[$vid])) {
                $wpdb->update(self::t('videos'), $fila, array('id' => $actuales[$vid]['id']));
            } else {
                $wpdb->insert(self::t('videos'), array_merge($fila, array(
                    'evento_id' => $evento_id,
                    'video_id'  => $vid,
                    'curso'     => self::adivinar_curso($fila['titulo']),
                )));
            }
        }
        foreach ($actuales as $vid => $v) {
            if (!isset($vistos[$vid])) {
                $wpdb->delete(self::t('videos'), array('id' => $v['id']));
            }
        }
        $wpdb->update(self::t('videos_eventos'), array(
            'playlist_privacidad' => $lista['privacidad'],
            'sincronizado'        => current_time('mysql'),
        ), array('id' => $evento_id));
        return true;
    }

    /**
     * Problems of an event that need attention.
     *
     * @return array list of { tipo, texto, video (row id|0), arreglo (op|'') }
     */
    public static function problemas($e, $videos = null) {
        $videos = $videos === null ? self::videos_de($e['id']) : $videos;
        $out = array();
        if ($e['playlist_privacidad'] === 'public') {
            $out[] = array('tipo' => 'publica', 'texto' => __('La lista es PÚBLICA en YouTube: cualquiera puede encontrarla en el canal. Debe estar oculta.', 'area-profesores'), 'video' => 0, 'arreglo' => 'ocultar_lista');
        } elseif ($e['playlist_privacidad'] === 'borrada') {
            $out[] = array('tipo' => 'borrada', 'texto' => __('La lista ya no existe en YouTube.', 'area-profesores'), 'video' => 0, 'arreglo' => '');
        }
        if ($e['playlist_id'] !== '' && !$videos && $e['sincronizado']) {
            $out[] = array('tipo' => 'vacia', 'texto' => __('La lista no tiene vídeos.', 'area-profesores'), 'video' => 0, 'arreglo' => '');
        }
        foreach ($videos as $v) {
            $n = self::nombre_corto($v);
            if (!(int) $v['disponible']) {
                $out[] = array('tipo' => 'borrado', 'texto' => sprintf(__('«%s» se ha borrado de YouTube.', 'area-profesores'), $n), 'video' => (int) $v['id'], 'arreglo' => 'quitar_video');
            } elseif ($v['privacidad'] === 'public') {
                $out[] = array('tipo' => 'publico', 'texto' => sprintf(__('«%s» es PÚBLICO en YouTube. Debe estar oculto.', 'area-profesores'), $n), 'video' => (int) $v['id'], 'arreglo' => 'ocultar_video');
            } elseif ($v['privacidad'] === 'private') {
                $out[] = array('tipo' => 'privado', 'texto' => sprintf(__('«%s» es privado: las familias no lo pueden ver. Pásalo a oculto.', 'area-profesores'), $n), 'video' => (int) $v['id'], 'arreglo' => 'ocultar_video');
            } elseif (!(int) $v['procesado']) {
                $out[] = array('tipo' => 'procesando', 'texto' => sprintf(__('YouTube todavía está procesando «%s».', 'area-profesores'), $n), 'video' => (int) $v['id'], 'arreglo' => '');
            } elseif (!(int) $v['incrustable']) {
                $out[] = array('tipo' => 'incrustable', 'texto' => sprintf(__('«%s» no permite verse dentro de otras webs: en YouTube Studio › Detalles › Licencia, marca «Permitir insertar».', 'area-profesores'), $n), 'video' => (int) $v['id'], 'arreglo' => '');
            }
        }
        return $out;
    }

    /* ---------------------------------------------------------------------
     * Datos para ver los vídeos (familias y profesores)
     * ------------------------------------------------------------------- */

    private static function fecha_label($f) {
        return $f ? date_i18n('j \d\e F \d\e Y', strtotime($f . ' 12:00:00')) : '';
    }

    /**
     * Published events with their visible videos, newest first.
     *
     * @param array $destacar promotion ("2040A") => names to show ("Lucía", "Tu clase")
     */
    public static function datos($destacar = array()) {
        $out = array();
        foreach (self::eventos() as $e) {
            if (!self::es_visible($e)) {
                continue;
            }
            $videos = array();
            $tuyos = array();
            $dur = 0;
            foreach (self::videos_de($e['id']) as $v) {
                if (!self::video_visible($v)) {
                    continue;
                }
                $quien = array();
                foreach (self::promos($v['curso'], $e['fecha']) as $p) {
                    if (isset($destacar[$p])) {
                        $quien = array_merge($quien, (array) $destacar[$p]);
                    }
                }
                $quien = array_values(array_unique($quien));
                $tuyos = array_merge($tuyos, $quien);
                $dur += (int) $v['duracion'];
                $videos[] = array(
                    'v'    => $v['video_id'],
                    't'    => self::nombre_corto($v),
                    'yt'   => $v['titulo'],
                    'c'    => self::curso_label($v['curso']),
                    'd'    => (int) $v['duracion'],
                    'm'    => $v['miniatura'] !== '' ? $v['miniatura'] : 'https://i.ytimg.com/vi/' . rawurlencode($v['video_id']) . '/mqdefault.jpg',
                    'e'    => (int) $v['incrustable'],
                    'tuyo' => $quien,
                );
            }
            if (!$videos && $e['playlist_id'] === '') {
                continue;
            }
            $portada = '';
            foreach ($videos as $v) {
                if ($e['portada'] !== '' && $v['v'] === $e['portada']) {
                    $portada = $v['v'];
                }
            }
            if ($portada === '' && $videos) {
                $portada = $videos[0]['v'];
            }
            $out[] = array(
                'id'            => (int) $e['id'],
                'titulo'        => $e['titulo'],
                'fecha'         => (string) $e['fecha'],
                'fecha_label'   => self::fecha_label($e['fecha']),
                'curso_escolar' => self::curso_escolar_de($e['fecha']),
                'categoria'     => $e['categoria'],
                'descripcion'   => (string) $e['descripcion'],
                'lista'         => $e['playlist_id'],
                'portada'       => $portada !== '' ? 'https://i.ytimg.com/vi/' . rawurlencode($portada) . '/hqdefault.jpg' : '',
                'publicado'     => (string) $e['publicado'],
                'duracion'      => $dur,
                'videos'        => $videos,
                'tuyos'         => array_values(array_unique($tuyos)),
            );
        }
        return $out;
    }

    /** Promotions of the children of a family: promo => [first names]. */
    public static function destacar_familia($email) {
        $A = 'Area_Profesores_Alumnos';
        $out = array();
        $familias = $A::familias_por_email($email);
        if (!$familias) {
            return $out;
        }
        foreach ($A::alumnos_de_familias(wp_list_pluck($familias, 'id')) as $lista) {
            foreach ($lista as $a) {
                if (!in_array($a['estado'], array('alta', 'pendiente'), true)) {
                    continue;
                }
                $p = self::promo_actual($a['curso']);
                if ($p !== '') {
                    $partes = preg_split('/\s*,\s*/', $a['nombre']);
                    // "García López, Lucía" → "Lucía"; "Lucía García" → "Lucía".
                    $nombre = count($partes) > 1 ? $partes[1] : strtok($a['nombre'], ' ');
                    $out[$p][] = trim($nombre);
                }
            }
        }
        foreach ($out as $p => $n) {
            $out[$p] = array_values(array_unique($n));
        }
        return $out;
    }

    /** For a teacher: their tutoría's current promotion → "Tu clase". */
    public static function destacar_profesor($user_id) {
        $curso = (string) get_user_meta($user_id, Area_Profesores_Cursos::META_CURSO, true);
        $p = self::promo_actual($curso);
        return $p !== '' ? array($p => array(__('tu clase', 'area-profesores'))) : array();
    }

    /** Data of the "Vídeos" tab of the Área de Profesores. */
    public static function datos_portal($user_id) {
        if (!Area_Profesores_Pestanas::ve($user_id, 'videos')) {
            return null;
        }
        $s = self::ajustes();
        $gestion = self::puede_gestionar($user_id);
        return array(
            'eventos'   => self::datos(self::destacar_profesor($user_id)),
            'intro'     => $s['intro'],
            'aviso'     => $s['aviso'],
            'gestion'   => $gestion,
            'conectado' => Area_Profesores_YouTube::is_connected(),
            'anunciar'  => $gestion && Area_Profesores_Chat::puede_comunicados($user_id),
            'pendientes'=> $gestion ? self::contar_pendientes() : 0,
        );
    }

    /** Events with problems or drafts (counter of the tab for Comunicación). */
    public static function contar_pendientes() {
        $n = 0;
        foreach (self::eventos() as $e) {
            if ($e['estado'] === 'borrador' || ($e['estado'] === 'publicado' && self::problemas($e))) {
                $n++;
            }
        }
        return $n;
    }

    /* ---------------------------------------------------------------------
     * API del Área Familias
     * ------------------------------------------------------------------- */

    public function register_routes() {
        $api = Area_Profesores_API::get_instance();
        register_rest_route(Area_Profesores_API::NS, '/videos', array(
            'methods'             => 'GET',
            'callback'            => array($this, 'api_videos'),
            'permission_callback' => array($api, 'check_key'),
        ));
        register_rest_route(Area_Profesores_API::NS, '/videos/visto', array(
            'methods'             => 'POST',
            'callback'            => array($this, 'api_visto'),
            'permission_callback' => array($api, 'check_key'),
        ));
    }

    public function api_videos(WP_REST_Request $request) {
        $email = strtolower(sanitize_email((string) $request->get_param('email')));
        $s = self::ajustes();
        $response = rest_ensure_response(array(
            'version'    => 1,
            'actualizado'=> gmdate('c'),
            'intro'      => $s['intro'],
            'aviso'      => $s['aviso'],
            'dias_nuevo' => (int) $s['dias_nuevo'],
            'eventos'    => self::datos($email !== '' ? self::destacar_familia($email) : array()),
        ));
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    public function api_visto(WP_REST_Request $request) {
        $ok = self::registrar_vista(absint($request->get_param('evento_id')), sanitize_email((string) $request->get_param('email')));
        return rest_ensure_response(array('ok' => $ok));
    }

    /* ---------------------------------------------------------------------
     * Gestión (pestaña Vídeos › Gestionar): AJAX
     * ------------------------------------------------------------------- */

    private static function evento_gestion($e) {
        $videos = self::videos_de($e['id']);
        $filas = array();
        foreach ($videos as $v) {
            $filas[] = array(
                'id'          => (int) $v['id'],
                'video_id'    => $v['video_id'],
                'titulo'      => $v['titulo'],
                'nombre'      => self::nombre_corto($v),
                'nombre_yt'   => self::nombre_youtube($e, $v),
                'curso'       => $v['curso'],
                'detalle'     => $v['detalle'],
                'duracion'    => (int) $v['duracion'],
                'miniatura'   => $v['miniatura'] !== '' ? $v['miniatura'] : 'https://i.ytimg.com/vi/' . rawurlencode($v['video_id']) . '/mqdefault.jpg',
                'privacidad'  => $v['privacidad'],
                'visible'     => self::video_visible($v),
            );
        }
        $estado = $e['estado'];
        if ($estado === 'publicado' && !self::es_visible($e)) {
            $estado = 'programado';
        }
        return array(
            'id'          => (int) $e['id'],
            'titulo'      => $e['titulo'],
            'fecha'       => (string) $e['fecha'],
            'fecha_label' => self::fecha_label($e['fecha']),
            'curso_escolar' => self::curso_escolar_de($e['fecha']),
            'categoria'   => $e['categoria'],
            'descripcion' => (string) $e['descripcion'],
            'playlist_id' => $e['playlist_id'],
            'privacidad'  => $e['playlist_privacidad'],
            'portada'     => $e['portada'],
            'estado'      => $estado,
            'publicar_en' => (string) $e['publicar_en'],
            'publicado'   => (string) $e['publicado'],
            'sincronizado'=> (string) $e['sincronizado'],
            'vistas'      => self::vistas($e['id']),
            'videos'      => $filas,
            'problemas'   => self::problemas($e, $videos),
        );
    }

    private static function panel() {
        $out = array();
        foreach (self::eventos() as $e) {
            $g = self::evento_gestion($e);
            $g['total'] = count($g['videos']);
            $g['miniatura'] = $g['videos'] ? $g['videos'][0]['miniatura'] : '';
            unset($g['videos']);
            $out[] = $g;
        }
        return $out;
    }

    private static function fail($msg) {
        wp_send_json_error(array('message' => is_wp_error($msg) ? $msg->get_error_message() : $msg));
    }

    private static function crear_evento_fila($datos) {
        global $wpdb;
        $wpdb->insert(self::t('videos_eventos'), array_merge(array(
            'titulo'      => '',
            'fecha'       => current_time('Y-m-d'),
            'categoria'   => '',
            'descripcion' => '',
            'playlist_id' => '',
            'estado'      => 'borrador',
            'creado_por'  => get_current_user_id(),
            'creado'      => current_time('mysql'),
            'actualizado' => current_time('mysql'),
        ), $datos));
        return (int) $wpdb->insert_id;
    }

    /** "https://www.youtube.com/playlist?list=PLxxx" or the bare id → id. */
    public static function parse_lista($txt) {
        $txt = trim((string) $txt);
        if (preg_match('/[?&]list=([A-Za-z0-9_-]{10,64})/', $txt, $m)) {
            return $m[1];
        }
        return preg_match('/^[A-Za-z0-9_-]{10,64}$/', $txt) ? $txt : '';
    }

    public function ajax() {
        check_ajax_referer('area_profesores_nonce', 'nonce');
        $uid = get_current_user_id();
        if (!self::puede_gestionar($uid)) {
            self::fail(__('Solo las cuentas de Comunicación pueden gestionar los vídeos.', 'area-profesores'));
        }
        @set_time_limit(180);
        global $wpdb;
        $Y = 'Area_Profesores_YouTube';
        $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        $id = isset($_POST['evento']) ? absint($_POST['evento']) : 0;
        $e = $id ? self::get_evento($id) : null;
        if ($id && !$e) {
            self::fail(__('El evento ya no existe.', 'area-profesores'));
        }
        $txt = function ($k, $max = 200) {
            return isset($_POST[$k]) ? mb_substr(sanitize_text_field(wp_unslash($_POST[$k])), 0, $max) : '';
        };
        $fecha_ok = function ($f) {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) ? $f : current_time('Y-m-d');
        };

        switch ($op) {
            case 'panel':
                wp_send_json_success(array('eventos' => self::panel(), 'conectado' => $Y::is_connected(), 'canal' => $Y::get_settings()['canal_titulo']));

            case 'subidas':
                // Latest uploads that are not in any event (nor dismissed).
                if (!$Y::is_connected()) {
                    self::fail(__('El canal de YouTube no está conectado. Un administrador tiene que conectarlo en Área Profesores › Conexiones › YouTube.', 'area-profesores'));
                }
                $subidas = !empty($_POST['refrescar']) ? false : get_transient('ap_videos_subidas');
                if (!is_array($subidas)) {
                    $subidas = $Y::subidas(100);
                    if (is_wp_error($subidas)) {
                        self::fail($subidas);
                    }
                    set_transient('ap_videos_subidas', $subidas, 5 * MINUTE_IN_SECONDS);
                }
                $en = self::ids_en_eventos();
                $desc = array_flip(self::descartes()['videos']);
                $libres = array();
                foreach ($subidas as $v) {
                    if (!isset($en[$v['video_id']]) && !isset($desc[$v['video_id']])) {
                        $v['curso'] = self::adivinar_curso($v['titulo']);
                        $v['curso_label'] = self::curso_label($v['curso']);
                        $libres[] = $v;
                    }
                }
                wp_send_json_success(array('videos' => $libres, 'descartados' => count($desc)));

            case 'descartar':
                $d = self::descartes();
                $tipo = isset($_POST['tipo']) && $_POST['tipo'] === 'lista' ? 'listas' : 'videos';
                foreach ((array) (isset($_POST['ids']) ? wp_unslash($_POST['ids']) : array()) as $x) {
                    $x = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $x);
                    if ($x !== '' && !in_array($x, $d[$tipo], true)) {
                        $d[$tipo][] = $x;
                    }
                }
                if (!empty($_POST['restaurar'])) {
                    $d[$tipo] = array();
                }
                update_option(self::DESCARTES, $d, false);
                wp_send_json_success(array());

            case 'listas':
                // Playlists of the channel that are not events yet (to import the old ones).
                if (!$Y::is_connected()) {
                    self::fail(__('El canal de YouTube no está conectado.', 'area-profesores'));
                }
                $listas = $Y::listas();
                if (is_wp_error($listas)) {
                    self::fail($listas);
                }
                $ya = array_flip(array_filter((array) $wpdb->get_col("SELECT playlist_id FROM " . self::t('videos_eventos'))));
                $desc = array_flip(self::descartes()['listas']);
                $out = array();
                foreach ($listas as $l) {
                    if (!isset($ya[$l['id']])) {
                        $l['descartada'] = isset($desc[$l['id']]);
                        $l['fecha_dia'] = $l['fecha'] ? get_date_from_gmt(gmdate('Y-m-d H:i:s', strtotime($l['fecha'])), 'Y-m-d') : '';
                        $out[] = $l;
                    }
                }
                usort($out, function ($a, $b) {
                    return strcmp($b['fecha'], $a['fecha']);
                });
                wp_send_json_success(array('listas' => $out));

            case 'importar':
                // One playlist (from the channel or pasted) → event.
                $pid = self::parse_lista(isset($_POST['lista']) ? wp_unslash($_POST['lista']) : '');
                if ($pid === '') {
                    self::fail(__('No es una lista de YouTube válida. Pega la dirección de la lista (con «list=») o su ID.', 'area-profesores'));
                }
                if ($wpdb->get_var($wpdb->prepare("SELECT id FROM " . self::t('videos_eventos') . " WHERE playlist_id = %s", $pid))) {
                    self::fail(__('Esa lista ya está en los vídeos.', 'area-profesores'));
                }
                $titulo = $txt('titulo');
                $fecha = $fecha_ok($txt('fecha', 10));
                if ($Y::is_connected()) {
                    $l = $Y::lista($pid);
                    if (is_wp_error($l)) {
                        self::fail($l);
                    }
                    if ($l === null) {
                        self::fail(__('No se encuentra esa lista en YouTube.', 'area-profesores'));
                    }
                    if ($titulo === '') {
                        $titulo = $l['titulo'];
                    }
                }
                $nuevo = self::crear_evento_fila(array(
                    'titulo'      => $titulo !== '' ? $titulo : __('Evento sin título', 'area-profesores'),
                    'fecha'       => $fecha,
                    'categoria'   => $txt('categoria', 40),
                    'playlist_id' => $pid,
                    'estado'      => !empty($_POST['publicar']) ? 'publicado' : 'borrador',
                    'publicado'   => !empty($_POST['publicar']) ? current_time('mysql') : null,
                ));
                if ($Y::is_connected()) {
                    $r = self::sincronizar($nuevo);
                    if (is_wp_error($r)) {
                        wp_send_json_success(array('evento' => self::evento_gestion(self::get_evento($nuevo)), 'aviso' => $r->get_error_message()));
                    }
                }
                wp_send_json_success(array('evento' => self::evento_gestion(self::get_evento($nuevo))));

            case 'crear':
                // New event from some uploads: create the unlisted playlist and add them.
                if (!$Y::is_connected()) {
                    self::fail(__('El canal de YouTube no está conectado.', 'area-profesores'));
                }
                $titulo = $txt('titulo');
                if ($titulo === '') {
                    self::fail(__('Escribe el nombre del evento.', 'area-profesores'));
                }
                $ids = array_values(array_unique(array_filter(array_map(function ($x) {
                    return preg_replace('/[^A-Za-z0-9_-]/', '', (string) $x);
                }, (array) (isset($_POST['videos']) ? wp_unslash($_POST['videos']) : array())))));
                if (!$ids) {
                    self::fail(__('Elige al menos un vídeo.', 'area-profesores'));
                }
                $desc = isset($_POST['descripcion']) ? sanitize_textarea_field(wp_unslash($_POST['descripcion'])) : '';
                $pid = $Y::crear_lista($titulo, $desc);
                if (is_wp_error($pid)) {
                    self::fail($pid);
                }
                $fallos = array();
                foreach ($ids as $vid) {
                    $r = $Y::anadir($pid, $vid);
                    if (is_wp_error($r)) {
                        $fallos[] = $vid . ': ' . $r->get_error_message();
                    }
                }
                $nuevo = self::crear_evento_fila(array(
                    'titulo'      => $titulo,
                    'fecha'       => $fecha_ok($txt('fecha', 10)),
                    'categoria'   => $txt('categoria', 40),
                    'descripcion' => $desc,
                    'playlist_id' => $pid,
                    'playlist_privacidad' => 'unlisted',
                ));
                $r = self::sincronizar($nuevo);
                delete_transient('ap_videos_subidas');
                wp_send_json_success(array(
                    'evento' => self::evento_gestion(self::get_evento($nuevo)),
                    'aviso'  => trim(($fallos ? __('No se pudieron añadir algunos vídeos: ', 'area-profesores') . implode('; ', $fallos) : '') . (is_wp_error($r) ? ' ' . $r->get_error_message() : '')),
                ));

            case 'evento':
                if (!$e) {
                    self::fail(__('Evento no encontrado.', 'area-profesores'));
                }
                wp_send_json_success(array('evento' => self::evento_gestion($e)));

            case 'sincronizar':
                if (!$e) {
                    self::fail(__('Evento no encontrado.', 'area-profesores'));
                }
                $r = self::sincronizar($id);
                if (is_wp_error($r)) {
                    self::fail($r);
                }
                wp_send_json_success(array('evento' => self::evento_gestion(self::get_evento($id)), 'mensaje' => __('Actualizado desde YouTube.', 'area-profesores')));

            case 'guardar':
                if (!$e) {
                    self::fail(__('Evento no encontrado.', 'area-profesores'));
                }
                $titulo = $txt('titulo');
                $wpdb->update(self::t('videos_eventos'), array(
                    'titulo'      => $titulo !== '' ? $titulo : $e['titulo'],
                    'fecha'       => $fecha_ok($txt('fecha', 10)),
                    'categoria'   => $txt('categoria', 40),
                    'descripcion' => isset($_POST['descripcion']) ? sanitize_textarea_field(wp_unslash($_POST['descripcion'])) : '',
                    'portada'     => preg_replace('/[^A-Za-z0-9_-]/', '', $txt('portada', 20)),
                    'actualizado' => current_time('mysql'),
                ), array('id' => $id));
                // Course and detail of each video.
                $filas = array();
                foreach (self::videos_de($id) as $v) {
                    $filas[(int) $v['id']] = $v;
                }
                $vd = isset($_POST['videos']) && is_array($_POST['videos']) ? wp_unslash($_POST['videos']) : array();
                foreach ($vd as $vid => $x) {
                    $vid = absint($vid);
                    if (!isset($filas[$vid]) || !is_array($x)) {
                        continue;
                    }
                    $curso = isset($x['curso']) ? sanitize_text_field($x['curso']) : '';
                    $wpdb->update(self::t('videos'), array(
                        'curso'   => self::curso_valido($curso) ? $curso : '',
                        'detalle' => isset($x['detalle']) ? mb_substr(sanitize_text_field($x['detalle']), 0, 150) : '',
                    ), array('id' => $vid));
                }
                // Order: also in the YouTube playlist (so that it stays after reading it again).
                $aviso = '';
                $orden = array_values(array_filter(array_map('absint', (array) (isset($_POST['orden']) ? wp_unslash($_POST['orden']) : array())), function ($x) use ($filas) {
                    return isset($filas[$x]);
                }));
                if ($orden && count($orden) === count($filas)) {
                    $sim = array_keys($filas); // current order (rows come ordered by position)
                    foreach ($orden as $pos => $rid) {
                        if ($sim[$pos] !== $rid) {
                            if ($Y::is_connected() && $e['playlist_id'] !== '' && $filas[$rid]['item_id'] !== '') {
                                $r = $Y::mover($filas[$rid]['item_id'], $e['playlist_id'], $filas[$rid]['video_id'], $pos);
                                if (is_wp_error($r)) {
                                    $aviso = __('El orden no se ha podido cambiar en YouTube: ', 'area-profesores') . $r->get_error_message();
                                    break;
                                }
                            }
                            array_splice($sim, array_search($rid, $sim, true), 1);
                            array_splice($sim, $pos, 0, array($rid));
                        }
                    }
                    if ($aviso === '') {
                        foreach ($orden as $pos => $rid) {
                            $wpdb->update(self::t('videos'), array('posicion' => $pos), array('id' => $rid));
                        }
                    }
                }
                wp_send_json_success(array('evento' => self::evento_gestion(self::get_evento($id)), 'mensaje' => __('Guardado.', 'area-profesores'), 'aviso' => $aviso));

            case 'anadir':
                if (!$e || $e['playlist_id'] === '' || !$Y::is_connected()) {
                    self::fail(__('No se pueden añadir vídeos: el evento no tiene lista o el canal no está conectado.', 'area-profesores'));
                }
                $fallos = array();
                foreach ((array) (isset($_POST['videos']) ? wp_unslash($_POST['videos']) : array()) as $vid) {
                    $vid = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $vid);
                    if ($vid === '') {
                        continue;
                    }
                    $r = $Y::anadir($e['playlist_id'], $vid);
                    if (is_wp_error($r)) {
                        $fallos[] = $r->get_error_message();
                    }
                }
                self::sincronizar($id);
                delete_transient('ap_videos_subidas');
                wp_send_json_success(array('evento' => self::evento_gestion(self::get_evento($id)), 'aviso' => $fallos ? implode(' ', array_unique($fallos)) : ''));

            case 'quitar_video':
                $rid = isset($_POST['video']) ? absint($_POST['video']) : 0;
                $v = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t('videos') . " WHERE id = %d AND evento_id = %d", $rid, $id), ARRAY_A);
                if (!$e || !$v) {
                    self::fail(__('Vídeo no encontrado.', 'area-profesores'));
                }
                if ($v['item_id'] !== '' && $Y::is_connected()) {
                    $r = $Y::quitar($v['item_id']);
                    if (is_wp_error($r) && (int) (isset($r->get_error_data()['status']) ? $r->get_error_data()['status'] : 0) !== 404) {
                        self::fail($r);
                    }
                }
                $wpdb->delete(self::t('videos'), array('id' => $rid));
                delete_transient('ap_videos_subidas');
                wp_send_json_success(array('evento' => self::evento_gestion(self::get_evento($id)), 'mensaje' => __('Vídeo quitado de la lista (sigue en el canal).', 'area-profesores')));

            case 'ocultar_video':
                $rid = isset($_POST['video']) ? absint($_POST['video']) : 0;
                $v = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t('videos') . " WHERE id = %d AND evento_id = %d", $rid, $id), ARRAY_A);
                if (!$v) {
                    self::fail(__('Vídeo no encontrado.', 'area-profesores'));
                }
                $r = $Y::ocultar_video($v['video_id']);
                if (is_wp_error($r)) {
                    self::fail($r);
                }
                $wpdb->update(self::t('videos'), array('privacidad' => 'unlisted'), array('id' => $rid));
                wp_send_json_success(array('evento' => self::evento_gestion(self::get_evento($id)), 'mensaje' => __('El vídeo ahora es oculto en YouTube.', 'area-profesores')));

            case 'ocultar_lista':
                if (!$e || $e['playlist_id'] === '') {
                    self::fail(__('Evento no encontrado.', 'area-profesores'));
                }
                $l = $Y::lista($e['playlist_id']);
                if (is_wp_error($l) || !$l) {
                    self::fail(is_wp_error($l) ? $l : __('La lista ya no existe en YouTube.', 'area-profesores'));
                }
                $r = $Y::actualizar_lista($e['playlist_id'], $l['titulo'], $l['descripcion'], 'unlisted');
                if (is_wp_error($r)) {
                    self::fail($r);
                }
                $wpdb->update(self::t('videos_eventos'), array('playlist_privacidad' => 'unlisted'), array('id' => $id));
                wp_send_json_success(array('evento' => self::evento_gestion(self::get_evento($id)), 'mensaje' => __('La lista ahora es oculta en YouTube.', 'area-profesores')));

            case 'nombres':
                // Rename the playlist (event) and every video with a course / detail on YouTube.
                if (!$e || $e['playlist_id'] === '' || !$Y::is_connected()) {
                    self::fail(__('El evento no tiene lista o el canal no está conectado.', 'area-profesores'));
                }
                $hechos = 0;
                $fallos = array();
                $l = $Y::lista($e['playlist_id']);
                if ($l && !is_wp_error($l) && ($l['titulo'] !== $e['titulo'] || ($e['descripcion'] !== '' && $l['descripcion'] !== $e['descripcion']))) {
                    $r = $Y::actualizar_lista($e['playlist_id'], $e['titulo'], $e['descripcion'] !== '' ? $e['descripcion'] : $l['descripcion'], $l['privacidad'] === 'public' ? 'unlisted' : $l['privacidad']);
                    if (is_wp_error($r)) {
                        $fallos[] = $r->get_error_message();
                    } else {
                        $hechos++;
                    }
                }
                foreach (self::videos_de($id) as $v) {
                    $nombre = self::nombre_youtube($e, $v);
                    if ($nombre !== '' && $nombre !== $v['titulo'] && (int) $v['disponible']) {
                        $r = $Y::renombrar_video($v['video_id'], $nombre);
                        if (is_wp_error($r)) {
                            $fallos[] = $r->get_error_message();
                            if (isset($r->get_error_data()['razon']) && $r->get_error_data()['razon'] === 'quotaExceeded') {
                                break;
                            }
                        } else {
                            $wpdb->update(self::t('videos'), array('titulo' => $nombre), array('id' => $v['id']));
                            $hechos++;
                        }
                    }
                }
                wp_send_json_success(array(
                    'evento'  => self::evento_gestion(self::get_evento($id)),
                    'mensaje' => $hechos ? sprintf(_n('%d nombre cambiado en YouTube.', '%d nombres cambiados en YouTube.', $hechos, 'area-profesores'), $hechos) : __('Los nombres de YouTube ya estaban al día.', 'area-profesores'),
                    'aviso'   => $fallos ? implode(' ', array_unique($fallos)) : '',
                ));

            case 'publicar':
                if (!$e) {
                    self::fail(__('Evento no encontrado.', 'area-profesores'));
                }
                $cuando = $txt('cuando', 20); // '' = now, or "Y-m-d H:i"
                $ts = $cuando !== '' ? strtotime($cuando) : 0;
                if ($cuando !== '' && (!$ts || $ts <= current_time('timestamp'))) {
                    self::fail(__('Elige un día y una hora futuros.', 'area-profesores'));
                }
                // Public lists / videos must be hidden before publishing.
                foreach (self::problemas($e) as $p) {
                    if (in_array($p['tipo'], array('publica', 'publico'), true)) {
                        self::fail(__('Antes de publicar, pasa a «oculto» lo que está en público (botón «Arreglar» en los avisos).', 'area-profesores'));
                    }
                }
                $wpdb->update(self::t('videos_eventos'), array(
                    'estado'      => 'publicado',
                    'publicar_en' => $ts ? gmdate('Y-m-d H:i:s', $ts) : null,
                    'publicado'   => $ts ? gmdate('Y-m-d H:i:s', $ts) : current_time('mysql'),
                    'actualizado' => current_time('mysql'),
                ), array('id' => $id));
                $e = self::get_evento($id);
                $s = self::ajustes();
                $vars = array('{evento}' => $e['titulo'], '{enlace}' => self::enlace_familias(), '{fecha}' => self::fecha_label($e['fecha']));
                wp_send_json_success(array(
                    'evento'  => self::evento_gestion($e),
                    'mensaje' => $ts ? sprintf(__('Programado: las familias lo verán desde el %s.', 'area-profesores'), date_i18n('j \d\e F \a \l\a\s H:i', $ts)) : __('Publicado: ya lo ven las familias en el Área Familias y el profesorado en esta pestaña.', 'area-profesores'),
                    'comunicado' => array('titulo' => strtr($s['com_titulo'], $vars), 'mensaje' => strtr($s['com_texto'], $vars)),
                ));

            case 'despublicar':
                if (!$e) {
                    self::fail(__('Evento no encontrado.', 'area-profesores'));
                }
                $wpdb->update(self::t('videos_eventos'), array('estado' => 'oculto', 'publicar_en' => null, 'actualizado' => current_time('mysql')), array('id' => $id));
                wp_send_json_success(array('evento' => self::evento_gestion(self::get_evento($id)), 'mensaje' => __('Retirado del Área Familias (no se borra nada de YouTube).', 'area-profesores')));

            case 'comunicado':
                if (!$e) {
                    self::fail(__('Evento no encontrado.', 'area-profesores'));
                }
                $s = self::ajustes();
                $vars = array('{evento}' => $e['titulo'], '{enlace}' => self::enlace_familias(), '{fecha}' => self::fecha_label($e['fecha']));
                wp_send_json_success(array('comunicado' => array('titulo' => strtr($s['com_titulo'], $vars), 'mensaje' => strtr($s['com_texto'], $vars))));

            case 'borrar':
                if (!$e) {
                    self::fail(__('Evento no encontrado.', 'area-profesores'));
                }
                $wpdb->delete(self::t('videos'), array('evento_id' => $id));
                $wpdb->delete(self::t('videos_vistas'), array('evento_id' => $id));
                $wpdb->delete(self::t('videos_eventos'), array('id' => $id));
                delete_transient('ap_videos_subidas');
                wp_send_json_success(array('mensaje' => __('Evento borrado de la web. La lista y los vídeos siguen en YouTube.', 'area-profesores')));
        }
        self::fail(__('Acción no válida.', 'area-profesores'));
    }

    /* ---------------------------------------------------------------------
     * Revisión diaria
     * ------------------------------------------------------------------- */

    public static function revision_diaria() {
        if (!Area_Profesores_YouTube::is_connected()) {
            return;
        }
        // 1. Read the published events again and look for problems.
        $lineas = array();
        $firma = array();
        foreach (self::eventos() as $e) {
            if ($e['estado'] !== 'publicado' || $e['playlist_id'] === '') {
                continue;
            }
            if (is_wp_error(self::sincronizar($e['id']))) {
                continue;
            }
            $e = self::get_evento($e['id']);
            foreach (self::problemas($e) as $p) {
                if ($p['tipo'] === 'procesando') {
                    continue;
                }
                $firma[] = $e['id'] . ':' . $p['tipo'] . ':' . $p['video'];
                $lineas[] = '- ' . $e['titulo'] . ': ' . $p['texto'];
            }
        }
        sort($firma);
        $f = md5(implode('|', $firma));
        if ($lineas && get_option('ap_videos_firma_problemas') !== $f) {
            Area_Profesores_Correos::enviar('videos_problemas', array(), array(
                'problemas' => implode("\n", $lineas),
                'enlace'    => self::url_pestana(),
            ));
        }
        update_option('ap_videos_firma_problemas', $f, false);

        // 2. New uploads that are not in any event.
        $subidas = Area_Profesores_YouTube::subidas(50);
        if (is_wp_error($subidas)) {
            return;
        }
        delete_transient('ap_videos_subidas');
        $en = self::ids_en_eventos();
        $desc = array_flip(self::descartes()['videos']);
        $ultimo = (string) get_option('ap_videos_ultima_subida_avisada', '');
        $nuevos = array();
        $max = $ultimo;
        foreach ($subidas as $v) {
            if ($v['subido'] > $ultimo && !isset($en[$v['video_id']]) && !isset($desc[$v['video_id']])) {
                $nuevos[] = '- ' . $v['titulo'];
                $max = max($max, $v['subido']);
            }
        }
        if ($ultimo === '') {
            // First run: start counting from now (the old uploads are imported by hand).
            update_option('ap_videos_ultima_subida_avisada', $subidas ? $subidas[0]['subido'] : gmdate('c'), false);
            return;
        }
        if ($nuevos) {
            Area_Profesores_Correos::enviar('videos_nuevos', array(), array(
                'numero' => count($nuevos),
                'videos' => implode("\n", $nuevos),
                'enlace' => self::url_pestana(),
            ));
            update_option('ap_videos_ultima_subida_avisada', $max, false);
        }
    }

    public static function url_pestana() {
        $id = absint(Area_Profesores_Admin::get_setting('area_page_id', 0));
        $u = $id ? get_permalink($id) : home_url('/');
        return strtok((string) $u, '#') . '#videos';
    }

    /* ---------------------------------------------------------------------
     * Backend: Área Profesores › Vídeos (ajustes)
     * ------------------------------------------------------------------- */

    public function register_menu() {
        add_submenu_page('area-profesores', __('Vídeos de los eventos', 'area-profesores'), __('Vídeos', 'area-profesores'), 'manage_options', self::SLUG, array($this, 'render'));
    }

    public function render() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $s = self::ajustes();
        $eventos = self::eventos();
        $conectado = Area_Profesores_YouTube::is_connected();
        $canal = Area_Profesores_YouTube::get_settings();
        $flash = get_transient('ap_videos_flash_' . get_current_user_id());
        if ($flash) {
            delete_transient('ap_videos_flash_' . get_current_user_id());
        }
        include AREA_PROFESORES_PLUGIN_DIR . 'templates/admin-videos.php';
    }

    public function handle_save() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para realizar esta acción.', 'area-profesores'));
        }
        check_admin_referer('ap_videos_guardar');
        $msg = __('Ajustes de los vídeos guardados.', 'area-profesores');
        if (!empty($_POST['revisar'])) {
            self::revision_diaria();
            $msg = __('Revisión hecha: si había algún problema nuevo o vídeos nuevos sin evento, se ha enviado el aviso por correo.', 'area-profesores');
        } else {
            $p = function ($k) {
                return isset($_POST[$k]) ? sanitize_textarea_field(wp_unslash($_POST[$k])) : '';
            };
            update_option(self::OPTION, array(
                'intro'      => $p('intro'),
                'aviso'      => $p('aviso'),
                'plantilla'  => trim($p('plantilla')) !== '' ? trim($p('plantilla')) : '{evento} · {curso} · {detalle}',
                'com_titulo' => $p('com_titulo'),
                'com_texto'  => $p('com_texto'),
                'dias_nuevo' => isset($_POST['dias_nuevo']) ? max(0, min(365, absint($_POST['dias_nuevo']))) : 30,
                'categorias' => $p('categorias'),
            ), false);
        }
        set_transient('ap_videos_flash_' . get_current_user_id(), $msg, 120);
        wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
        exit;
    }
}
