<?php

namespace App\Modules\CreditNotes\Enums;

enum ColumnType : int {

   	case TEXT = 1;
    case DISCOUNT = 2;
    case PRICE = 3;
    case QUANTITY = 4;
    case TAX = 5;
    case TOTAL = 6;
    case DESCRIPTION = 7;

	/**
	 * label function
	 *
	 * @return string
	 */
    public function label() : string {
        return match($this) {
            self::TEXT 			=> 'Text',
            self::DESCRIPTION 	=> 'Description',
            self::DISCOUNT 		=> 'Discount',
            self::PRICE 		=> 'Price',
            self::QUANTITY 		=> 'Quantity',
            self::TAX 			=> 'Tax',
            self::TOTAL 		=> 'Total'
        };
    }

	
	/**
	 * getColumnTypeLabel function
	 *
	 * @param integer $status
	 * @return string
	 */
	public static function getColumnTypeLabel(int $status): string {
    	return self::from($status)->label();
	}
	
}