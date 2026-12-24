<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( get_option( 'yespo_options' ) !== false ){
	$yespo_options = get_option('yespo_options', array());
	if(isset($yespo_options['yespo_username'])) $yespo_username = $yespo_options['yespo_username'];
	if(isset($yespo_options['yespo_api_key'])) $yespo_api_key = $yespo_options['yespo_api_key'];
}
?>
<div class="yespo-settings-page">
	<section class="topPanel">
		<div class="contentPart panelBox">
			<img src="<?php echo esc_url(YESPO_PLUGIN_URL);?>assets/images/yespologosmall.svg" width="33" height="33" alt="<?php echo esc_attr(YESPO_NAME); ?>" title="<?php echo esc_attr(YESPO_NAME); ?>">
			<div class="panelUser">
				<?php
				if(isset($yespo_username)) echo esc_html($yespo_username);
				?>
			</div>
		</div>
	</section>
	<section class="userPanel">
		<div class="contentPart">
			<h1><?php echo esc_html__('Data synchronization', 'yespo-cdp'); ?></h1>
			<p><?php echo esc_html__('Synchronize contacts and orders for subsequent analysis and efficient data utilization using Yespo marketing automation tools','yespo-cdp') ?></p>
			<?php foreach ( $this->get_status_lines() as $yespo_status_index => $yespo_status_line ) : ?>
				<div class="notice notice-<?php echo esc_attr( $yespo_status_line['type'] ); ?> inline yespoStatusLine<?php echo 0 === $yespo_status_index ? ' yespoStatusMain' : ''; ?><?php echo ! empty( $yespo_status_line['class'] ) ? ' ' . esc_attr( $yespo_status_line['class'] ) : ''; ?>"><p><span class="yespoStatusText"><?php echo esc_html( $yespo_status_line['text'] ); ?></span>
					<?php if ( ! empty( $yespo_status_line['link_url'] ) ) : ?>
						<a href="<?php echo esc_url( $yespo_status_line['link_url'] ); ?>"><?php echo esc_html( $yespo_status_line['link_text'] ); ?></a>
					<?php endif; ?>
					<?php if ( ! empty( $yespo_status_line['dismiss_url'] ) ) : ?>
						<a href="<?php echo esc_url( $yespo_status_line['dismiss_url'] ); ?>"><?php echo esc_html( $yespo_status_line['dismiss_text'] ); ?></a>
					<?php endif; ?>
				</p></div>
			<?php endforeach; ?>
			<div class="settingsSection">
			</div>
			<?php
			// Outside of the area above, which the page script empties and draws anew.
			include YESPO_PLUGIN_ROOT . 'backend/views/export-sync.php';
			if ( class_exists( 'WooCommerce' ) ) {
				include YESPO_PLUGIN_ROOT . 'backend/views/product-sync.php';
			}
			?>
		</div>
	</section>
</div>
