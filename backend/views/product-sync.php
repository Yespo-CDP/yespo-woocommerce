<?php
/**
 * The product sync section of the plugin page. The texts that never change are printed here; what depends on the state is
 * filled in by the page script from yespoVars.productSync, which comes with the page. A site without a key has the section
 * hidden until a key is saved.
 */

if ( ! defined( 'ABSPATH' ) ) exit;
?>
<div class="productSyncSection yespoSyncBlock"<?php echo \Yespo\Integrations\Esputnik\Yespo_Site_State::has_key() ? '' : ' hidden'; ?>>
	<div class="yespoSyncHeader">
		<img class="yespoSyncIcon" src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/erroricon.svg' ); ?>" width="20" height="20" alt="" hidden>
		<h2 class="yespoSyncTitle" tabindex="-1"><?php echo esc_html__( 'Product sync', 'yespo-cdp' ); ?></h2>
		<span class="yespoSyncState"></span>
		<button type="button" class="button yespoSyncToggle" disabled></button>
	</div>
	<p class="yespoSyncKeyError" hidden></p>
	<p><?php echo esc_html__( 'Products and their variants are synchronized with Yespo. Each sellable item is sent as a separate product.', 'yespo-cdp' ); ?></p>

	<div class="notice notice-info inline yespoSyncHint" hidden><p><?php echo esc_html__( 'The Yespo account has changed. Enable Product sync to send the catalog.', 'yespo-cdp' ); ?></p></div>
	<div class="notice inline yespoSyncMessage" role="status" hidden><p></p></div>

	<div class="productSyncBrand">
		<div class="productSyncBrandEdit" hidden>
			<div class="productSyncBrandFields">
				<label class="productSyncBrandField">
					<span><?php echo esc_html__( 'Brand source', 'yespo-cdp' ); ?></span>
					<select class="productSyncBrandSource"></select>
				</label>
				<label class="productSyncBrandField productSyncBrandName" hidden>
					<span><?php echo esc_html__( 'Attribute name', 'yespo-cdp' ); ?></span>
					<input type="text" class="productSyncBrandAttribute" maxlength="<?php echo esc_attr( \Yespo\Integrations\Products\Yespo_Product_Brand_Source::ATTRIBUTE_NAME_LIMIT ); ?>">
				</label>
				<button type="button" class="button btn-light productSyncBrandSave"><?php echo esc_html__( 'Save', 'yespo-cdp' ); ?></button>
			</div>
			<p class="productSyncBrandNote"><?php echo esc_html__( 'The brand source cannot be changed after the product sync is enabled for the first time.', 'yespo-cdp' ); ?></p>
		</div>
		<p class="productSyncBrandView" hidden><span><?php echo esc_html__( 'Brand source', 'yespo-cdp' ); ?></span> <strong class="productSyncBrandValue"></strong></p>
		<div class="notice notice-warning inline productSyncBrandWarning" hidden><p><?php echo esc_html__( 'The selected brand source is not available, so the product brand is not sent to Yespo.', 'yespo-cdp' ); ?></p></div>
	</div>

	<p class="yespoSyncStatus" role="status" hidden></p>
	<dl class="yespoSyncCounters" hidden>
		<div>
			<dt><?php echo esc_html__( 'Total', 'yespo-cdp' ); ?></dt>
			<dd data-counter="total"></dd>
		</div>
		<div>
			<dt><?php echo esc_html__( 'Synchronized', 'yespo-cdp' ); ?></dt>
			<dd data-counter="synchronized"></dd>
		</div>
		<div>
			<dt><?php echo esc_html__( 'Failed', 'yespo-cdp' ); ?></dt>
			<dd data-counter="failed"></dd>
		</div>
	</dl>
	<p class="yespoSyncSummary" hidden></p>

	<div class="yespoSyncError" role="alert" hidden>
		<img src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/erroricon.svg' ); ?>" width="24" height="24" alt="">
		<p class="yespoSyncErrorText"></p>
		<div class="yespoSyncActions">
			<a class="button btn-light" href="https://yespo.io/support" target="_blank" rel="noopener">
				<img src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/subtract.svg' ); ?>" alt="">
				<span><?php echo esc_html__( 'Contact Support', 'yespo-cdp' ); ?></span>
			</a>
			<button type="button" class="button button-primary yespoSyncRetry">
				<img src="<?php echo esc_url( YESPO_PLUGIN_URL . 'assets/images/union.svg' ); ?>" alt="">
				<span><?php echo esc_html__( 'Try again', 'yespo-cdp' ); ?></span>
			</button>
		</div>
	</div>

	<dialog class="yespoSyncDialog" aria-labelledby="productSyncDialogTitle" aria-describedby="productSyncDialogText">
		<h2 class="yespoSyncTitle" id="productSyncDialogTitle"><?php echo esc_html__( 'Disable Products synchronization?', 'yespo-cdp' ); ?></h2>
		<p id="productSyncDialogText"><?php echo esc_html__( 'Ongoing Products synchronization will stop immediately. The current export will be paused after the active batch finishes. When you enable synchronization again, only new and updated data will be transferred. Data already transferred to Yespo will not be deleted.', 'yespo-cdp' ); ?></p>
		<div class="yespoSyncActions">
			<button type="button" class="button btn-light yespoSyncCancel"><?php echo esc_html__( 'Cancel', 'yespo-cdp' ); ?></button>
			<button type="button" class="button button-primary yespoSyncConfirm"><?php echo esc_html__( 'Disable', 'yespo-cdp' ); ?></button>
		</div>
	</dialog>
</div>
