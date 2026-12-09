<?php

namespace App\Modules\CreditNotes\Actions;

use App\Models\CreditNote;
use App\Models\Invoice;
use App\Modules\CreditNotes\Actions\ItemsTransformer;
use App\Modules\CreditNotes\Actions\PoolCreator;
use App\Modules\CreditNotes\Actions\ProRataCreator;
use App\Modules\CreditNotes\DB\DB;
use App\Modules\CreditNotes\Exceptions\CreditNoteException;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CreditNoteSnapshotGenerator {

	private int $invoice_id;
	private int $company_id;
	private array $snapshot = [];
	private ?array $items = null;
	private Invoice $invoice;
	private array $credit_note_snapshot = [
		'meta' 					=> [],
		'logo' 					=> '',
		'items'					=>	[],
		'settings'				=>	[],
		'client'				=>	[],
		'company'				=>	[],
		'credit_note_details'	=>	[],
		'totals'				=>	[],
	];
	
	public function __construct(
		private DB $db
	){}

	/**
	 * setInvoiceId function
	 *
	 * @param integer $invoice_id
	 * @return self
	 */
	public function setInvoiceId(int $invoice_id) : self {
		$this->invoice_id = $invoice_id;
		return $this;
	}

	/**
	 * fetchInvoice function
	 *
	 * @return Invoice
	 */
	private function fetchInvoice() : Invoice {
		return $this->db->fetchInvoiceWithCurrency($this->company_id, $this->invoice_id, ['id', 'currency_id', 'invoice_number']);
	}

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
	 * snapshot function
	 *
	 * @return self
	 */
	private function snapshot() : self {
		$snapshot = $this->db->fetchInvoiceSnapshot($this->invoice_id);
		$this->snapshot = $snapshot->snapshot;
		return $this;
	}

	/**
	 * getCreditNoteNumber function
	 *
	 * @param CreditNote|null $credit_note
	 * @return string
	 */
	private function getCreditNoteNumber(?CreditNote $credit_note) : string {

		$prefix = config('global.credit_note_number_prefix');

		if(!$credit_note){
			return $prefix.'1';
		}

		$inc = (int) $credit_note->per_company_inc;

		$inc++;

		$this->credit_note_snapshot['credit_note_details']['per_company_inc'] = $inc;

		return $prefix.$inc;
	}

	/**
	 * get function
	 *
	 * @return array
	 */
	public function get() : array {
		return $this->credit_note_snapshot;
	}

	/**
	 * generate function
	 *
	 * @return self
	 */
	public function generate() : self {

		$this->snapshot();
		$this->invoice = $this->fetchInvoice();

		$last_credit_note = $this->db->getLastCreditNote($this->company_id);

		$credit_note_number = $this->getCreditNoteNumber($last_credit_note);

		$this->credit_note_snapshot['meta']['company_id'] = $this->snapshot['meta']['company_id'];
		$this->credit_note_snapshot['meta']['template'] = $this->snapshot['general']['template'];
		$this->credit_note_snapshot['meta']['timezone'] = $this->snapshot['meta']['timezone'];
		$this->credit_note_snapshot['meta']['logo_size'] = $this->snapshot['general']['logo_size'];
		$this->credit_note_snapshot['meta']['credit_note_number'] = $credit_note_number;
		$this->credit_note_snapshot['logo'] = $this->snapshot['logo'];
		$this->credit_note_snapshot['items'] = $this->items;

		$primary = $this->snapshot['general']['primary_color'];	
		$secondary = $this->snapshot['general']['secondary_color'];

		$this->credit_note_snapshot['settings']['theme'] = [
			'primary'	=>	$primary,
			'secondary'	=>	$secondary,
		];

		$font = (int) $this->snapshot['general']['font_size'];
			
		$font_inc = $font + 2;

		$this->credit_note_snapshot['settings']['fonts'] = [
			'font_size'		=>	$font.'px',
			'font_size_inc'	=>	$font_inc.'px'
		];

		$this->credit_note_snapshot['client'] = $this->snapshot['client'];
		$this->credit_note_snapshot['company'] = $this->snapshot['company'];

		$today = now(); //keep in utc

		$this->credit_note_snapshot['credit_note_details'] = [
			'credit_note_number'	=>	$credit_note_number,
			'ref_invoice_number'	=>	$this->invoice->invoice_number,
			'date'					=>	$today->format('Y-m-d H:i:s'),
			'total'					=>	$this->items['totals']['total'],
			'currency_code'			=>	$this->invoice->currency->code,
		];

		$this->credit_note_snapshot['totals'] = $this->items['totals'];


		return $this;
	}

}