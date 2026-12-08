<?php

namespace App\Modules\CreditNotes;

use App\Modules\CreditNotes\Actions\PoolCreator;
use App\Modules\CreditNotes\Actions\ProRataCreator;

class SmartCreditNotes {

	private ?array $refund_log_ids = null;
	private int $company_id;

	public function __construct(
		private PoolCreator $pool_creator,
		private ProRataCreator $pro_rata_creator
	){}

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

	public function generate() : self {

		$pool = $this->pool_creator->setCompanyId($this->company_id)->setRefundLogIds($this->refund_log_ids)->create()->get();

		$this->pro_rata_creator->setPool($pool)->create();

		//logger($pool);

		return $this;

	}

}