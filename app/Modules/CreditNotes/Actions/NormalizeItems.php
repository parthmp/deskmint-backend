<?php

namespace App\Modules\CreditNotes\Actions;

use App\Exceptions\CreditNoteException;
use App\Modules\CreditNotes\DB\DB;
use App\Modules\CreditNotes\Enums\ColumnType;
use \Illuminate\Support\Str;

class NormalizeItems {

	private ?array $invoice_ids = null;
	private ?array $data = null;
	private int $company_id;
	private array $normalized = [];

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
	 * setInvoiceIds function
	 *
	 * @param array $ids
	 * @return self
	 */
	public function setInvoiceIds(array $ids) : self {
		$this->invoice_ids = $ids;
		return $this;
	}

	/**
	 * setData function
	 *
	 * @param array|null $data
	 * @return self
	 */
	public function setData(?array $data = null) : self {
		$this->data = $data;
		return $this;
	}

	/**
	 * fetchData function
	 *
	 * @return array
	 */
	private function fetchData() : array {
		return $this->db->fetchRawData($this->company_id, $this->invoice_ids)->toArray();
	}

	/**
	 * getFieldType function
	 *
	 * @param array $settings_snapshot
	 * @return integer
	 */
	private function getFieldType(array $settings_snapshot) : int {

		$is_tax = $settings_snapshot['tax'] ?? false;

		if((bool) $is_tax){
			return ColumnType::TAX->value;
		}

		$mapped = $settings_snapshot['mapped'][0] ?? null;

		if($mapped){
			return match($mapped){
				'product_id'	=>	ColumnType::TEXT->value,
				'description'	=>	ColumnType::TEXT->value,
				'unit_price'	=>	ColumnType::PRICE->value,
				'quantity'		=>	ColumnType::QUANTITY->value,
				'discount'		=>	ColumnType::DISCOUNT->value,
				'tax'			=>	ColumnType::TAX->value,
				'line_total'	=>	ColumnType::TOTAL->value,
				''				=>	ColumnType::TEXT->value,
				default			=>	ColumnType::TEXT->value
			};
		}
		
		return ColumnType::TEXT->value;

	}

	/**
	 * normalizeColumns function
	 *
	 * @param array $settings_snapshot
	 * @param string $row
	 * @return array
	 */
	private function normalizeColumns(array $settings_snapshot, string $row) : array {

		$column = [
						'text'	=>	$settings_snapshot['text'],
						'value'	=>	'',
						'type'	=>	null
					];

		//now fill the values
		$column['value'] = $row;

		$column['type'] = $this->getFieldType($settings_snapshot);

		if($column['type'] === ColumnType::TAX->value || $column['type'] === ColumnType::DISCOUNT->value){
			$column['value'] = str_ireplace('%', '', $column['value']);
		}

		return $column;

	}

	/**
	 * normalize function
	 *
	 * @return self
	 */
	public function normalize() : self {

		//fetch if data is null
		if(!$this->data){
			//fetch
			$this->data = $this->fetchData();
		}

		foreach($this->data as $ele){

			$settings_snapshot = json_decode($ele['settings_snapshot'], true);
			$rows = json_decode($ele['product_rows'], true);
			$rows = $rows['data'] ?? null;

			if(!$rows){
				throw new CreditNoteException("rows are null");
			}

			for($z = 0 ; $z < count($rows) ; $z++){

				$normalized_columns = [];

				$temp = [
					'invoice_id'		=>	$ele['id'],
					'company_id'		=>	$this->company_id,
					'original_amount'	=>	0,
					'reduced_amount'	=>	0,
					'item_row_json'		=>	'',
					'created_at'		=>	now(),
					'updated_at'		=>	now(),
				];

				for($x = 0 ; $x < (int) count($settings_snapshot) ; $x++){

					$column = $this->normalizeColumns($settings_snapshot[$x], $rows[$z][$x]);

					if($column['type'] === ColumnType::TOTAL->value){
						$temp['original_amount'] = $column['value'];
						$temp['reduced_amount'] = $column['value'];
					}

					$normalized_columns[] = $column;

				}

				$temp['item_row_json'] = json_encode($normalized_columns);
				$this->normalized[] = $temp;
				

			}
			
			$temp = null;

		}

		
		return $this;

	}

	/**
	 * getNormalized function
	 *
	 * @return array
	 */
	public function getNormalized() : array {
		return $this->normalized;
	}

	/**
	 * insert function
	 *
	 * @return boolean
	 */
	public function insert() : bool {
		return $this->db->insertCreditNoteItems($this->normalized);
	}
	

}