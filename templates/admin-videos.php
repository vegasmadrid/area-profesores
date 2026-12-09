<?php
/**
 * Área Profesores › Vídeos: settings of the "Vídeos" tab (texts for the families,
 * pattern of the names, announcement) and a summary of the events.
 * The events themselves are managed in the "Vídeos" tab of the Área de Profesores.
 *
 * Variables: $s, $eventos, $conectado, $canal, $flash
 */

if (!defined('ABSPATH')) {
    exit;
}
$ap_V = 'Area_Profesores_Videos';
$ap_pestana = $ap_V::url_pestana();
$ap_pub = 0;
$ap_borr = 0;
$ap_prob = 0;
foreach ($eventos as $ap_e) {
    if ($ap_e['estado'] === 'publicado') {
        $ap_pub++;
        if ($ap_V::problemas($ap_e)) {
            $ap_prob++;
        }
    } elseif ($ap_e['estado'] === 'borrador') {
        $ap_borr++;
    }
}
?>
<div class="wrap ap-admin-wrap">
    <h1 class="wp-heading-inline"><?php esc_html_e('Vídeos de los eventos', 'area-profesores'); ?></h1>
    <a href="<?php echo esc_url($ap_pestana); ?>" class="page-title-action" target="_blank" rel="noopener"><?php esc_html_e('Gestionar los vídeos (pestaña Vídeos) ↗', 'area-profesores'); ?></a>
    <p class="description" style="max-width:860px;"><?php esc_html_e('Los eventos se crean, ordenan y publican en la pestaña «Vídeos › Gestionar» del Área de Profesores (cuentas de Comunicación y administradores). Aquí están los textos que ven las familias y cómo se nombran los vídeos.', 'area-profesores'); ?></p>

    <?php if ($flash) : ?>
        <div class="notice notice-success is-dismissible"><p><?php echo esc_html($flash); ?></p></div>
    <?php endif; ?>

    <div class="ap-aulas-cards">
        <div class="ap-settings-card">
            <h2 class="ap-settings-section-title"><span class="dashicons dashicons-video-alt3"></span> <?php esc_html_e('Estado', 'area-profesores'); ?></h2>
            <p>
                <?php if ($conectado) : ?>
                    <span class="ap-status-pill ap-status-success"><?php esc_html_e('Canal conectado', 'area-profesores'); ?></span> <?php echo esc_html($canal['canal_titulo']); ?>
                <?php else : ?>
                    <span class="ap-status-pill ap-status-warning"><?php esc_html_e('Canal sin conectar', 'area-profesores'); ?></span>
                    <a href="<?php echo esc_url(Area_Profesores_Conexiones::url('ap-youtube')); ?>"><?php esc_html_e('Conectarlo en Conexiones › 5. YouTube', 'area-profesores'); ?></a>
                <?php endif; ?>
            </p>
            <ul style="margin:0 0 12px 18px;list-style:disc;">
                <li><?php printf(esc_html(_n('%d evento publicado', '%d eventos publicados', $ap_pub, 'area-profesores')), (int) $ap_pub); ?></li>
                <li><?php printf(esc_html(_n('%d borrador', '%d borradores', $ap_borr, 'area-profesores')), (int) $ap_borr); ?></li>
                <li><?php echo $ap_prob ? '<strong style="color:#b32d2e;">' . esc_html(sprintf(_n('%d evento publicado con avisos', '%d eventos publicados con avisos', $ap_prob, 'area-profesores'), $ap_prob)) . '</strong>' : esc_html__('Ningún aviso en los eventos publicados', 'area-profesores'); ?></li>
            </ul>
            <p class="description"><?php esc_html_e('Cada día a las 7:00 la web vuelve a leer de YouTube los eventos publicados. Si una lista o un vídeo está en «Público», se ha borrado o es privado, avisa por correo a Comunicación («Avisos › Vídeos»); también avisa cuando hay vídeos nuevos en el canal sin evento.', 'area-profesores'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ap_videos_guardar">
                <input type="hidden" name="revisar" value="1">
                <?php wp_nonce_field('ap_videos_guardar'); ?>
                <button type="submit" class="button" <?php disabled(!$conectado); ?>><?php esc_html_e('Hacer la revisión ahora', 'area-profesores'); ?></button>
            </form>
        </div>

        <div class="ap-settings-card">
            <h2 class="ap-settings-section-title"><span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e('Ajustes', 'area-profesores'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ap_videos_guardar">
                <?php wp_nonce_field('ap_videos_guardar'); ?>
                <p>
                    <label for="ap-v-intro"><strong><?php esc_html_e('Texto de presentación (arriba de la pestaña)', 'area-profesores'); ?></strong></label>
                    <textarea id="ap-v-intro" name="intro" class="widefat" rows="2"><?php echo esc_textarea($s['intro']); ?></textarea>
                </p>
                <p>
                    <label for="ap-v-aviso"><strong><?php esc_html_e('Aviso de uso responsable', 'area-profesores'); ?></strong></label>
                    <textarea id="ap-v-aviso" name="aviso" class="widefat" rows="3"><?php echo esc_textarea($s['aviso']); ?></textarea>
                    <span class="description"><?php esc_html_e('Lo ven las familias la primera vez que abren un vídeo (tienen que pulsar «Entendido») y siempre debajo del reproductor. Vacío = sin aviso.', 'area-profesores'); ?></span>
                </p>
                <p>
                    <label for="ap-v-plantilla"><strong><?php esc_html_e('Nombre de cada vídeo en YouTube', 'area-profesores'); ?></strong></label>
                    <input type="text" id="ap-v-plantilla" name="plantilla" class="widefat code" value="<?php echo esc_attr($s['plantilla']); ?>">
                    <span class="description"><?php echo wp_kses(__('Con <code>{evento}</code>, <code>{curso}</code>, <code>{detalle}</code> y <code>{fecha}</code>. Ejemplo: «Festival de Navidad 2025 · 3 años A · Villancico». Se aplica con el botón «Poner los nombres en YouTube» de cada evento.', 'area-profesores'), array('code' => array())); ?></span>
                </p>
                <p>
                    <label for="ap-v-dias"><strong><?php esc_html_e('Días que un evento sale como «Nuevo»', 'area-profesores'); ?></strong></label>
                    <input type="number" id="ap-v-dias" name="dias_nuevo" min="0" max="365" class="small-text" value="<?php echo (int) $s['dias_nuevo']; ?>">
                    <span class="description"><?php esc_html_e('Mientras la familia no lo haya abierto.', 'area-profesores'); ?></span>
                </p>
                <p>
                    <label for="ap-v-cat"><strong><?php esc_html_e('Categorías de los eventos (una por línea)', 'area-profesores'); ?></strong></label>
                    <textarea id="ap-v-cat" name="categorias" class="widefat" rows="4"><?php echo esc_textarea($s['categorias']); ?></textarea>
                </p>
                <h3><?php esc_html_e('Comunicado para anunciarlo en los espacios', 'area-profesores'); ?></h3>
                <p class="description"><?php esc_html_e('Al publicar un evento, el botón «Anunciarlo en los espacios» abre la pestaña Comunicados ya rellena con este texto y todos los espacios marcados (se puede cambiar antes de enviarlo). Variables: {evento}, {fecha}, {enlace} (dirección de la pestaña Vídeos del Área Familias).', 'area-profesores'); ?></p>
                <p>
                    <label for="ap-v-ct"><strong><?php esc_html_e('Título', 'area-profesores'); ?></strong></label>
                    <input type="text" id="ap-v-ct" name="com_titulo" class="widefat" value="<?php echo esc_attr($s['com_titulo']); ?>">
                </p>
                <p>
                    <label for="ap-v-cx"><strong><?php esc_html_e('Mensaje', 'area-profesores'); ?></strong></label>
                    <textarea id="ap-v-cx" name="com_texto" class="widefat" rows="5"><?php echo esc_textarea($s['com_texto']); ?></textarea>
                    <?php if ($ap_V::enlace_familias() === '') : ?>
                        <span class="description" style="color:#b32d2e;"><?php esc_html_e('No se conoce todavía la dirección del Área Familias: escríbela en Conexiones › 2 (dirección del Área Familias) para que {enlace} funcione.', 'area-profesores'); ?></span>
                    <?php else : ?>
                        <span class="description"><?php printf(esc_html__('{enlace} = %s', 'area-profesores'), esc_html($ap_V::enlace_familias())); ?></span>
                    <?php endif; ?>
                </p>
                <p><button type="submit" class="button button-primary"><?php esc_html_e('Guardar', 'area-profesores'); ?></button></p>
            </form>
        </div>
    </div>
</div>
