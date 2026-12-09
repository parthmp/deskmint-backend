<?php

namespace App\Modules\CreditNotes\Actions;

use App\Modules\CreditNotes\DB\DB;
use App\Modules\CreditNotes\Enums\ColumnType;
use App\Modules\CreditNotes\Exceptions\CreditNoteException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;

class ItemsTransformer {

	private ?array $items = null;
	private array $transformed_items = [];
	private array $transformed_headers = [];

	/**
	 * setItems function
	 *
	 * @param array $items
	 * @return self
	 */
	public function setItems(array $items) : self {
		$this->items = $items;
		return $this;
	}

	/**
	 * getTransformed function
	 *
	 * @return array
	 */
	public function getTransformed() : array {
		return [
			'headers'	=>	$this->transformed_headers,
			'rows'		=>	$this->transformed_items,
		];
	}

	/**
	 * transform function
	 *
	 * @param boolean $smart_notes
	 * @return self
	 */
	public function transform(bool $smart_notes = false) : self {

		if(!$this->items){
			throw new CreditNoteException("items are empty, set the items");
		}

		$this->transformed_headers = [];

		$loop = 0;

		$qty = 1;

		foreach($this->items as $item){

			$temp = [
				'credit_note_item_id'	=>	$item['item']['id'],
				'reduced_amount'		=>	$item['item']['reduced_amount'],
				'invoice_id'			=>	$item['item']['invoice_id'],
				'rows'					=>	[]	
			];

			if(!$smart_notes){
				//use qty from array if smart notes disabled.
				foreach($item['item']['item_row_json'] as $ele){
					if((int) $ele['type'] === ColumnType::QUANTITY->value){
						$qty = $ele['value'];
						break;
					}
				}
			}
			

			//now build the row to display.
			foreach($item['item']['item_row_json'] as $ele){

				if((int) $ele['type'] === ColumnType::DISCOUNT->value){
					continue;
				}

				if($loop === 0){

					$row_header = $ele['text'];

					if((int) $ele['type'] === ColumnType::PRICE->value){
						$row_header = 'Net';
					}

					$this->transformed_headers[] = $row_header;
					
				}
				

				$row_value = $ele['value'];



				$temp['rows'][] = $row_value;

			}

			$loop++;


			$this->transformed_items[] = $temp;

		}

		return $this;
		
	}



}