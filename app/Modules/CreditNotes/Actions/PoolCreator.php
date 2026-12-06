<?php

namespace App\Modules\CreditNotes\Actions;

use App\Modules\CreditNotes\DB\DB;
use App\Modules\CreditNotes\Exceptions\CreditNoteException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class PoolCreator {

	private ?array $refund_log_ids = null;
	private ?array $pool = null;
	private int $company_id;

	public function __construct(
		private DB $db
	){}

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
	 * fetchPoolData function
	 *
	 * @return array
	 */
	private function fetchPoolData() : array {

		$data = $this->db->fetchRefundLogRows($this->company_id, $this->refund_log_ids, ['id', 'amount', 'currency_id', 'invoice_id']);
		if($data){
			return $data->toArray();
		}

		return [];
	}

	/**
	 * validatePoolData function
	 *
	 * @param array $data
	 * @return boolean
	 */
	private function validatePoolData(array $data) : bool {

		$invoice_ids = array_column($data, 'invoice_id');
		$unique_invoice_ids = array_unique($invoice_ids);

		if((int) count($unique_invoice_ids) > 1){
			throw new CreditNoteException("multiple invoice data provided.");
		}

		$currency_ids = array_column($data, 'currency_id');
		$unique_currency_ids = array_unique($currency_ids);

		if((int) count($unique_currency_ids) > 1){
			throw new CreditNoteException("pool has multiple currencies.");
		}

		return true;

	}

	/**
	 * create function
	 *
	 * @return self
	 */
	public function create() : self {

		$data = $this->fetchPoolData();

		if(empty($data)){
			return $this;
		}

		$this->validatePoolData($data);

		$invoice_id = $data[0]['invoice_id'];
		$currency_id = $data[0]['currency_id'];

		$invoice = $this->db->fetchInvoice((int) $this->company_id, (int) $invoice_id, ['id', 'total']);

		$pool = [
			'company_id' 		=> $this->company_id,
			'invoice_id' 		=> $invoice_id,
			'total_amount' 		=> $invoice->total,
			'refunded_amount'	=> BigDecimal::of(0),
			'currency_id'		=> $currency_id,
			'refund_log_ids'	=> $this->refund_log_ids
		];

		//now sum it up!
		foreach($data as $row){
			$pool['refunded_amount'] = $pool['refunded_amount']->plus(BigDecimal::of($row['amount']));
		}

		$pool['refunded_amount'] = $pool['refunded_amount']->toScale(2, RoundingMode::HalfUp)->__toString();

		$this->pool = $pool;

		return $this;
	}

	/**
	 * get function
	 *
	 * @return array
	 */
	public function get() : ?array {
		return $this->pool;
	}
	

}