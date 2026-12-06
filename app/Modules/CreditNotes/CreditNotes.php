<?php

namespace App\Modules\CreditNotes;

class CreditNotes {

	private ?array $refund_log_ids = null;
	private int $company_id;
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
	 * setCompanyId function
	 *
	 * @param integer $company_id
	 * @return self
	 */
	public function setCompanyId(int $company_id) : self {
		$this->company_id = $company_id;
		return $this;
	}

	



}