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
	private array $transformed_totals = [
		'subtotal' 		=> 	null,
		'tax_amount' 	=> 	null,
		'total'			=>	null
	];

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
			'totals'	=>	$this->transformed_totals,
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

		$this->transformed_totals['tax_amount'] = BigDecimal::of(0);
		$this->transformed_totals['total'] = BigDecimal::of(0);
		$this->transformed_totals['subtotal'] = BigDecimal::of(0);

		$this->transformed_headers = [];

		$loop = 0;

		$qty = 1;
		$original_qty = 1;

		foreach($this->items as $item){

			$tax_amount = BigDecimal::of(0);
			$line_total = BigDecimal::of(0);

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

			$unit_price = 0;

			foreach($item['item']['item_row_json'] as $ele){

				if((int) $ele['type'] === ColumnType::TAX->value){
					$tax_amount = $tax_amount->plus(BigDecimal::of($ele['tax_amount']));
				}

				if((int) $ele['type'] === ColumnType::PRICE->value){
					$unit_price = $ele['value'];
				}

				if((int) $ele['type'] === ColumnType::QUANTITY->value){
					$original_qty = $ele['value'];
				}

			}
			

			$net_amount = BigDecimal::of($item['amount'])->minus($tax_amount);
			$line_total = $line_total->plus($net_amount)->plus($tax_amount);

			$this->transformed_totals['subtotal'] = $this->transformed_totals['subtotal']->plus($net_amount);
			$this->transformed_totals['tax_amount'] = $this->transformed_totals['tax_amount']->plus($tax_amount);
			$this->transformed_totals['total'] = $this->transformed_totals['total']->plus($line_total);
			

			//now build the row to display.
			foreach($item['item']['item_row_json'] as $ele){

				$row_value = $ele['value'];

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

				

				if((int) $ele['type'] === ColumnType::PRICE->value){
					//get net amount.
					$row_value = $net_amount->toScale(2, RoundingMode::HalfUp)->__toString();
				}

				if((int) $ele['type'] === ColumnType::DESCRIPTION->value){
					$row_value = 'Refund: '.$row_value.' (originally : '.$original_qty.' x '.$unit_price.')';
				}
				

				if((int) $ele['type'] === ColumnType::TOTAL->value){
					$row_value = $line_total->toScale(2, RoundingMode::HalfUp)->__toString();
				}

				if((int) $ele['type'] === ColumnType::QUANTITY->value){
					$row_value = $qty;
				}



				$temp['elements'][] = $row_value;

			}

			$loop++;


			$this->transformed_items[] = $temp;

		}

		$this->transformed_totals['tax_amount'] = $this->transformed_totals['tax_amount']->toScale(2, RoundingMode::HalfUp)->__toString();
		$this->transformed_totals['total'] = $this->transformed_totals['total']->toScale(2, RoundingMode::HalfUp)->__toString();
		$this->transformed_totals['subtotal'] = $this->transformed_totals['subtotal']->toScale(2, RoundingMode::HalfUp)->__toString();

		return $this;
		
	}



}