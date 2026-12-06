<?php

namespace App\Modules\CreditNotes\Actions;

use App\Modules\CreditNotes\DB\DB;

class ProRataCreator {

	private array $pool;
	private ?array $items = null;

	public function __construct(
		private DB $db
	){}

	/**
	 * setPool function
	 *
	 * @param array $pool
	 * @return self
	 */
	public function setPool(array $pool) : self {
		$this->pool = $pool;
		return $this;
	}

	public function create() : self {

		$items = $this->db->fetchCreditNoteItems((int) $this->pool['company_id'], (int) $this->pool['invoice_id']);

		/**
		 * how it works.
		 * total $500 100%
		 * item1 : $50 10% of $500 -> refund $8.5
		 * item2 : $100 20% of $500 -> refund $17
		 * item3 : $70 14% of $500 -> refund $11.9
		 * item4: $280 56% of $500 -> refund $47.6
		 * refunded: $85, left $415
		 */

		/**
		 * left after first refund
		 * total: $500 100%
		 * item1 refund: 41.5
		 * item2 refund: 83
		 * item3 refund: 58.1
		 * item4 refund: 232.4
		 * refunded: $415, left $0
		 * 
		 */

		

		return $this;

	}



}