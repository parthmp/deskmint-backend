<?php

namespace App\Modules\CreditNotes\DB;

use App\Models\CreditNoteItem;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Collection;

class DB {

	/**
	 * fetchRawData function
	 *
	 * @param integer $company_id
	 * @param array $invoice_ids
	 * @return Collection
	 */
	public function fetchRawData(int $company_id, array $invoice_ids) : Collection {

		return Invoice::select('invoices.id', 'invoices.settings_snapshot', 'invoice_snapshots.snapshot->product_rows as product_rows')->join('invoice_snapshots', 'invoice_snapshots.invoice_id', '=', 'invoices.id')->where('invoices.company_id', '=', $company_id)->whereIn('invoices.id', $invoice_ids)->get();

	}

	/**
	 * insertCreditNoteItems function
	 *
	 * @param array $rows
	 * @return boolean
	 */
	public function insertCreditNoteItems(array $rows) : bool {
		$invoice_ids = array_column($rows, 'invoice_id');
		CreditNoteItem::whereIn('invoice_id', $invoice_ids)->delete();
		return CreditNoteItem::insert($rows);
	}

}