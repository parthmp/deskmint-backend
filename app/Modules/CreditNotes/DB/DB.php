<?php

namespace App\Modules\CreditNotes\DB;

use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\Invoice;
use App\Models\InvoiceSnapshot;
use App\Models\RefundLog;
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

	/**
	 * fetchRefundLogRows function
	 *
	 * @param integer $company_id
	 * @param array $refund_log_ids
	 * @param array $selects
	 * @return Collection|null
	 */
	public function fetchRefundLogRows(int $company_id, array $refund_log_ids, array $selects = ['*']) : ?Collection {
		return RefundLog::select(...$selects)->where([['company_id', '=', $company_id], ['payment_id', '<>', null], ['invoice_id', '<>', null], ['credit_id', '=', null]])->whereIn('id', $refund_log_ids)->get();
	}

	/**
	 * fetchCreditNoteItems function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param array $selects
	 * @return Collection|null
	 */
	public function fetchCreditNoteItems(int $company_id, int $invoice_id, array $selects = ['*']) : ?Collection {
		return CreditNoteItem::select(...$selects)->where([['company_id', '=', $company_id], ['invoice_id', '=', $invoice_id]])->orderBy('id', 'asc')->get();
	}

	/**
	 * fetchInvoice function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param array $selects
	 * @return Invoice
	 */
	public function fetchInvoice(int $company_id, int $invoice_id, array $selects = ['*']) : Invoice {
		return Invoice::select(...$selects)->where([['company_id', '=', $company_id], ['id', '=', $invoice_id]])->first();
	}

	/**
	 * fetchInvoiceWithCurrency function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param array $selects
	 * @return Invoice
	 */
	public function fetchInvoiceWithCurrency(int $company_id, int $invoice_id, array $selects = ['*']) : Invoice {
		return Invoice::select(...$selects)->where([['company_id', '=', $company_id], ['id', '=', $invoice_id]])->with('currency')->first();
	}

	/**
	 * fetchInvoiceSnapshot function
	 *
	 * @param integer $invoice_id
	 * @return InvoiceSnapshot
	 */
	public function fetchInvoiceSnapshot(int $invoice_id) : InvoiceSnapshot {
		return InvoiceSnapshot::select('snapshot')->where('invoice_id', '=', $invoice_id)->first();
	}

	/**
	 * getLastCreditNote function
	 *
	 * @param integer $company_id
	 * @return CreditNote|null
	 */
	public function getLastCreditNote(int $company_id) : ?CreditNote {
		return CreditNote::where('company_id', '=', $company_id)->orderBy('per_company_inc', 'desc')->first();
	}

}