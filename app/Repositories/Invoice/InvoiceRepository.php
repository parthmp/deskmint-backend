<?php

namespace App\Repositories\Invoice;

use App\Enums\Credits\CreditStatus;
use App\Models\Company;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceLedger;
use App\Models\InvoiceSnapshot;
use App\Models\Payment;
use App\Models\PaymentType;
use App\Models\RefundLog;
use App\Models\Transaction;
use App\Modules\Payment\Enums\InvoiceStatus;
use App\Modules\Payment\Enums\PaymentStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;


class InvoiceRepository{

	/**
	 * upsertInvoiceData function
	 *
	 * @param Request $request
	 * @param array $data
	 * @param integer $invoice_id
	 * @return array
	 */
	public function upsertInvoiceData(Request $request, array $data, int $invoice_id = 0) : array {

		//lock
		Redis::setex(config('global.invoice_lock_key'), (int) config('global.invoice_lock_seconds'), true);

		$settings = $data['settings'];
		$client_id = $data['client_id'];
		$company_id = $data['company_id'];
		$invoice_number = $data['invoice_number'];
		$invoice_date = $data['invoice_date'];
		$due_date = $data['due_date'];
		$po_number = $data['po_number'];
		$discount_number = $data['discount_number'];
		$discount_type = $data['discount_type'];
		$global_discount_amount = $data['global_discount_amount_post_tax'];
		$global_discount_amount_pre_tax = $data['global_discount_amount_pre_tax'];
		$global_subtotal = $data['global_subtotal'];
		$global_tax_amount = $data['global_tax_amount'];
		$global_total = $data['global_total'];
		$invoice_terms = $data['invoice_terms'];
		$send_email = $data['send_email'];
		$payment_gateway = $data['payment_gateway'];
		$patten_matched = $data['patten_matched'];
		$scan_chars = $data['scan_chars'];
		$timezone = $data['timezone'];

		$first_name = $data['first_name'];
		$last_name = $data['last_name'];
		$full_name = $data['full_name'];
		$client_company = $data['client_company'];
		$currency_id = $data['currency_id'];
		$smart_credit_notes = (bool) $data['smart_credit_notes'];

		$rows = $data['rows'];
		
		$settings_snapshot = $settings->getProductColumns(); /* json text for product_columns settings from SettingsSection table, if it does not exist, it falls back to the default values */

		if($invoice_id === 0){
			$invoice = new Invoice();
			$invoice->uuid = Str::uuid();
			$invoice->status = (int) InvoiceStatus::DRAFT->value;
			if($send_email){
				$invoice->status = (int) InvoiceStatus::SENT->value;
			}
			$invoice->reminders_sent = 0;
			$invoice->hidden_sent_at = now();
			//$invoice->last_reminder_sent_at = now();
		}else{
			$invoice = $this->fetchInvoiceObjById($invoice_id, $company_id);
		}
		
		$invoice->client_id = $client_id;

		$invoice->first_name = $first_name;
		$invoice->last_name = $last_name;
		$invoice->full_name = $full_name;
		$invoice->client_company = $client_company;
		$invoice->currency_id = $currency_id;

		$invoice->company_id = $company_id;
		$invoice->invoice_number = $invoice_number;
		$invoice->invoice_date = Carbon::parse($invoice_date);
		$invoice->due_date = Carbon::parse($due_date);
		$invoice->po_number = $po_number;
		$invoice->discount = $discount_number;
		$invoice->discount_type = ($discount_type === 'percentage') ? DISCOUNT_TYPE_PERCENTAGE : DISCOUNT_TYPE_AMOUNT;
		$invoice->discount_amount_post_tax = $global_discount_amount;
		$invoice->discount_amount_pre_tax = $global_discount_amount_pre_tax;
		$invoice->subtotal = $global_subtotal;
		$invoice->tax_amount = $global_tax_amount;
		$invoice->balance_due = $global_total;
		$invoice->total = $global_total;
		$invoice->smart_credit_notes = $smart_credit_notes ? 1 : 0;
		$invoice->invoice_terms = $invoice_terms;
		// $invoice->send_email = $send_email;
		if($send_email && (int) $invoice_id === 0){
			$invoice->sent_at = now();
		}
		$invoice->payment_gateway = $payment_gateway;
		$invoice->pattern_matched = $patten_matched;
		$invoice->scan_chars = $scan_chars;
		$invoice->timezone = $timezone;
		$invoice->settings_snapshot = json_encode($settings_snapshot);
		$invoice->save();

		//release the lock.
		Redis::del(config('global.invoice_lock_key'));

		return [
			'invoice'	=>	$invoice,
			'rows'		=>	$rows
		];
		
	}

	/**
	 * fetchInvoiceByNumber function
	 *
	 * @param string $invoice_number
	 * @param integer $company_id
	 * @param boolean $last
	 * @return Invoice|null
	 */
	public function fetchInvoiceByNumber(string $invoice_number, int $company_id, bool $last = false) : ?Invoice {

		$query = Invoice::where([['company_id', '=', $company_id], ['invoice_number', '=', $invoice_number]]);

		if($last){
			$query = $query->orderBy('id', 'desc');
		}

		return $query->first();

	}

	/**
	 * insertInvoiceItems function
	 *
	 * @param array $invoice_items
	 * @return void
	 */
	public function upsertInvoiceItems(array $invoice_items, int $invoice_id = 0) : void {
		
		if($invoice_id > 0){
			// $posted_uuids = array_column($invoice_items, 'row_uuid');
			InvoiceItem::where('invoice_id', '=', $invoice_id)->forceDelete();
			//update all except row_uuid & invoice_id
			//InvoiceItem::upsert($invoice_items, ['row_uuid', 'invoice_id'], array_keys(array_diff_key($invoice_items[0], array_flip(['row_uuid', 'invoice_id']))));
			// InvoiceItem::insert($invoice_items);
		}

		$now = now();
		foreach($invoice_items as &$item){
			$item['created_at'] = $now;
			$item['updated_at'] = $now;
		}
		
		InvoiceItem::insert($invoice_items);
		
	}

	/**
	 * ifEInvoiceOn function
	 *
	 * @param integer $invoice_id
	 * @return boolean
	 */
	public function ifEInvoiceIsOn(int $invoice_id) : bool {

		$query = DB::table('invoices')->select('clients.e_invoice_enabled')->join('clients', 'clients.id', '=', 'invoices.client_id')->where('invoices.id', '=', $invoice_id)->first();
		return (int) $query->e_invoice_enabled === 1;

	}

	/**
	 * fetchById function
	 *
	 * @param integer $invoice_id
	 * @return Invoice|null
	 */
	public function fetchById(int $invoice_id) : ?Invoice {
		
		//return Invoice::where('id', '=', $invoice_id)->with('client_wt')->first();
	
		//return (array) DB::table('invoices')->select('invoices.*', 'currencies.id as currency_id', 'currencies.code as currency_code', 'clients.first_name', 'clients.last_name')->join('clients', 'clients.id', 'invoices.client_id')->join('currencies', 'currencies.id', '=', 'clients.currency_id')->where('invoices.id', '=', $invoice_id)->first();

		return Invoice::select('invoices.*', 'currencies.id as currency_id', 'currencies.code as currency_code', 'clients.first_name', 'clients.last_name')->join('clients', 'clients.id', '=', 'invoices.client_id')->join('currencies', 'currencies.id', '=', 'clients.currency_id')->where('invoices.id', $invoice_id)->first();
		
	}

	/**
	 * fetchInvoiceObjById function
	 *
	 * @param integer $invoice_id
	 * @param integer $company_id
	 * @param array $selects
	 * @return Invoice|null
	 */
	public function fetchInvoiceObjById(int $invoice_id, int $company_id, array $selects = ['*']) : ?Invoice {
		return Invoice::select(...$selects)->where([['id', '=', $invoice_id], ['company_id', '=', $company_id]])->first();
	}

	/**
	 * fetchCustomProductColumnValues function
	 *
	 * @param integer $invoice_id
	 * @param integer $company_id
	 * @return array
	 */
	public function fetchCustomProductColumnValues(int $invoice_id, int $company_id) : array {

		return DB::table('additional_product_columns_field_values as apcv')->select('apcv.value', 'apcv.apc_field_id', 'apc.label', 'apc.type')->join('additional_product_columns_fields as apc', 'apc.id', '=', 'apcv.apc_field_id')->where([['apcv.invoice_id', '=', $invoice_id], ['apc.company_id', '=', $company_id]])->get()->toArray();

	}

	/**
	 * deleteRecordsByInvoiceIds function
	 *
	 * @param string $table
	 * @param array $ids
	 * @return void
	 */
	public function deleteRecordsByInvoiceIds(string $table, array $ids): void {
		if(Schema::hasTable($table)){
			DB::table($table)->whereIn('invoice_id', $ids)->delete();
		}
		Invoice::whereIn('id', $ids)->delete();
	}

	/**
	 * fetchLogoImage function
	 *
	 * @param integer $company_id
	 * @return string
	 */
	public function fetchLogoImage(int $company_id) : string {
		$company = Company::select('logo')->where('id', '=', $company_id)->first();
		return $company->logo;
	}
	
	/**
	 * fetchInvoiceSnapshot function
	 *
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchInvoiceSnapshot(int $invoice_id) : array {
		$snapshot = InvoiceSnapshot::where('invoice_id', '=', $invoice_id)->first();
		return $snapshot->snapshot;
	}
	
	/**
	 * ifInvoiceLocked function
	 *
	 * @param integer $invoice_id
	 * @return boolean
	 */
	public function ifInvoiceLocked(int $invoice_id) : bool {

		$transactions = Transaction::where([['invoice_id', '=', $invoice_id], ['is_payment_captured', '=', 1]])->count();
		return $transactions > 0;

	}

	/**
	 * fetchInvoiceLedger function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchInvoiceLedger(int $company_id, int $invoice_id) : array {

		$selects = [
			'invoice_ledger.total_applied as applied',
			'credits.credit_number as credit_number',
			'payments.payment_number as payment_number',
			'invoice_ledger.updated_at as applied_at',
			'c_currencies.code as credit_currency',
			'p_currencies.code as payment_currency',
		];

		return InvoiceLedger::select(...$selects)->where([['invoice_ledger.company_id', '=', $company_id], ['invoice_ledger.invoice_id', '=', $invoice_id]])->leftJoin('credits', 'invoice_ledger.credit_id', '=', 'credits.id')->leftJoin('payments', 'invoice_ledger.payment_id', '=', 'payments.id')->leftJoin('currencies as c_currencies', 'c_currencies.id', '=', 'credits.currency_id')->leftJoin('currencies as p_currencies', 'p_currencies.id', '=', 'payments.currency_id')->orderBy('invoice_ledger.updated_at', 'asc')->get()->toArray();

	}

	/**
	 * ifInvoiceLockedMultiple function
	 *
	 * @param array $invoice_ids
	 * @return boolean
	 */
	public function ifInvoiceLockedMultiple(array $invoice_ids) : bool {
		return Invoice::whereIn('id', $invoice_ids)->whereIn('status', [InvoiceStatus::PARTIALLY_PAID->value, InvoiceStatus::PAID->value])->exists();
	}

	public function ifInvoiceLockedMultipleCancelled(array $invoice_ids) : bool {
		return Invoice::whereIn('id', $invoice_ids)->where('status', '=', (int) InvoiceStatus::CANCELLED->value)->exists();
	}

	/**
	 * updateInvoiceFiles function
	 *
	 * @param integer $invoice_id
	 * @param string $pdf_file
	 * @param string $xml_file
	 * @return boolean
	 */
	public function updateInvoiceFiles(int $invoice_id, string $pdf_file, string $xml_file) : bool {

		return (bool) Invoice::where('id', '=', $invoice_id)->update([
			'pdf_file'	=>	$pdf_file,
			'xml_file'	=>	$xml_file
		]);

	}

	/**
	 * fetchInvoiceWithClientAndCurrency function
	 *
	 * @param integer $invoice_id
	 * @return Invoice|null
	 */
	public function fetchInvoiceWithClientAndCurrency(int $invoice_id) : ?Invoice {
		return Invoice::where('id', '=', $invoice_id)->with('client_wt', 'currency')->withTrashed()->first();
	}

	/**
	 * updateInvoiceStatus function
	 *
	 * @param integer $invoice_id
	 * @param integer $status
	 * @return boolean
	 */
	public function updateInvoiceStatus(int $invoice_id, int $status) : bool {
		return (bool) Invoice::where('id', '=', $invoice_id)->update([
			'status'	=>	$status
		]);
	}

	/**
	 * markInvoiceSent function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return boolean
	 */
	public function markInvoiceSent(int $company_id, int $invoice_id) : bool {

		$invoice = Invoice::where([['id', '=', $invoice_id], ['company_id', '=', $company_id]])->first();
		
		if((int) $invoice->status === InvoiceStatus::DRAFT->value){
			$invoice->status = InvoiceStatus::SENT->value;
			
		}

		$invoice->sent_at = now();
		$invoice->hidden_sent_at = now();
		return $invoice->save();

	}

	/**
	 * fetchPartialInvoiceData function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return Invoice
	 */
	public function fetchPartialInvoiceData(int $company_id, int $invoice_id) : Invoice {
		$invoice = Invoice::select('client_id', 'currency_id', 'status', 'sent_at')->where([['id', '=', $invoice_id], ['company_id', '=', $company_id]])->first();
		return $invoice;
	}

	/**
	 * fetchFullInvoiceData function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return Invoice
	 */
	public function fetchFullInvoiceData(int $company_id, int $invoice_id) : Invoice {
		$invoice = Invoice::where([['id', '=', $invoice_id], ['company_id', '=', $company_id]])->first();
		return $invoice;
	}

	/**
	 * addCredit function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param string $amount
	 * @param string $uuid
	 * @return Credit
	 */
	public function addCredit(int $company_id, int $invoice_id, string $amount, string $uuid) : Credit {

		$invoice = $this->fetchPartialInvoiceData($company_id, $invoice_id);

		$credit = new Credit();
		$credit->company_id = $company_id;
		$credit->credit_number = $uuid;
		$credit->client_id = $invoice->client_id;
		$credit->currency_id = $invoice->currency_id;
		$credit->status = CreditStatus::NOT_APPLIED->value;
		$credit->amount = $amount;
		$credit->applied_amount = 0;
		$credit->amount_left_to_be_applied = $amount;
		$credit->save();
		return $credit;

	}

	/**
	 * addPayment function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param string $amount
	 * @param integer $payment_type
	 * @param string $uuid
	 * @param integer|null $transaction_id
	 * @return Payment
	 */
	public function addPayment(int $company_id, int $invoice_id, string $amount, int $payment_type, string $uuid, ?int $transaction_id = null) : Payment {

		$invoice = $this->fetchPartialInvoiceData($company_id, $invoice_id);

		$payment = new Payment();
		$payment->payment_number = $uuid;
		$payment->company_id = $company_id;
		$payment->client_id = $invoice->client_id;
		$payment->transaction_id = $transaction_id;
		$payment->payment_type_id = $payment_type;
		$payment->currency_id = $invoice->currency_id;
		$payment->status = PaymentStatus::NOT_APPLIED->value;
		$payment->amount = $amount;
		$payment->applied_amount = 0;
		$payment->amount_left_to_be_applied = $amount;
		$payment->save();

		return $payment;

	}

	/**
	 * overwriteCreditForAmount function
	 *
	 * @param Credit $credit
	 * @param string $apply_amount
	 * @return Credit
	 */
	public function overwriteCreditForAmount(Credit $credit, string $apply_amount) : Credit {

		$to_be_applied_amount = BigDecimal::of($apply_amount);
		$credit_total = BigDecimal::of($credit->amount);
		
		$status = CreditStatus::NOT_APPLIED->value;

		if($credit_total->isEqualTo($to_be_applied_amount)){
			$status = CreditStatus::APPLIED->value;
		}else if($to_be_applied_amount->isGreaterThan(BigDecimal::of(0)) && $credit_total->isLessThan($to_be_applied_amount)){
			$status = CreditStatus::PARTIALLY_APPLIED->value;
		}

		$amount_left_to_be_applied = $credit_total->minus($to_be_applied_amount);

		$credit->status = $status;
		$credit->applied_amount = $to_be_applied_amount->toScale(2, RoundingMode::HalfUp)->__toString();
		$credit->amount_left_to_be_applied = $amount_left_to_be_applied->toScale(2, RoundingMode::HalfUp)->__toString();
		$credit->save();

		return $credit;

	}

	/**
	 * overwritePaymentForAmount function
	 *
	 * @param Payment $payment
	 * @param string $apply_amount
	 * @return Payment
	 */
	public function overwritePaymentForAmount(Payment $payment, string $apply_amount) : Payment {

		$to_be_applied_amount = BigDecimal::of($apply_amount);
		$payment_total = BigDecimal::of($payment->amount);
		
		$status = PaymentStatus::NOT_APPLIED->value;

		if($payment_total->isEqualTo($to_be_applied_amount)){
			$status = PaymentStatus::APPLIED->value;
		}else if($to_be_applied_amount->isGreaterThan(BigDecimal::of(0)) && $payment_total->isLessThan($to_be_applied_amount)){
			$status = PaymentStatus::PARTIALLY_APPLIED->value;
		}

		$amount_left_to_be_applied = $payment_total->minus($to_be_applied_amount);

		$payment->status = $status;
		$payment->applied_amount = $to_be_applied_amount->toScale(2, RoundingMode::HalfUp)->__toString();
		$payment->amount_left_to_be_applied = $amount_left_to_be_applied->toScale(2, RoundingMode::HalfUp)->__toString();
		$payment->save();

		return $payment;

	}

	/**
	 * addLedgerEntry function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param integer $payment_or_credit_id
	 * @param string $applied_amount
	 * @param string $type
	 * @return boolean
	 */
	public function addLedgerEntry(int $company_id, int $invoice_id, int $payment_or_credit_id, string $applied_amount, string $type = 'credit') : bool{

		$ledger = new InvoiceLedger();
		$ledger->company_id = $company_id;
		$ledger->invoice_id = $invoice_id;
		if($type === 'credit'){
			//credit
			$ledger->payment_id = null;
			$ledger->credit_id = $payment_or_credit_id;
			$ledger->applied_amount_from_payments = 0;
			$ledger->applied_amount_from_credits = $applied_amount;
		}else{
			//payment
			$ledger->credit_id = null;
			$ledger->payment_id = $payment_or_credit_id;
			$ledger->applied_amount_from_payments = $applied_amount;
			$ledger->applied_amount_from_credits = 0;
		}

		$ledger->total_applied = $applied_amount;

		return $ledger->save();
		

	}

	/**
	 * ifPaymentTypeExists function
	 *
	 * @param integer $payment_type_id
	 * @return boolean
	 */
	public function ifPaymentTypeExists(int $payment_type_id) : bool {
		$counter = PaymentType::where('id', '=', $payment_type_id)->count();
		return $counter > 0;
	}

	/**
	 * fetchLedgerEntriesOfInvoice function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchLedgerEntriesOfInvoice(int $company_id, int $invoice_id) : array {
		return InvoiceLedger::select('total_applied', 'invoice_id')->where([['company_id', '=', $company_id], ['invoice_id', '=', $invoice_id]])->get()->toArray(); 
	}

	/**
	 * updateInvoiceStatusAndAmount function
	 *
	 * @param Invoice $invoice
	 * @param integer $status
	 * @param integer $refund_status
	 * @param string $balance_due
	 * @return boolean
	 */
	public function updateInvoiceStatusAndAmount(Invoice $invoice, int $status, int $refund_status, string $balance_due) : bool {

		$invoice->status = $status;
		$invoice->refund_status = $refund_status;
		$invoice->balance_due = $balance_due;
		return $invoice->save();

	}

	/**
	 * fetchInvoiceCountByIds function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @return integer
	 */
	public function fetchInvoiceCountByIds(int $company_id, array $ids) : int {
		$counted = Invoice::where('company_id', '=', $company_id)->whereIn('id', $ids)->count();
		return (int) $counted;
	}

	/**
	 * changeArchivedStatus function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @param integer $archived
	 * @return void
	 */
	public function changeArchivedStatus(int $company_id, array $ids, int $archived) : void {
		Invoice::where('company_id', '=', $company_id)->whereIn('id', $ids)->update([
			'is_archived' => $archived
		]);
	}

	/**
	 * fetchInvoiceData function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param array $selects
	 * @return Invoice|null
	 */
	public function fetchInvoiceData(int $company_id, int $invoice_id, array $selects = ['*']) : ?Invoice {
		return Invoice::select(...$selects)->where([['company_id', '=', $company_id], ['id', '=', $invoice_id]])->first();
	}

	/**
	 * updateInvoiceSnapshot function
	 *
	 * @param integer $invoice_id
	 * @param array $snapshot
	 * @return void
	 */
	public function updateInvoiceSnapshot(int $invoice_id, array $snapshot) : void {
			InvoiceSnapshot::updateOrCreate(
				['invoice_id' 	=> $invoice_id],
				['snapshot' 	=> $snapshot]
			);

	}

	/**
	 * fetchAppliedAmountRowsForInvoice function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param array $selects
	 * @return Collection|null
	 */
	public function fetchAppliedAmountRowsForInvoice(int $company_id, int $invoice_id, array $selects = ['*']) : ?Collection {
		return InvoiceLedger::select(...$selects)->where([['company_id', '=', $company_id], ['invoice_id', '=', $invoice_id]])->get();
	}
	
	/**
	 * refunds start
	 */

	/**
	 * fetchDataForDropdownOptions function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @return array
	 */
	public function fetchDataForDropdownOptions(int $company_id, int $invoice_id) : array {

		$selects = [
			'invoice_ledger.id',
			'invoice_ledger.total_applied',
			'currencies.code',
			'invoice_ledger.total_applied_refund',
			'invoice_ledger.credit_id',
			'invoice_ledger.payment_id'
		];

		$payments = InvoiceLedger::select(...array_merge($selects, ['transactions.payment_gateway', 'transactions.refund_token', 'transactions.id as transaction_id', 'payments.currency_id']))->where([['invoice_ledger.company_id', '=', $company_id], ['invoice_ledger.invoice_id', '=', $invoice_id], ['invoice_ledger.payment_id', '<>', null]])->join('payments', 'invoice_ledger.payment_id', '=', 'payments.id')->join('currencies', 'currencies.id', '=', 'payments.currency_id')->join('invoices', 'invoices.id', '=', 'invoice_ledger.invoice_id')->leftJoin('transactions', 'transactions.id', '=', 'payments.transaction_id')->orderBy('invoice_ledger.id', 'desc')->get()->toArray();



		$credits = InvoiceLedger::select(...array_merge($selects, ['credits.currency_id']))->where([['invoice_ledger.company_id', '=', $company_id], ['invoice_ledger.invoice_id', '=', $invoice_id], ['invoice_ledger.credit_id', '<>', null]])->join('credits', 'invoice_ledger.credit_id', '=', 'credits.id')->join('currencies', 'currencies.id', '=', 'credits.currency_id')->join('invoices', 'invoices.id', '=', 'invoice_ledger.invoice_id')->orderBy('invoice_ledger.id', 'desc')->get()->toArray();

		return [
			'payments'		=>	$payments,
			'credits'		=> 	$credits
		];

	}

	/**
	 * fetchRefundLogs function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param array $selects
	 * @return Collection
	 */
	public function fetchRefundLogs(int $company_id, int $invoice_id, array $selects = ['*']) : Collection {

		$refunds = RefundLog::select(...$selects)->where([['company_id', '=', $company_id], ['invoice_id', '=', $invoice_id]])->join('currencies', 'currencies.id', '=', 'refund_logs.currency_id')->orderBy('id', 'desc')->get();
		return $refunds;

	}

	/**
	 * fetchInvoiceLedgerEntriesByIds function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @param array $columns
	 * @return Collection
	 */
	public function fetchInvoiceLedgerEntriesByIds(int $company_id, array $ids, array $columns = ['*']) : Collection {
		return InvoiceLedger::select(...$columns)->where('company_id', '=', $company_id)->whereIn('id', $ids)->get();
	}

	/**
	 * fetchPaymentDataForRefundEntries function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param array $ids
	 * @param array $columns
	 * @return Collection
	 */
	public function fetchPaymentDataForRefundEntries(int $company_id, int $invoice_id, array $ids, array $columns = ['*']) : Collection {
		return InvoiceLedger::select($columns)->where([['invoice_ledger.company_id', '=', $company_id], ['invoice_ledger.invoice_id', '=', $invoice_id], ['invoice_ledger.payment_id', '<>', null], ['invoice_ledger.credit_id', '=', null]])->whereIn('invoice_ledger.id', $ids)->join('payments', 'invoice_ledger.payment_id', '=', 'payments.id')->join('currencies', 'currencies.id', '=', 'payments.currency_id')->join('invoices', 'invoices.id', '=', 'invoice_ledger.invoice_id')->leftJoin('transactions', 'transactions.id', '=', 'payments.transaction_id')->orderBy('invoice_ledger.id', 'desc')->get();
	}

	/**
	 * fetchCreditDataForRefundEntries function
	 *
	 * @param integer $company_id
	 * @param integer $invoice_id
	 * @param array $ids
	 * @param array $columns
	 * @return Collection
	 */
	public function fetchCreditDataForRefundEntries(int $company_id, int $invoice_id, array $ids, array $columns = ['*']) : Collection {
		return InvoiceLedger::select($columns)->where([['invoice_ledger.company_id', '=', $company_id], ['invoice_ledger.invoice_id', '=', $invoice_id], ['invoice_ledger.credit_id', '<>', null], ['invoice_ledger.payment_id', '=', null]])->whereIn('invoice_ledger.id', $ids)->join('credits', 'invoice_ledger.credit_id', '=', 'credits.id')->join('currencies', 'currencies.id', '=', 'credits.currency_id')->join('invoices', 'invoices.id', '=', 'invoice_ledger.invoice_id')->orderBy('invoice_ledger.id', 'desc')->get();
	}

	/**
	 * updateLedgerForRefunds function
	 *
	 * @param array $data
	 * @param string $type
	 * @return void
	 */
	public function updateLedgerForRefunds(int $company_id, array $data, string $type) : void {

		if(empty($data)){
			return;
		}

		foreach(array_chunk($data, 15) as $chunk){

			$cases = [];
			$case_bindings = [];
			$ids = [];

			foreach($chunk as $row){
				$cases[] = 'WHEN ? THEN ?';
				$case_bindings[] = (int) $row['ledger_id'];
				$case_bindings[] = $row['amount'];
				$ids[] = (int) $row['ledger_id'];
			}

			$case_sql = implode(' ', $cases);
			$placeholders = implode(',', array_fill(0, count($ids), '?'));

			$bindings = array_merge($case_bindings, $case_bindings, [$company_id], $ids);

			DB::update(
				"UPDATE invoice_ledger
				SET refund_amount_from_".$type."s = CASE id {$case_sql} END,
				total_applied_refund = CASE id {$case_sql} END
				WHERE company_id = ?
				AND id IN ({$placeholders})",
				$bindings
			);

		}

	}

	/**
	 * fetchLedgerEntriesForRefundAmountSum function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @param string $type
	 * @param array $columns
	 * @return Collection
	 */
	public function fetchLedgerEntriesForRefundAmountSum(int $company_id, array $ids, string $type, array $columns = ['*']) : Collection {
		return InvoiceLedger::select(...$columns)->where('company_id', '=', $company_id)->whereIn($type.'_id', $ids)->get();
	}

	/**
	 * fetchCreditsByIds function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @param array $columns
	 * @return Collection
	 */
	public function fetchCreditsByIds(int $company_id, array $ids, array $columns = ['*']) : Collection {
		return Credit::select(...$columns)->where('company_id', '=', $company_id)->whereIn('id', $ids)->get();
	}

	/**
	 * updateCredits function
	 *
	 * @param array $update_db_credits
	 * @return void
	 */
	public function updateCredits(array $update_db_credits) : void {

		if(empty($update_db_credits)){
			return;
		}

		$columns = ['applied_amount', 'amount_left_to_be_applied', 'status', 'updated_at'];

		foreach(array_chunk($update_db_credits, 15) as $chunk){

			$set_sql = [];
			$bindings = [];
			$ids = [];

			foreach($chunk as $row){
				$ids[] = (int) $row['id'];
			}

			foreach($columns as $column){

				$cases = [];

				foreach($chunk as $row){
					$cases[]    = 'WHEN ? THEN ?';
					$bindings[] = (int) $row['id'];
					$bindings[] = $row[$column];
				}

				$set_sql[] = $column." = CASE id ".implode(' ', $cases)." END";
			}

			$placeholders = implode(',', array_fill(0, count($ids), '?'));

			$bindings = array_merge($bindings, $ids);

			DB::update(
				"UPDATE credits
				SET ".implode(', ', $set_sql)."
				WHERE id IN ({$placeholders})",
				$bindings
			);

		}

	}

	/**
	 * insertRefundLogs function
	 *
	 * @param array $logs
	 * @return void
	 */
	public function insertRefundLogs(array $logs) : void {
		RefundLog::insert($logs);
	}

	/**
	 * updatePaymentsForRefunds function
	 *
	 * @param array $data
	 * @return void
	 */
	public function updatePaymentsForRefunds(array $data) : void {

		if(empty($data)){
			return;
		}

		foreach(array_chunk($data, 15) as $chunk){

			$refund_cases = [];
			$applied_cases = [];
			$refund_status_cases = [];

			$refund_bindings = [];
			$applied_bindings = [];
			$refund_status_bindings = [];
			
			$ids = [];

			foreach($chunk as $row){
				$refund_cases[] = 'WHEN ? THEN ?';
				$refund_bindings[] = (int) $row['payment_id'];
				$refund_bindings[] = (string) $row['amount'];

				$applied_cases[] = 'WHEN ? THEN ?';
				$applied_bindings[] = (int) $row['payment_id'];
				$applied_bindings[] = (string) $row['applied_refund_amount'];

				$refund_status_cases[] = 'WHEN ? THEN ?';
				$refund_status_bindings[] = (int) $row['payment_id'];
				$refund_status_bindings[] = (int) $row['refund_status'];

				$ids[] = (int) $row['payment_id'];
			}

			$refund_case_sql = implode(' ', $refund_cases);
			$applied_case_sql = implode(' ', $applied_cases);
			$refund_status_case_sql = implode(' ', $refund_status_cases);

			$placeholders = implode(',', array_fill(0, count($ids), '?'));

			// bindings order: refunded_amount CASE, applied_amount_refund CASE, ids
			$bindings = array_merge($refund_bindings, $applied_bindings, $refund_status_bindings, $ids);

			DB::update(
				"UPDATE payments
				SET refunded_amount = CASE id {$refund_case_sql} END,
				applied_amount_refund = CASE id {$applied_case_sql} END,
				refund_status = CASE id {$refund_status_case_sql} END
				WHERE id IN ({$placeholders})",
				$bindings
			);

		}

	}

	/**
	 * fetchLedgerEntriesByInvoiceIds function
	 *
	 * @param integer $company_id
	 * @param array $invoice_ids
	 * @param array $columns
	 * @return Collection
	 */
	public function fetchLedgerEntriesByInvoiceIds(int $company_id, array $invoice_ids, array $columns = ['*']) : Collection {
		return InvoiceLedger::select(...$columns)->where('company_id', '=', $company_id)->whereIn('invoice_id', $invoice_ids)->get();
	}

	/**
	 * updateInvoicesForRefundedAmount function
	 *
	 * @param integer $company_id
	 * @param array $data
	 * @return void
	 */
	public function updateInvoicesForRefundedAmount(int $company_id, array $data) : void {

		if(empty($data)){
			return;
		}

		$updated_at = Carbon::now()->format('Y-m-d H:i:s');

		foreach(array_chunk($data, 15) as $chunk){

			$refund_cases = [];
			$status_cases = [];
			$refund_bindings = [];
			$status_bindings = [];
			$ids = [];

			foreach($chunk as $row){
				$refund_cases[] = 'WHEN ? THEN ?';
				$refund_bindings[] = (int) $row['id'];
				$refund_bindings[] = $row['refunded_amount'];

				$status_cases[] = 'WHEN ? THEN ?';
				$status_bindings[] = (int) $row['id'];
				$status_bindings[] = $row['refund_status'];

				$ids[] = (int) $row['id'];
			}

			$refund_case_sql = implode(' ', $refund_cases);
			$status_case_sql = implode(' ', $status_cases);
			$placeholders = implode(',', array_fill(0, count($ids), '?'));

			// bindings order: refunded_amount CASE, status CASE, updated_at, company_id, ids
			$bindings = array_merge($refund_bindings, $status_bindings, [$updated_at, $company_id], $ids);

			DB::update(
				"UPDATE invoices
				SET refunded_amount = CASE id {$refund_case_sql} END,
				refund_status = CASE id {$status_case_sql} END,
				updated_at = ?
				WHERE company_id = ?
				AND id IN ({$placeholders})",
				$bindings
			);

		}

	}

	/**
	 * fetchInvoiceByIds function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @return Collection
	 */
	public function fetchInvoiceByIds(int $company_id, array $ids, array $columns = ['*']) : Collection {
		return Invoice::select(...$columns)->where('company_id', '=', $company_id)->whereIn('id', $ids)->get();
	}

	/**
	 * fetchPaymentByIds function
	 *
	 * @param integer $company_id
	 * @param array $ids
	 * @param array $columns
	 * @return Collection
	 */
	public function fetchPaymentByIds(int $company_id, array $ids, array $columns = ['*']) : Collection {
		return Payment::select(...$columns)->where('company_id', '=', $company_id)->whereIn('id', $ids)->get();
	}


	/**
	 * updateTransactions function
	 *
	 * @param integer $company_id
	 * @param array $data
	 * @return void
	 */
	public function updateTransactions(int $company_id, array $data) : void {

		if(empty($data)){
			return;
		}

		$updated_at = Carbon::now()->format('Y-m-d H:i:s');

		foreach(array_chunk($data, 15) as $chunk){

			$cases    = [];
			$bindings = [];
			$ids      = [];

			foreach($chunk as $row){
				$cases[] = 'WHEN ? THEN ?';
				$bindings[] = (int) $row['id'];
				$bindings[] = $row['refunded_amount'];
				$ids[] = (int) $row['id'];
			}

			$case_sql = implode(' ', $cases);
			$placeholders = implode(',', array_fill(0, count($ids), '?'));

			$bindings = array_merge($bindings, [$updated_at, $company_id], $ids);

			DB::update(
				"UPDATE transactions
				SET refunded_amount = CASE id {$case_sql} END,
				updated_at = ?
				WHERE company_id = ?
				AND id IN ({$placeholders})",
				$bindings
			);

		}

	}


	/**
	 * refunds end
	 */

}