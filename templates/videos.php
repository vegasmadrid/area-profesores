<?php
/**
 * Teacher Portal: "Vídeos" tab.
 * Every teacher sees the published events like the families do (their class's
 * performances first). Comunicación accounts and administrators also see
 * "Gestionar": latest uploads, create / edit / publish events, import the old
 * playlists of the channel and the security warnings.
 *
 * Variables: $videos (Area_Profesores_Videos::datos_portal())
 */

if (!defined('ABSPATH')) {
    exit;
}

$ap_vd = array(
    'eventos'    => $videos['eventos'],
    'aviso'      => $videos['aviso'],
    'gestion'    => $videos['gestion'],
);
if ($videos['gestion']) {
    $ap_vs = Area_Profesores_Videos::ajustes();
    $ap_vd['conectado'] = $videos['conectado'];
    $ap_vd['anunciar'] = $videos['anunciar'];
    $ap_vd['cursos'] = Area_Profesores_Videos::opciones_curso();
    $ap_vd['categorias'] = Area_Profesores_Videos::categorias();
    $ap_vd['plantilla'] = $ap_vs['plantilla'];
    $ap_vd['hoy'] = current_time('Y-m-d');
    $ap_vd['admin'] = current_user_can('manage_options');
    $ap_vd['conexiones'] = current_user_can('manage_options') ? Area_Profesores_Conexiones::url('ap-youtube') : '';
    $ap_vd['canal'] = Area_Profesores_YouTube::get_settings()['canal_titulo'];
}
?>
<div class="ap-records-card ap-videos">
    <div class="ap-enlaces-header">
        <div>
            <h2 class="ap-records-title"><?php echo esc_html(Area_Profesores_Pestanas::nombre('videos')); ?></h2>
            <p class="ap-records-subtitle"><?php echo esc_html($videos['intro']); ?></p>
        </div>
        <?php if ($videos['gestion']) : ?>
            <div class="vg-modo" role="group" aria-label="<?php esc_attr_e('Modo', 'area-profesores'); ?>">
                <button type="button" class="ap-btn ap-btn-sm ap-btn-primary" data-vg-modo="ver"><?php esc_html_e('Ver', 'area-profesores'); ?></button>
                <button type="button" class="ap-btn ap-btn-sm ap-btn-outline" data-vg-modo="gestionar">
                    <?php esc_html_e('Gestionar', 'area-profesores'); ?>
                    <?php if ($videos['pendientes']) : ?><span class="ap-tab-counter"><?php echo (int) $videos['pendientes']; ?></span><?php endif; ?>
                </button>
            </div>
        <?php endif; ?>
    </div>

    <div id="ap-videos-visor"></div>
    <?php if ($videos['gestion']) : ?>
        <div id="ap-videos-gestion" class="vg vv" hidden></div>
    <?php endif; ?>
    <script type="application/json" id="ap-videos-data"><?php echo wp_json_encode($ap_vd, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?></script>
</div>
