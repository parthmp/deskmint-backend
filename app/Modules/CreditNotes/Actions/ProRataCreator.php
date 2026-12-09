<?php

namespace App\Modules\CreditNotes\Actions;

use App\Modules\CreditNotes\DB\DB;
use App\Modules\CreditNotes\Enums\ColumnType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;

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
	
	/**
	 * getCalculatedItems function
	 *
	 * @return array|null
	 */
	public function getCalculatedItems() : ?array {
		return $this->items;
	}

	/**
	 * calculateTax function
	 *
	 * @param string $amount
	 * @param array $item_row
	 * @return array
	 */
	private function calculateTax(string $amount, array $item_row): array {

		$divisor = BigDecimal::of('100');

		foreach($item_row as $ele){
			if((int) $ele['type'] === ColumnType::TAX->value){
				$divisor = $divisor->plus((string) $ele['value']);
			}
		}

		foreach($item_row as &$ele){
			if((int) $ele['type'] === ColumnType::TAX->value){
				$ele['tax_amount'] = (string) BigDecimal::of($amount)->multipliedBy((string) $ele['value'])->dividedBy($divisor, 2, RoundingMode::HalfUp);
			}
		}

		unset($ele);

		return $item_row;

	}


	/**
	 * create function
	 *
	 * @return self
	 */
	public function create() : self {

		$items = $this->db->fetchCreditNoteItems((int) $this->pool['company_id'], (int) $this->pool['invoice_id'], ['id', 'original_amount', 'reduced_amount', 'invoice_id', 'item_row_json']);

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
		
		$raw = [];
		$refunded = BigDecimal::of($this->pool['refunded_amount']);

		$total = BigDecimal::of('0');
		foreach($items as $item){
			$total = $total->plus((string) $item->reduced_amount);
		}
		
		if($refunded->isGreaterThan($total) || $total->isZero()){
			throw new \LogicException('Refund exceeds remaining amount');
		}

		$out = [];
		$remainders = [];
		$sum = BigDecimal::of('0');

		foreach(array_values($items->toArray()) as $key => $ele){
			
			$raw = $refunded->multipliedBy((string) $ele['reduced_amount'])->dividedBy($total, 10, RoundingMode::Down);

			$floored = $raw->toScale(2, RoundingMode::Down);

			$out[$key] = [
							'item' 		=> $ele,
							'amount' 	=> $floored
						];

			$remainders[$key] = (float) (string) $raw->minus($floored);

			$sum = $sum->plus($floored);
			
		}

		$pennies = $refunded->minus($sum)->multipliedBy(100)->toScale(0)->toInt();

		if($pennies < 0 || $pennies > (int) $items->count()){
			throw new \LogicException("Unexpected shortfall ({$pennies} pennies)");
		}

		arsort($remainders);

		foreach(array_slice(array_keys($remainders), 0, $pennies) as $key){
			$out[$key]['amount'] = $out[$key]['amount']->plus('0.01');
		}

		foreach($out as $key => $row){

			$reduced_amount = BigDecimal::of($out[$key]['item']['reduced_amount']);
			$reduced_amount = $reduced_amount->minus($row['amount']);

			$out[$key]['amount'] = (string) $row['amount']->toScale(2);
			$out[$key]['item']['reduced_amount'] = (string) $reduced_amount->toScale(2);
			$out[$key]['item']['item_row_json'] = json_decode($out[$key]['item']['item_row_json'], true);

			$out[$key]['item']['item_row_json'] = $this->calculateTax((string) $out[$key]['amount'], $out[$key]['item']['item_row_json']);

		}

		$this->items = $out;
		
		return $this;

	}



}