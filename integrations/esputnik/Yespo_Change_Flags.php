<?php

namespace Yespo\Integrations\Esputnik;

/**
 * "Change not sent" flags: a customer or an order whose change could not be sent to Yespo (the site was idle, the retries
 * ran out, the retry job was refused) and has to be sent again when the site can send.
 *
 * - A flag of a customer is the usermeta "{blog prefix}yespo_change_pending", a flag of an order is the order meta
 *   "yespo_change_pending" (in the order storage of the site, see Yespo_Marks). The value is the Unix time the item is to be
 *   tried at.
 * - A change that arrives on an idle site sets the flag to "now". The places that give an item up set it only when there is
 *   none yet, so a flag that is waiting for its next try keeps its time.
 * - Once a minute the cron of a site that can send hands the due flags (50 at most, the oldest first, customers and orders
 *   together) to the send queue and moves their time an hour ahead. A flag whose item has no valid mark of this site (never
 *   sent, or sent to another account) is dropped instead: the export sends such items. Retries that run out leave the flag
 *   where it is, so the item is tried again after the hour.
 * - A successful send of the item deletes the flag, but only when the value is the one read before the send: a change that
 *   came during the send keeps its flag.
 *
 * The class has no constructor: Initialize may instantiate it on every request.
 */
class Yespo_Change_Flags
{
	const KEY = 'yespo_change_pending';

	// Flags handed to the send queue by one run of the cron.
	const BATCH_SIZE = 50;

	// Seconds a flag waits after it was handed to the queue.
	const RETRY_DELAY = 3600;

	/**
	 * Key of the flag of the site.
	 *
	 * @param string $type    Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $blog_id Blog id, 0 for the current site.
	 * @return string
	 */
	public static function get_key( $type, $blog_id = 0 ) {
		if ( Yespo_Send_Queue::TYPE_CONTACT === $type ) {
			return Yespo_Marks::get_site_key( self::KEY, $blog_id );
		}

		return self::KEY;
	}

	/**
	 * Flag a customer or an order of a site. Nothing is switched: the flag is written by SQL with the prefix of the site,
	 * so it also works for another site of the network. A site that is not in the network gets nothing.
	 *
	 * @param string $type      Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id   User id or order id.
	 * @param int    $blog_id   Blog id the item belongs to, 0 for the current site.
	 * @param bool   $overwrite True sets the time to now; false keeps the flag that is already there.
	 * @return bool
	 */
	public static function set( $type, $item_id, $blog_id = 0, $overwrite = true ) {
		$blog_id = (int) $blog_id;
		$item_id = (int) $item_id;

		if ( $item_id <= 0 || ( is_multisite() && $blog_id > 0 && ! get_site( $blog_id ) ) ) {
			return false;
		}

		$value = (string) time();

		if ( Yespo_Send_Queue::TYPE_CONTACT === $type ) {
			return Yespo_Marks::upsert_user_meta( array( $item_id ), self::get_key( $type, $blog_id ), $value, $overwrite );
		}

		if ( Yespo_Send_Queue::TYPE_ORDER === $type ) {
			return Yespo_Marks::upsert_order_meta( array( $item_id ), self::KEY, $value, $blog_id, $overwrite );
		}

		return false;
	}

	/**
	 * Flag values of items of the current site, to be read before a send.
	 *
	 * @param string $type Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int[]  $ids  User ids or order ids.
	 * @return array Id => value, for the items that have a flag.
	 */
	public static function read( $type, $ids ) {
		return Yespo_Marks::read_meta( $type, $ids, self::get_key( $type ) );
	}

	/**
	 * The items were sent: delete their flags that still hold the value read before the send.
	 *
	 * @param string $type Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param array  $read Id => value, as read() returned it before the send.
	 * @return void
	 */
	public static function clear( $type, $read ) {
		if ( empty( $read ) ) {
			return;
		}

		Yespo_Marks::delete_meta_if( $type, $read, self::get_key( $type ) );
	}

	/**
	 * Hand the due flags of the current site to the send queue.
	 *
	 * @return int Number of items handed to the queue.
	 */
	public static function hand_over() {
		$queue = new Yespo_Send_Queue();

		// Without the orgId the marks cannot be told from marks of another account: nothing is dropped, nothing is sent.
		if ( ! $queue->can_queue() || '' === Yespo_Marks::get_org_id() ) {
			return 0;
		}

		$now = time();
		$due = array();

		foreach ( array( Yespo_Send_Queue::TYPE_CONTACT, Yespo_Send_Queue::TYPE_ORDER ) as $type ) {
			foreach ( Yespo_Marks::list_meta_up_to( $type, self::get_key( $type ), $now, self::BATCH_SIZE ) as $row ) {
				$row['type'] = $type;
				$due[]       = $row;
			}
		}

		usort(
			$due,
			function ( $a, $b ) {
				return array( (int) $a['value'], $a['id'] ) <=> array( (int) $b['value'], $b['id'] );
			}
		);

		$handed = 0;

		foreach ( array_slice( $due, 0, self::BATCH_SIZE ) as $item ) {
			$type = $item['type'];
			$id   = $item['id'];

			$marked = Yespo_Send_Queue::TYPE_CONTACT === $type ? Yespo_Marks::is_contact_marked( $id ) : Yespo_Marks::is_order_marked( $id );

			if ( ! $marked ) {
				self::clear( $type, array( $id => $item['value'] ) );
				continue;
			}

			// A change that came since the flag was read has set the flag again: it is handled on the next run.
			if ( ! Yespo_Marks::replace_meta_if( $type, $id, self::get_key( $type ), $item['value'], (string) ( $now + self::RETRY_DELAY ) ) ) {
				continue;
			}

			$queue->queue_item( $type, $id );
			$handed++;
		}

		return $handed;
	}
}
