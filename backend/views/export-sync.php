<?php
/**
 * The Contacts and Orders sections of the plugin page: the two phases of the initial export. The texts that never change
 * are printed here; what depends on the state of the run is filled in by the page script from yespoVars.exportSync, which
 * comes with the page. A site without a key has the sections hidden until a key is saved. Without WooCommerce the orders
 * section is hidden too: the script shows it while a run of the orders is open.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

$yespo_export_blocks = array(
	'contacts' => __( 'Contacts', 'yespo-cdp' ),
	'orders'   => __( 'Orders', 'yespo-cdp' ),
);
$yespo_export_has_key = \Yespo\Integrations\Esputnik\Yespo_Site_State::has_key();
?>
<?php foreach ( $yespo_export_blocks as $yespo_export_phase => $yespo_export_title ) : ?>
<div class="exportSyncSection yespoSyncBlock" data-phase="<?php echo esc_attr( $yespo_export_phase ); ?>"<?php echo $yespo_export_has_key && ( 'orders' !== $yespo_export_phase || class_exists( 'WooCommerce' ) ) ? '' : ' hidden'; ?>>
	<div class="yespoSyncHeader">
		<img class="yespoSyncIcon" src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/erroricon.svg' ); ?>" width="20" height="20" alt="" hidden>
		<h2 class="yespoSyncTitle" tabindex="-1"><?php echo esc_html( $yespo_export_title ); ?></h2>
		<button type="button" class="button btn-light yespoSyncToggle" hidden><?php echo esc_html__( 'Pause', 'yespo-cdp' ); ?></button>
	</div>
	<p class="yespoSyncKeyError" hidden></p>

	<div class="notice notice-error inline yespoSyncMessage" role="status" hidden><p></p></div>
	<div class="notice notice-warning inline exportSyncWaiting" hidden><p></p></div>
	<div class="notice notice-info inline exportSyncMigrating" hidden><p></p></div>
	<?php if ( 'orders' === $yespo_export_phase ) : ?>
	<div class="notice notice-info inline exportSyncNoOrders" hidden><p><?php echo esc_html__( 'The export of orders can continue when WooCommerce is active again.', 'yespo-cdp' ); ?></p></div>
	<?php endif; ?>

	<p class="yespoSyncStatus" role="status" hidden></p>
	<p class="exportSyncNote" hidden><?php echo esc_html__( 'The first data export will take some time; it will happen in the background, and it is not necessary to stay on the page', 'yespo-cdp' ); ?></p>
	<dl class="yespoSyncCounters" hidden>
		<div>
			<dt><?php echo esc_html__( 'Total', 'yespo-cdp' ); ?></dt>
			<dd data-counter="total"></dd>
		</div>
		<div>
			<dt><?php echo esc_html__( 'Processed', 'yespo-cdp' ); ?></dt>
			<dd data-counter="processed"></dd>
		</div>
		<div>
			<?php /* translators: counter label: how many items are still to be processed. */ ?>
			<dt><?php echo esc_html__( 'Left', 'yespo-cdp' ); ?></dt>
			<dd data-counter="left"></dd>
		</div>
	</dl>
	<p class="yespoSyncSummary" hidden><?php echo esc_html__( 'These numbers are of the last export.', 'yespo-cdp' ); ?></p>

	<div class="exportSyncPaused" hidden>
		<img src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/esicon.svg' ); ?>" width="24" height="24" alt="">
		<p><?php echo esc_html__( 'The synchronization process has been paused; you can resume it from the moment of pausing without losing the previous progress', 'yespo-cdp' ); ?></p>
		<div class="yespoSyncActions">
			<button type="button" class="button button-primary exportSyncResume">
				<img src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/union.svg' ); ?>" alt="">
				<span><?php echo esc_html__( 'Resume', 'yespo-cdp' ); ?></span>
			</button>
		</div>
	</div>

	<div class="yespoSyncError" role="alert" hidden>
		<img src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/erroricon.svg' ); ?>" width="24" height="24" alt="">
		<p class="yespoSyncErrorText"></p>
		<div class="yespoSyncActions">
			<a class="button btn-light exportSyncSupport" href="https://yespo.io/support" target="_blank" rel="noopener">
				<img src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/subtract.svg' ); ?>" alt="">
				<span><?php echo esc_html__( 'Contact Support', 'yespo-cdp' ); ?></span>
			</a>
			<button type="button" class="button button-primary exportSyncResume">
				<img src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/union.svg' ); ?>" alt="">
				<span><?php echo esc_html__( 'Resume', 'yespo-cdp' ); ?></span>
			</button>
		</div>
	</div>
</div>
<?php endforeach; ?>
