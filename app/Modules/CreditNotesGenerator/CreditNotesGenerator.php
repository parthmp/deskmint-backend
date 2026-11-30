<?php

namespace App\Modules\CreditNotesGenerator;

class CreditNotesGenerator {

	private array $refund_log_ids = [];
	private array $snapshot = [];
	private array $prod_row_settings = [];

	/**
	 * setRefundLogIds function
	 *
	 * @param array $ids
	 * @return self
	 */
	public function setRefundLogIds(array $ids) : self {
		$this->refund_log_ids = $ids;
		return $this;
	}

	/**
	 * setData function
	 *
	 * @param array $data
	 * @return self
	 */
	// public function setData(array $snapshot, array $prod_rows_data) : self {
	// 	$this->data = $data;
	// 	return $this;
	// }



}