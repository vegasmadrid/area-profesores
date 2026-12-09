<?php
/**
 * Conexión con el canal de YouTube del colegio (YouTube Data API v3).
 *
 * The school's channel is a Brand Account that belongs to a personal Google
 * account, so this connection uses its OWN Google Cloud project (external,
 * "In production") and not the Workspace project of Google Chat: a personal
 * account cannot authorise an "Internal" app, and changing that project would
 * break the other connections. When connecting, Google asks for the personal
 * account and then lets you choose the channel (the brand account).
 *
 * Área Profesores › Conexiones › 5. YouTube. The token is stored once; the
 * people of Comunicación never need the password of the channel.
 *
 * Quota (10.000 units a day for free): reading costs 1 unit per call (50 items),
 * creating a list, adding / moving / removing a video or renaming costs 50.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Area_Profesores_YouTube {

    const OPTION = 'ap_youtube';
    const API    = 'https://www.googleapis.com/youtube/v3';
    const SCOPE  = 'https://www.googleapis.com/auth/youtube';

    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Same redirect address as the Google Chat connection (admin-post.php): our
        // callback runs first and only takes the requests whose "state" is ours.
        add_action('admin_post', array($this, 'handle_callback'), 5);
        add_action('admin_post_ap_youtube_save', array($this, 'handle_save'));
        add_action('admin_post_ap_youtube_connect', array($this, 'handle_connect'));
        add_action('admin_post_ap_youtube_disconnect', array($this, 'handle_disconnect'));
    }

    /* ---------------------------------------------------------------------
     * Ajustes
     * ------------------------------------------------------------------- */

    public static function get_settings() {
        $s = get_option(self::OPTION, array());
        return array_merge(array(
            'client_id'     => '',
            'client_secret' => '',
            'refresh_token' => '',
            'access_token'  => '',
            'expires_at'    => 0,
            'canal_id'      => '',
            'canal_titulo'  => '',
            'canal_foto'    => '',
            'canal_url'     => '',
            'subidas_id'    => '', // "uploads" playlist of the channel
            'conectado'     => '', // date
            'error'         => '', // last error renewing the access
        ), is_array($s) ? $s : array());
    }

    private static function save_settings($s) {
        update_option(self::OPTION, $s, false);
    }

    public static function is_configured() {
        $s = self::get_settings();
        return $s['client_id'] !== '' && $s['client_secret'] !== '';
    }

    public static function is_connected() {
        $s = self::get_settings();
        return self::is_configured() && $s['refresh_token'] !== '' && $s['canal_id'] !== '';
    }

    public static function get_redirect_uri() {
        return admin_url('admin-post.php');
    }

    private static function back($msg, $type = 'success') {
        Area_Profesores_Conexiones::flash($msg, $type);
        wp_safe_redirect(Area_Profesores_Conexiones::url('ap-youtube'));
        exit;
    }

    public function handle_save() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para realizar esta acción.', 'area-profesores'));
        }
        check_admin_referer('ap_youtube_save');
        $s = self::get_settings();
        $id = isset($_POST['client_id']) ? trim(sanitize_text_field(wp_unslash($_POST['client_id']))) : '';
        $secret = isset($_POST['client_secret']) ? trim(sanitize_text_field(wp_unslash($_POST['client_secret']))) : '';
        if ($id !== $s['client_id']) {
            // Other project: the stored permission no longer applies.
            $s['refresh_token'] = '';
            $s['access_token'] = '';
            $s['canal_id'] = '';
        }
        $s['client_id'] = $id;
        if ($secret !== '') {
            $s['client_secret'] = $secret;
        }
        self::save_settings($s);
        self::back(__('Credenciales de YouTube guardadas. Ahora pulsa «Conectar el canal».', 'area-profesores'));
    }

    public function handle_connect() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para realizar esta acción.', 'area-profesores'));
        }
        check_admin_referer('ap_youtube_connect');
        if (!self::is_configured()) {
            self::back(__('Primero guarda el ID y el secreto de cliente del proyecto de YouTube.', 'area-profesores'), 'error');
        }
        $s = self::get_settings();
        $state = 'yt' . wp_generate_password(24, false, false);
        set_transient('ap_youtube_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS);
        $args = array(
            'client_id'     => rawurlencode($s['client_id']),
            'redirect_uri'  => rawurlencode(self::get_redirect_uri()),
            'response_type' => 'code',
            'scope'         => rawurlencode(self::SCOPE),
            'access_type'   => 'offline',
            // select_account: Google shows the personal account and then the channels (brand accounts).
            'prompt'        => rawurlencode('consent select_account'),
            'state'         => rawurlencode($state),
        );
        wp_redirect(add_query_arg($args, 'https://accounts.google.com/o/oauth2/v2/auth'));
        exit;
    }

    public function handle_callback() {
        if (!isset($_GET['state']) || (!isset($_GET['code']) && !isset($_GET['error'])) || !is_user_logged_in()) {
            return;
        }
        $esperado = get_transient('ap_youtube_state_' . get_current_user_id());
        if (!$esperado || !hash_equals((string) $esperado, (string) wp_unslash($_GET['state']))) {
            return; // Not ours: the Google Chat connection handles it.
        }
        delete_transient('ap_youtube_state_' . get_current_user_id());
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para realizar esta acción.', 'area-profesores'));
        }
        if (isset($_GET['error'])) {
            self::back(sprintf(__('Google no ha autorizado la conexión con YouTube: %s', 'area-profesores'), sanitize_text_field(wp_unslash($_GET['error']))), 'error');
        }

        $s = self::get_settings();
        $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
            'timeout' => 20,
            'body'    => array(
                'code'          => sanitize_text_field(wp_unslash($_GET['code'])),
                'client_id'     => $s['client_id'],
                'client_secret' => $s['client_secret'],
                'redirect_uri'  => self::get_redirect_uri(),
                'grant_type'    => 'authorization_code',
            ),
        ));
        $data = is_wp_error($response) ? array() : json_decode(wp_remote_retrieve_body($response), true);
        if (empty($data['access_token'])) {
            $err = is_wp_error($response) ? $response->get_error_message() : (isset($data['error_description']) ? $data['error_description'] : (isset($data['error']) ? $data['error'] : 'desconocido'));
            self::back(sprintf(__('No se pudo completar la conexión con YouTube: %s', 'area-profesores'), $err), 'error');
        }
        if (empty($data['refresh_token'])) {
            self::back(__('Google no ha devuelto un permiso permanente. Quita el acceso de la aplicación en tu cuenta de Google (Seguridad › Aplicaciones de terceros) y vuelve a conectar.', 'area-profesores'), 'error');
        }
        $s['access_token'] = $data['access_token'];
        $s['expires_at'] = time() + (isset($data['expires_in']) ? (int) $data['expires_in'] : 3500) - 60;
        $s['refresh_token'] = $data['refresh_token'];
        $s['error'] = '';
        self::save_settings($s);

        // The channel chosen when connecting.
        $r = self::request('GET', '/channels', array('mine' => 'true', 'part' => 'snippet,contentDetails'));
        if (is_wp_error($r) || empty($r['items'][0])) {
            $s['refresh_token'] = '';
            self::save_settings($s);
            self::back(is_wp_error($r) ? $r->get_error_message() : __('La cuenta elegida no tiene canal de YouTube. Vuelve a conectar y elige el canal del colegio.', 'area-profesores'), 'error');
        }
        $c = $r['items'][0];
        $s['canal_id'] = (string) $c['id'];
        $s['canal_titulo'] = (string) $c['snippet']['title'];
        $s['canal_foto'] = isset($c['snippet']['thumbnails']['default']['url']) ? (string) $c['snippet']['thumbnails']['default']['url'] : '';
        $s['canal_url'] = 'https://www.youtube.com/channel/' . $s['canal_id'];
        $s['subidas_id'] = isset($c['contentDetails']['relatedPlaylists']['uploads']) ? (string) $c['contentDetails']['relatedPlaylists']['uploads'] : '';
        $s['conectado'] = current_time('mysql');
        self::save_settings($s);
        delete_transient('ap_videos_subidas');
        self::back(sprintf(__('Canal de YouTube conectado: %s.', 'area-profesores'), $s['canal_titulo']));
    }

    public function handle_disconnect() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para realizar esta acción.', 'area-profesores'));
        }
        check_admin_referer('ap_youtube_disconnect');
        $s = self::get_settings();
        if ($s['refresh_token'] !== '') {
            wp_remote_post('https://oauth2.googleapis.com/revoke', array('timeout' => 10, 'body' => array('token' => $s['refresh_token'])));
        }
        foreach (array('refresh_token', 'access_token', 'canal_id', 'canal_titulo', 'canal_foto', 'canal_url', 'subidas_id', 'conectado', 'error') as $k) {
            $s[$k] = '';
        }
        self::save_settings($s);
        self::back(__('Canal de YouTube desconectado. Los vídeos ya publicados se siguen viendo; para crear listas o ver los avisos hay que volver a conectarlo.', 'area-profesores'));
    }

    /* ---------------------------------------------------------------------
     * Peticiones
     * ------------------------------------------------------------------- */

    private static function get_access_token() {
        $s = self::get_settings();
        if (!self::is_configured() || $s['refresh_token'] === '') {
            return new WP_Error('youtube', __('El canal de YouTube no está conectado (Área Profesores › Conexiones › YouTube).', 'area-profesores'));
        }
        if ($s['access_token'] !== '' && (int) $s['expires_at'] > time()) {
            return $s['access_token'];
        }
        $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
            'timeout' => 20,
            'body'    => array(
                'client_id'     => $s['client_id'],
                'client_secret' => $s['client_secret'],
                'refresh_token' => $s['refresh_token'],
                'grant_type'    => 'refresh_token',
            ),
        ));
        $data = is_wp_error($response) ? array() : json_decode(wp_remote_retrieve_body($response), true);
        if (empty($data['access_token'])) {
            $err = is_wp_error($response) ? $response->get_error_message() : (isset($data['error_description']) ? $data['error_description'] : __('permiso revocado o caducado', 'area-profesores'));
            if (!is_wp_error($response)) {
                $s['error'] = $err;
                self::save_settings($s);
            }
            return new WP_Error('youtube', sprintf(__('No se pudo renovar el acceso a YouTube (%s). Un administrador tiene que volver a conectar el canal en Conexiones.', 'area-profesores'), $err));
        }
        $s['access_token'] = $data['access_token'];
        $s['expires_at'] = time() + (isset($data['expires_in']) ? (int) $data['expires_in'] : 3500) - 60;
        $s['error'] = '';
        self::save_settings($s);
        return $s['access_token'];
    }

    /**
     * @return array|WP_Error decoded JSON
     */
    private static function request($method, $path, $query = array(), $body = null) {
        $token = self::get_access_token();
        if (is_wp_error($token)) {
            return $token;
        }
        $args = array(
            'method'  => $method,
            'timeout' => 25,
            'headers' => array('Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'),
        );
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json; charset=UTF-8';
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request(add_query_arg(array_map('rawurlencode', $query), self::API . $path), $args);
        if (is_wp_error($response)) {
            return new WP_Error('youtube', sprintf(__('No se pudo conectar con YouTube: %s', 'area-profesores'), $response->get_error_message()));
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            $razon = isset($data['error']['errors'][0]['reason']) ? $data['error']['errors'][0]['reason'] : '';
            $msg = isset($data['error']['message']) ? wp_strip_all_tags($data['error']['message']) : wp_remote_retrieve_response_message($response);
            if ($razon === 'quotaExceeded') {
                $msg = __('Se ha agotado el cupo diario de la API de YouTube. Vuelve a intentarlo mañana (se renueva a las 9:00).', 'area-profesores');
            } elseif ($code === 401) {
                $msg = __('YouTube ha rechazado el permiso. Un administrador tiene que volver a conectar el canal en Conexiones.', 'area-profesores');
            } elseif ($code === 404) {
                $msg = __('No se encuentra en YouTube (puede que se haya borrado).', 'area-profesores') . ' ' . $msg;
            }
            return new WP_Error('youtube', $msg, array('status' => $code, 'razon' => $razon));
        }
        return is_array($data) ? $data : array();
    }

    /** All pages of a list call. */
    private static function todas($path, $query, $max_paginas = 20) {
        $items = array();
        $query['maxResults'] = 50;
        for ($i = 0; $i < $max_paginas; $i++) {
            $r = self::request('GET', $path, $query);
            if (is_wp_error($r)) {
                return $r;
            }
            $items = array_merge($items, isset($r['items']) ? $r['items'] : array());
            if (empty($r['nextPageToken'])) {
                break;
            }
            $query['pageToken'] = $r['nextPageToken'];
        }
        return $items;
    }

    /* ---------------------------------------------------------------------
     * Lectura
     * ------------------------------------------------------------------- */

    /** Best thumbnail URL of a "thumbnails" object. */
    public static function miniatura($thumbs) {
        foreach (array('medium', 'high', 'standard', 'default') as $k) {
            if (!empty($thumbs[$k]['url'])) {
                return (string) $thumbs[$k]['url'];
            }
        }
        return '';
    }

    /** ISO 8601 duration (PT1H2M3S) → seconds. */
    public static function segundos($iso) {
        if (!preg_match('/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', (string) $iso, $m)) {
            return 0;
        }
        return (int) (isset($m[1]) ? $m[1] : 0) * 86400 + (int) (isset($m[2]) ? $m[2] : 0) * 3600 + (int) (isset($m[3]) ? $m[3] : 0) * 60 + (int) (isset($m[4]) ? $m[4] : 0);
    }

    /**
     * Playlists of the channel (including unlisted and private).
     *
     * @return array|WP_Error list of { id, titulo, descripcion, privacidad, total, fecha, miniatura }
     */
    public static function listas() {
        $items = self::todas('/playlists', array('mine' => 'true', 'part' => 'snippet,status,contentDetails'));
        if (is_wp_error($items)) {
            return $items;
        }
        $out = array();
        foreach ($items as $p) {
            $out[] = array(
                'id'          => (string) $p['id'],
                'titulo'      => (string) $p['snippet']['title'],
                'descripcion' => isset($p['snippet']['description']) ? (string) $p['snippet']['description'] : '',
                'privacidad'  => isset($p['status']['privacyStatus']) ? (string) $p['status']['privacyStatus'] : '',
                'total'       => isset($p['contentDetails']['itemCount']) ? (int) $p['contentDetails']['itemCount'] : 0,
                'fecha'       => isset($p['snippet']['publishedAt']) ? (string) $p['snippet']['publishedAt'] : '',
                'miniatura'   => isset($p['snippet']['thumbnails']) ? self::miniatura($p['snippet']['thumbnails']) : '',
            );
        }
        return $out;
    }

    /** One playlist (null if it no longer exists). */
    public static function lista($playlist_id) {
        $r = self::request('GET', '/playlists', array('id' => $playlist_id, 'part' => 'snippet,status,contentDetails'));
        if (is_wp_error($r)) {
            return $r;
        }
        if (empty($r['items'][0])) {
            return null;
        }
        $p = $r['items'][0];
        return array(
            'id'          => (string) $p['id'],
            'titulo'      => (string) $p['snippet']['title'],
            'descripcion' => isset($p['snippet']['description']) ? (string) $p['snippet']['description'] : '',
            'privacidad'  => isset($p['status']['privacyStatus']) ? (string) $p['status']['privacyStatus'] : '',
        );
    }

    /**
     * Videos of a playlist in order.
     *
     * @return array|WP_Error list of { item_id, video_id, posicion, titulo }
     */
    public static function elementos($playlist_id) {
        $items = self::todas('/playlistItems', array('playlistId' => $playlist_id, 'part' => 'snippet,contentDetails'));
        if (is_wp_error($items)) {
            return $items;
        }
        $out = array();
        foreach ($items as $it) {
            $out[] = array(
                'item_id'  => (string) $it['id'],
                'video_id' => (string) $it['contentDetails']['videoId'],
                'posicion' => isset($it['snippet']['position']) ? (int) $it['snippet']['position'] : count($out),
                'titulo'   => (string) $it['snippet']['title'],
            );
        }
        usort($out, function ($a, $b) {
            return $a['posicion'] <=> $b['posicion'];
        });
        return $out;
    }

    /**
     * Details of some videos (those that do not exist are not returned).
     *
     * @return array|WP_Error video_id => { titulo, duracion, miniatura, privacidad, incrustable, subido }
     */
    public static function videos($ids) {
        $ids = array_values(array_unique(array_filter(array_map('strval', (array) $ids))));
        $out = array();
        foreach (array_chunk($ids, 50) as $lote) {
            $r = self::request('GET', '/videos', array('id' => implode(',', $lote), 'part' => 'snippet,contentDetails,status', 'maxResults' => 50));
            if (is_wp_error($r)) {
                return $r;
            }
            foreach ((array) (isset($r['items']) ? $r['items'] : array()) as $v) {
                $out[(string) $v['id']] = array(
                    'titulo'      => (string) $v['snippet']['title'],
                    'duracion'    => self::segundos(isset($v['contentDetails']['duration']) ? $v['contentDetails']['duration'] : ''),
                    'miniatura'   => isset($v['snippet']['thumbnails']) ? self::miniatura($v['snippet']['thumbnails']) : '',
                    'privacidad'  => isset($v['status']['privacyStatus']) ? (string) $v['status']['privacyStatus'] : '',
                    'incrustable' => !isset($v['status']['embeddable']) || !empty($v['status']['embeddable']),
                    'procesado'   => !isset($v['status']['uploadStatus']) || $v['status']['uploadStatus'] === 'processed',
                    'subido'      => isset($v['snippet']['publishedAt']) ? (string) $v['snippet']['publishedAt'] : '',
                );
            }
        }
        return $out;
    }

    /**
     * Latest uploads of the channel (newest first), with their details.
     *
     * @return array|WP_Error list of video arrays with "video_id"
     */
    public static function subidas($max = 50) {
        $s = self::get_settings();
        if ($s['subidas_id'] === '') {
            return new WP_Error('youtube', __('El canal de YouTube no está conectado.', 'area-profesores'));
        }
        $items = self::todas('/playlistItems', array('playlistId' => $s['subidas_id'], 'part' => 'contentDetails'), (int) ceil($max / 50));
        if (is_wp_error($items)) {
            return $items;
        }
        $ids = array();
        foreach ($items as $it) {
            $ids[] = (string) $it['contentDetails']['videoId'];
        }
        $det = self::videos(array_slice($ids, 0, $max));
        if (is_wp_error($det)) {
            return $det;
        }
        $out = array();
        foreach (array_slice($ids, 0, $max) as $id) {
            if (isset($det[$id])) {
                $out[] = array_merge(array('video_id' => $id), $det[$id]);
            }
        }
        usort($out, function ($a, $b) {
            return strcmp($b['subido'], $a['subido']);
        });
        return $out;
    }

    /* ---------------------------------------------------------------------
     * Cambios (50 unidades cada uno)
     * ------------------------------------------------------------------- */

    /** New unlisted playlist. @return string|WP_Error playlist id */
    public static function crear_lista($titulo, $descripcion = '') {
        $r = self::request('POST', '/playlists', array('part' => 'snippet,status'), array(
            'snippet' => array('title' => mb_substr($titulo, 0, 150), 'description' => $descripcion),
            'status'  => array('privacyStatus' => 'unlisted'),
        ));
        return is_wp_error($r) ? $r : (string) $r['id'];
    }

    /** Rename a playlist and keep / set its privacy (unlisted by default). */
    public static function actualizar_lista($playlist_id, $titulo, $descripcion, $privacidad = 'unlisted') {
        $r = self::request('PUT', '/playlists', array('part' => 'snippet,status'), array(
            'id'      => $playlist_id,
            'snippet' => array('title' => mb_substr($titulo, 0, 150), 'description' => $descripcion),
            'status'  => array('privacyStatus' => $privacidad),
        ));
        return is_wp_error($r) ? $r : true;
    }

    /** Add a video to a playlist. @return string|WP_Error playlist item id */
    public static function anadir($playlist_id, $video_id, $posicion = null) {
        $snippet = array('playlistId' => $playlist_id, 'resourceId' => array('kind' => 'youtube#video', 'videoId' => $video_id));
        if ($posicion !== null) {
            $snippet['position'] = (int) $posicion;
        }
        $r = self::request('POST', '/playlistItems', array('part' => 'snippet'), array('snippet' => $snippet));
        return is_wp_error($r) ? $r : (string) $r['id'];
    }

    public static function mover($item_id, $playlist_id, $video_id, $posicion) {
        $r = self::request('PUT', '/playlistItems', array('part' => 'snippet'), array(
            'id'      => $item_id,
            'snippet' => array('playlistId' => $playlist_id, 'resourceId' => array('kind' => 'youtube#video', 'videoId' => $video_id), 'position' => (int) $posicion),
        ));
        return is_wp_error($r) ? $r : true;
    }

    public static function quitar($item_id) {
        $r = self::request('DELETE', '/playlistItems', array('id' => $item_id));
        return is_wp_error($r) ? $r : true;
    }

    /**
     * Rename a video. The whole snippet is sent again (YouTube deletes the
     * description and tags that are not sent).
     */
    public static function renombrar_video($video_id, $titulo) {
        $r = self::request('GET', '/videos', array('id' => $video_id, 'part' => 'snippet'));
        if (is_wp_error($r)) {
            return $r;
        }
        if (empty($r['items'][0]['snippet'])) {
            return new WP_Error('youtube', __('El vídeo no existe en YouTube.', 'area-profesores'));
        }
        $sn = $r['items'][0]['snippet'];
        $nuevo = array('title' => mb_substr($titulo, 0, 100), 'categoryId' => isset($sn['categoryId']) ? $sn['categoryId'] : '22');
        foreach (array('description', 'tags', 'defaultLanguage', 'defaultAudioLanguage') as $k) {
            if (isset($sn[$k])) {
                $nuevo[$k] = $sn[$k];
            }
        }
        $u = self::request('PUT', '/videos', array('part' => 'snippet'), array('id' => $video_id, 'snippet' => $nuevo));
        return is_wp_error($u) ? $u : true;
    }

    /**
     * Change a video to "unlisted" (the rest of its status is sent again unchanged).
     */
    public static function ocultar_video($video_id) {
        $r = self::request('GET', '/videos', array('id' => $video_id, 'part' => 'status'));
        if (is_wp_error($r)) {
            return $r;
        }
        if (empty($r['items'][0]['status'])) {
            return new WP_Error('youtube', __('El vídeo no existe en YouTube.', 'area-profesores'));
        }
        $st = $r['items'][0]['status'];
        $nuevo = array('privacyStatus' => 'unlisted');
        foreach (array('embeddable', 'license', 'publicStatsViewable', 'selfDeclaredMadeForKids') as $k) {
            if (isset($st[$k])) {
                $nuevo[$k] = $st[$k];
            }
        }
        $u = self::request('PUT', '/videos', array('part' => 'status'), array('id' => $video_id, 'status' => $nuevo));
        return is_wp_error($u) ? $u : true;
    }
}
