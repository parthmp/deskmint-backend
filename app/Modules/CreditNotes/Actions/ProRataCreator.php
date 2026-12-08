<?php

namespace App\Modules\CreditNotes\Actions;

use App\Modules\CreditNotes\DB\DB;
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


	
	// private function getPercentagesForItems(string $total, Collection $items): array {

	// 	$total_bd = BigDecimal::of($total);
	// 	$hundred  = BigDecimal::of('100');

	// 	// 1. Raw percentages
	// 	$raw = [];
	// 	foreach($items as $item){

	// 		$perc = BigDecimal::of((string) $item->original_amount)->multipliedBy($hundred)->dividedBy($total_bd, 10, RoundingMode::Down);

	// 		$temp_raw = [
	// 			'item' 	=> $item,
	// 			'perc'	=> $perc
	// 		];

	// 		$raw[] = $temp_raw;
			
	// 	}

	// 	// 2. Floor + remainder
	// 	$floored = [];
	// 	$sortable = [];
	// 	foreach($raw as $key => $raw_ele){
	// 		$floored_ele = $raw_ele['perc']->toScale(2, RoundingMode::Down);
			
	// 		$temp_floored = [
	// 			'perc'		=>	$floored_ele,
	// 			'item'		=>	$raw_ele['item']
	// 		];

	// 		$floored[$key] = $temp_floored;

	// 		$sortable[$key] = (float) $raw_ele['perc']->minus($floored_ele)->__toString(); // plain scalar for sorting
	// 	}

	// 	// 3. Shortfall in whole pennies
	// 	$sum = BigDecimal::of('0');
	// 	foreach($floored as $floored_ele){
	// 		$sum = $sum->plus($floored_ele['perc']);
	// 	}

	// 	$shortfall = $hundred->minus($sum);
	// 	$pennies = (int) $shortfall->multipliedBy('100')->toScale(0, RoundingMode::HalfUp)->__toString();

	// 	if($pennies < 0 || $pennies > (int) $items->count()){
	// 		throw new \LogicException("Unexpected shortfall: {$shortfall} ({$pennies} pennies)");
	// 	}

	// 	// 4. Allocate pennies to largest remainders
	// 	arsort($sortable);
	// 	foreach(array_keys($sortable) as $idx){
			
	// 		if($pennies <= 0){
	// 			break;
	// 		}

	// 		$floored[$idx]['perc'] = $floored[$idx]['perc']->plus(BigDecimal::of('0.01'));
	// 		$pennies--;

	// 	}

	// 	// 5. Format
	// 	$out = [];
	// 	foreach($floored as $floored_ele){
	// 		$floored_ele['perc'] = $floored_ele['perc']->toScale(2, RoundingMode::HalfUp)->__toString();
	// 		$floored_ele['item']->toArray();
	// 		$out[] = $floored_ele;
	// 	}

	// 	return $out;

	// }



	public function create() : self {

		$items = $this->db->fetchCreditNoteItems((int) $this->pool['company_id'], (int) $this->pool['invoice_id'], ['id', 'original_amount', 'reduced_amount', 'invoice_id']);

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
		}

		$this->items = $out;
		logger($out);
		return $this;

	}

	/**
	 * transform function
	 *
	 * @return self
	 */
	public function transform() : self {

		

		return $this;

	}



}